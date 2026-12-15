<?php

namespace App\Http\Controllers\Api\RRHH;

use App\Models\RRHH\Traslado;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class TrasladosController extends RRHHBaseController
{
    use \App\Http\Controllers\Api\RRHH\Traits\RRHHCapturesExceptions;

    /**
     * GET /api/rrhh/traslados
     */
    public function index(): JsonResponse
    {
        // Aplicar traslados aprobados cuya fecha ya llegó (el proceso programado no siempre corre)
        try { \App\Services\RRHH\TrasladoService::aplicarVencidos(); } catch (\Throwable) {}

        $subordinadosIds = $this->getSubordinadosIds();

        $query = Traslado::orderByDesc('id');

        if ($this->esAdminRrhh() || $this->esAnalistaRrhh() || $this->esGerenciaOps()) {
            // Vista total: filtrar solo por subordinados (ya incluyen todos los empleados activos)
            $query->whereIn('empleado_id', $subordinadosIds);
        } else {
            // Jefatura: ve traslados de su equipo actual + traslados pendientes/rechazados
            // donde SU sucursal es el destino (para poder aprobar ingresos a su sucursal)
            $misSucursales = $this->getSucursalesGestionadas();
            $query->where(function ($q) use ($subordinadosIds, $misSucursales) {
                $q->whereIn('empleado_id', $subordinadosIds);
                if (!empty($misSucursales)) {
                    $q->orWhereIn('sucursal_destino_id', $misSucursales);
                }
            });
        }

        $traslados = $query->get();
        $data = $this->enrichWithEmpleadoData($traslados->toArray());

        return response()->json(['success' => true, 'data' => $data]);
    }

    /**
     * Devuelve los IDs de sucursales que gestiona el usuario efectivo.
     * Usado para mostrar traslados entrantes (sucursal_destino) al gerente destino.
     */
    private function getSucursalesGestionadas(): array
    {
        $user = $this->getEffectiveUser();

        $jefeEmpleadoId = DB::connection('pgsql')
            ->table('empleados')
            ->where('user_id', $user->id)
            ->value('id');

        if (!$jefeEmpleadoId) {
            return $user->sucursal_id ? [(int) $user->sucursal_id] : [];
        }

        // 1. Departamentos donde es jefe → sucursal del departamento
        $deptSucursales = DB::connection('pgsql')
            ->table('departamentos')
            ->where('jefe_empleado_id', $jefeEmpleadoId)
            ->where('activo', true)
            ->whereNotNull('sucursal_id')
            ->pluck('sucursal_id')
            ->map(fn($id) => (int) $id)
            ->unique()
            ->all();

        if (!empty($deptSucursales)) return $deptSucursales;

        // 2. Jefaturas explícitas (tabla empleado_jefaturas)
        $jefaturas = DB::connection('pgsql')
            ->table('empleado_jefaturas')
            ->where('empleado_id', $jefeEmpleadoId)
            ->where('activo', true)
            ->whereNotNull('sucursal_id')
            ->pluck('sucursal_id')
            ->map(fn($id) => (int) $id)
            ->all();

        if (!empty($jefaturas)) return $jefaturas;

        // 3. Sucursales adicionales asignadas en user_sucursales (gerentes multi-sucursal)
        $userSucursales = DB::connection('pgsql')
            ->table('user_sucursales')
            ->where('user_id', $user->id)
            ->pluck('sucursal_id')
            ->map(fn($id) => (int) $id)
            ->all();

        $propia = $user->sucursal_id ? [(int) $user->sucursal_id] : [];
        $todas  = array_values(array_unique(array_merge($propia, $userSucursales)));
        if (!empty($todas)) return $todas;

        return [];
    }

    /**
     * POST /api/rrhh/traslados
     */
    public function store(Request $request): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request) {
            $jefe = $this->getJefeEmpleado();

            $validated = $request->validate([
                'empleado_id'          => 'required|integer',
                'sucursal_destino_id'  => 'required|integer',
                'cargo_destino_id'     => 'nullable|integer',
                'plaza_destino_id'     => 'required|integer',
                'fecha_efectiva'       => 'required|date',
                'motivo'               => 'nullable|string|max:500',
            ]);

            if (!$this->puedeGestionar($validated['empleado_id'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'El empleado no pertenece a tu equipo.',
                ], 403);
            }

            // Capturar datos actuales del empleado (origen)
            $empData = DB::connection('pgsql')
                ->table('empleados as e')
                ->leftJoin('cargos as c', 'e.cargo_id', '=', 'c.id')
                ->leftJoin('sucursales as s', 'e.sucursal_id', '=', 's.id')
                ->where('e.id', $validated['empleado_id'])
                ->select('e.sucursal_id', 's.nombre as sucursal_nombre', 'e.cargo_id', 'c.nombre as cargo_nombre')
                ->first();

            // Datos de destino
            $sucursalDestino = DB::connection('pgsql')
                ->table('sucursales')
                ->where('id', $validated['sucursal_destino_id'])
                ->value('nombre');

            // Solo se puede mover a alguien si hay una plaza vacante en el destino
            $plaza = \App\Services\RRHH\TrasladoService::plazaDisponible((int) $validated['plaza_destino_id'], (int) $validated['sucursal_destino_id']);
            if (!$plaza) {
                return response()->json([
                    'success' => false,
                    'message' => 'No hay plaza disponible: la plaza elegida ya está ocupada, reservada por otro traslado o no pertenece a la sucursal destino.',
                ], 422);
            }
            $cargoDestinoId = (int) $plaza->cargo_id;
            $cargoDestino   = $plaza->cargo_nombre;
            $esMismaUnidad  = (int) $empData?->sucursal_id === (int) $validated['sucursal_destino_id'];

            // Misma unidad: basta la plaza disponible. Otra unidad: la acepta la jefatura destino
            // (se aprueba de una vez si quien lo registra también gestiona la sucursal destino, o es RRHH).
            $estado = 'pendiente';
            if ($esMismaUnidad || $this->esAdminRrhh() || $this->esAnalistaRrhh()) {
                $estado = 'aprobado';
            } else {
                $sucursalesDelJefe = DB::connection('pgsql')
                    ->table('empleados')
                    ->whereIn('id', $this->getSubordinadosIds())
                    ->whereNotNull('sucursal_id')
                    ->pluck('sucursal_id')
                    ->unique()
                    ->toArray();

                // También considerar user_sucursales (gerentes multi-sucursal como Lilliam)
                $userSucursalesJefe = DB::connection('pgsql')
                    ->table('user_sucursales')
                    ->where('user_id', $this->getEffectiveUser()->id)
                    ->pluck('sucursal_id')
                    ->map(fn($id) => (int) $id)
                    ->toArray();

                $todasSucursalesJefe = array_unique(array_merge($sucursalesDelJefe, $userSucursalesJefe));

                $todasSucursalesJefe = array_unique(array_merge($todasSucursalesJefe, $this->getSucursalesGestionadas()));
                if (in_array((int) $validated['sucursal_destino_id'], array_map('intval', $todasSucursalesJefe), true)) {
                    $estado = 'aprobado';
                }
            }

            $traslado = Traslado::create([
                'empleado_id'            => $validated['empleado_id'],
                'solicitado_por_id'      => $jefe->id,
                'sucursal_origen_id'     => $empData?->sucursal_id,
                'sucursal_origen_nombre' => $empData?->sucursal_nombre,
                'cargo_origen_id'        => $empData?->cargo_id,
                'cargo_origen_nombre'    => $empData?->cargo_nombre,
                'sucursal_destino_id'    => $validated['sucursal_destino_id'],
                'sucursal_destino_nombre'=> $sucursalDestino,
                'cargo_destino_id'       => $cargoDestinoId,
                'cargo_destino_nombre'   => $cargoDestino,
                'departamento_destino_id'     => $plaza->departamento_id,
                'departamento_destino_nombre' => $plaza->departamento_nombre,
                'fecha_efectiva'         => $validated['fecha_efectiva'],
                'motivo'                 => $validated['motivo'] ?? null,
                'estado'                 => $estado,
                'aud_usuario'            => Auth::user()->email,
            ] + (\App\Services\RRHH\TrasladoService::tienePlazaDestino() ? ['plaza_destino_id' => $plaza->plaza_id] : []));

            // Aplicar si aprobado y la fecha efectiva ya llegó (pasada o hoy)
            if ($estado === 'aprobado' && $traslado->fecha_efectiva->lte(now())) {
                $this->aplicarTraslado($traslado);
            }

            $arr = $this->enrichWithEmpleadoData([$traslado->toArray()]);
            $empleadoNombreNotif = $arr[0]['empleado_nombre'] ?? "Empleado #{$validated['empleado_id']}";

            $detallesNotif = [
                'Origen'         => $empData?->sucursal_nombre ?? '—',
                'Destino'        => $sucursalDestino ?? '—',
                'Puesto destino' => ($cargoDestino ?? '—') . ' (plaza ' . $plaza->plaza_codigo . ')',
                'Fecha efectiva' => $traslado->fecha_efectiva->format('d/m/Y'),
                'Estado'         => ucfirst($estado),
                'Motivo'         => $validated['motivo'] ?? '—',
            ];

            $this->notificarAdminsRrhh(
                tipo:            'Traslado de Personal',
                empleadoNombre:  $empleadoNombreNotif,
                detalles:        $detallesNotif,
                rutaFrontend:    'traslados',
            );
            if ($this->esEmpleadoDeRestaurante($validated['empleado_id'])) {
                $this->notificarGerenciaOps(
                    tipo:            'Traslado de Personal',
                    empleadoNombre:  $empleadoNombreNotif,
                    detalles:        $detallesNotif,
                    rutaFrontend:    'traslados',
                );
            }
            if ($estado === 'pendiente') {
                \App\Services\RRHH\TrasladoService::notificarJefaturaDestino($traslado, $empleadoNombreNotif, $detallesNotif);
            }

            return response()->json(['success' => true, 'data' => $arr[0]], 201);
        });
    }

    /**
     * GET /api/rrhh/traslados/{id}
     */
    public function show(int $id): JsonResponse
    {
        $traslado = Traslado::findOrFail($id);
        $arr = $this->enrichWithEmpleadoData([$traslado->toArray()]);

        return response()->json(['success' => true, 'data' => $arr[0]]);
    }

    /**
     * PUT /api/rrhh/traslados/{id}
     */
    public function update(Request $request, int $id): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request, $id) {
            $traslado = Traslado::findOrFail($id);
            $esRrhh = $this->esAdminRrhh() || $this->esAnalistaRrhh();

            // Solo RRHH edita los datos del traslado; la jefatura destino solo acepta o rechaza
            if (!$esRrhh && $request->hasAny(['sucursal_destino_id', 'cargo_destino_id', 'fecha_efectiva', 'motivo'])) {
                return response()->json(['success' => false, 'message' => 'Solo RRHH puede modificar un traslado.'], 403);
            }
            if ($request->filled('estado')) {
                if ($traslado->estado !== 'pendiente' && !$esRrhh) {
                    return response()->json(['success' => false, 'message' => 'Este traslado ya fue resuelto.'], 422);
                }
                $gestionaDestino = in_array((int) $traslado->sucursal_destino_id, array_map('intval', $this->getSucursalesGestionadas()), true);
                if (!$esRrhh && !$gestionaDestino) {
                    return response()->json(['success' => false, 'message' => 'El traslado lo acepta la jefatura de la sucursal destino.'], 403);
                }
                if ($request->input('estado') === 'aprobado' && \App\Services\RRHH\TrasladoService::tienePlazaDestino() && $traslado->plaza_destino_id
                    && !\App\Services\RRHH\TrasladoService::plazaDisponible((int) $traslado->plaza_destino_id, (int) $traslado->sucursal_destino_id, (int) $traslado->id)) {
                    return response()->json(['success' => false, 'message' => 'La plaza del traslado ya no está disponible; no se puede aceptar.'], 422);
                }
            }

            $validated = $request->validate([
                'sucursal_destino_id' => 'sometimes|integer',
                'cargo_destino_id'    => 'nullable|integer',
                'fecha_efectiva'      => 'sometimes|date',
                'motivo'              => 'nullable|string|max:500',
                'estado'              => 'sometimes|in:pendiente,aprobado,rechazado',
            ]);

            // Actualizar nombres denormalizados si cambia sucursal destino
            if (isset($validated['sucursal_destino_id'])) {
                $validated['sucursal_destino_nombre'] = DB::connection('pgsql')
                    ->table('sucursales')
                    ->where('id', $validated['sucursal_destino_id'])
                    ->value('nombre');
            }

            if (array_key_exists('cargo_destino_id', $validated) && $validated['cargo_destino_id']) {
                $validated['cargo_destino_nombre'] = DB::connection('pgsql')
                    ->table('cargos')
                    ->where('id', $validated['cargo_destino_id'])
                    ->value('nombre');
            }

            $estadoAntes = $traslado->estado;
            $traslado->update(array_merge($validated, ['aud_usuario' => Auth::user()->email]));

            // Aplicar el traslado si acaba de pasar a 'aprobado' y la fecha efectiva ya llegó
            if (
                ($validated['estado'] ?? null) === 'aprobado'
                && $estadoAntes !== 'aprobado'
                && $traslado->fresh()->fecha_efectiva->lte(now())
            ) {
                $this->aplicarTraslado($traslado->fresh());
            }

            return response()->json(['success' => true, 'data' => $traslado->fresh()]);
        });
    }

    /**
     * DELETE /api/rrhh/traslados/{id}
     */
    public function destroy(int $id): JsonResponse
    {
        return $this->captureAndRespond(request(), function () use ($id) {
            Traslado::findOrFail($id)->delete();
            return response()->json(['success' => true, 'message' => 'Traslado eliminado.']);
        });
    }

    /**
     * Aplica el traslado aprobado al registro del empleado:
     * - Actualiza cargo_id (y sucursal_id si es traslado real)
     * - Libera la plaza origen y asigna una plaza vacante con el cargo destino
     * - Registra en plaza_historial la salida y la entrada
     */
    private function aplicarTraslado(\App\Models\RRHH\Traslado $traslado): void
    {
        \App\Services\RRHH\TrasladoService::aplicar($traslado);
    }
}
