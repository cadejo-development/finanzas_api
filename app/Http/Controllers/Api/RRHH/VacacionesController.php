<?php

namespace App\Http\Controllers\Api\RRHH;

use App\Models\RRHH\SaldoVacaciones;
use App\Models\RRHH\Vacacion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class VacacionesController extends RRHHBaseController
{
    use \App\Http\Controllers\Api\RRHH\Traits\RRHHCapturesExceptions;

    /**
     * GET /api/rrhh/vacaciones
     */
    public function index(): JsonResponse
    {
        $subordinadosIds = $this->getSubordinadosIds();
        // Persona inactiva buscada por su código: también se muestra su historial
        $subordinadosIds = array_values(array_unique(array_merge($subordinadosIds, $this->inactivoPorCodigo())));

        $vacaciones = Vacacion::whereIn('empleado_id', $subordinadosIds)
            ->orderByDesc('id')
            ->get();

        $data = $this->enrichWithEmpleadoData($vacaciones->toArray());

        return response()->json(['success' => true, 'data' => $data]);
    }

    /**
     * POST /api/rrhh/vacaciones
     */
    public function store(Request $request): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request) {
            $jefe = $this->getJefeEmpleado();

            $validated = $request->validate([
                'empleado_id'  => 'required|integer',
                'fecha_inicio' => 'required|date',
                'fecha_fin'    => 'required|date|after_or_equal:fecha_inicio',
                'dias'         => 'required|numeric|min:0.5',
                'observaciones'=> 'nullable|string|max:500',
            ]);

            if (!$this->puedeGestionar($validated['empleado_id'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'El empleado no pertenece a tu equipo.',
                ], 403);
            }

            if ($msg = Vacacion::validarSaldo((int) $validated['empleado_id'], $validated['fecha_inicio'], (float) $validated['dias'])) {
                return response()->json(['success' => false, 'message' => $msg], 422);
            }

            $aprobadorId   = $this->getAprobadorPara($validated['empleado_id']) ?? $jefe->id;
            $estadoInicial = $this->estadoParaEmpleado($validated['empleado_id'], $aprobadorId);

            $vacacion = Vacacion::create(array_merge($validated, [
                'jefe_id'     => $aprobadorId,
                'estado'      => $estadoInicial,
                'aud_usuario' => Auth::user()->email,
            ]));

            if ($this->debeNotificar($validated['empleado_id'])) {
                $detalles = array_filter([
                    'Desde' => $validated['fecha_inicio'],
                    'Hasta' => $validated['fecha_fin'],
                    'Días'  => $validated['dias'] . ' día(s)',
                    'Observaciones' => $validated['observaciones'] ?? null,
                ]);
                $this->notificarSolicitud(
                    $validated['empleado_id'],
                    'Vacaciones',
                    $detalles,
                    'vacaciones',
                    $vacacion->id,
                    'vacacion',
                );
            }

            $arr = $this->enrichWithEmpleadoData([$vacacion->toArray()]);
            return response()->json(['success' => true, 'data' => $arr[0]], 201);
        });
    }

    /**
     * GET /api/rrhh/vacaciones/{id}
     */
    public function show(int $id): JsonResponse
    {
        $vacacion = Vacacion::findOrFail($id);
        $arr = $this->enrichWithEmpleadoData([$vacacion->toArray()]);

        return response()->json(['success' => true, 'data' => $arr[0]]);
    }

    /**
     * PUT /api/rrhh/vacaciones/{id}
     */
    public function update(Request $request, int $id): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request, $id) {
            $vacacion = Vacacion::findOrFail($id);

            $validated = $request->validate([
                'fecha_inicio'  => 'sometimes|date',
                'fecha_fin'     => 'sometimes|date|after_or_equal:fecha_inicio',
                'dias'          => 'sometimes|numeric|min:0.5',
                'estado'        => 'sometimes|in:pendiente,aprobado,rechazado',
                'observaciones' => 'nullable|string|max:500',
            ]);

            if (isset($validated['estado']) && $validated['estado'] !== $vacacion->estado && $this->esEmpleadoPropio($vacacion->empleado_id)) {
                return response()->json(['success' => false, 'message' => 'No puedes aprobar ni rechazar tu propia solicitud; le corresponde a tu jefe.'], 403);
            }
            if (isset($validated['estado']) && $validated['estado'] !== $vacacion->estado && !$this->puedeResolver((int) $vacacion->empleado_id, $vacacion->jefe_id ? (int) $vacacion->jefe_id : null)) {
                return response()->json(['success' => false, 'message' => 'Esta solicitud la resuelve el jefe directo del colaborador. Puedes verla, pero no aprobarla ni rechazarla.'], 403);
            }
            $estadoFinal = $validated['estado'] ?? $vacacion->estado;
            $cambiaFechas = isset($validated['fecha_inicio']) || isset($validated['dias']);
            if ($estadoFinal !== 'rechazado' && ($cambiaFechas || ($estadoFinal === 'aprobado' && $vacacion->estado !== 'aprobado'))) {
                $ini = $validated['fecha_inicio'] ?? $vacacion->fecha_inicio->toDateString();
                if ($msg = Vacacion::validarSaldo((int) $vacacion->empleado_id, $ini, (float) ($validated['dias'] ?? $vacacion->dias), (int) $vacacion->id)) {
                    return response()->json(['success' => false, 'message' => $msg], 422);
                }
            }
            $estadoAnterior = $vacacion->estado;
            $vacacion->update(array_merge($validated, ['aud_usuario' => Auth::user()->email]));

            return response()->json(['success' => true, 'data' => $vacacion]);
        });
    }

    /**
     * DELETE /api/rrhh/vacaciones/{id}
     */
    public function destroy(int $id): JsonResponse
    {
        return $this->captureAndRespond(request(), function () use ($id) {
            Vacacion::findOrFail($id)->delete();
            return response()->json(['success' => true, 'message' => 'Vacación eliminada.']);
        });
    }

    /**
     * Saldo de vacaciones del equipo para el año actual.
     * GET /api/rrhh/vacaciones/saldos
     */
    public function saldos(): JsonResponse
    {
        $subordinadosIds = $this->getSubordinadosIds();
        $anio = now()->year;

        // Incluir al propio jefe igual que hace el endpoint de catalogos,
        // para que su tarjeta muestre el saldo correcto en lugar de 0.
        $jefeId = DB::connection('pgsql')
            ->table('empleados')
            ->where('user_id', $this->getEffectiveUser()->id)
            ->value('id');

        $idsVisibles = $jefeId
            ? array_values(array_unique(array_merge([(int) $jefeId], $subordinadosIds)))
            : $subordinadosIds;

        $saldos = SaldoVacaciones::whereIn('empleado_id', $idsVisibles)
            ->where('anio', $anio)
            ->get()
            ->keyBy('empleado_id');

        // Para empleados sin saldo registrado, mostrar valores por defecto
        // Usados = solo las vacaciones del período de aniversario vigente (no se juntan dos períodos)
        $periodos = \App\Models\RRHH\Vacacion::usadosPeriodoVigente($idsVisibles);
        $data = collect($idsVisibles)->map(function ($empId) use ($saldos, $anio, $periodos) {
            $saldo = $saldos[$empId] ?? null;
            $per   = $periodos[$empId] ?? null;
            return [
                'empleado_id'      => $empId,
                'anio'             => $anio,
                'periodo_inicio'   => $per['inicio'] ?? null,
                'periodo_fin'      => $per['fin'] ?? null,
                'dias_disponibles' => $saldo?->dias_disponibles ?? 15,
                'dias_usados'      => $per ? round($per['usados'], 1) : ($saldo?->dias_usados ?? 0),
                'dias_programados' => $per ? round($per['programados'], 1) : 0,
                'dias_acumulados'  => $saldo?->dias_acumulados  ?? 0,
                'dias_totales'     => ($saldo?->dias_disponibles ?? 15) + ($saldo?->dias_acumulados ?? 0),
            ];
        });

        $result = $this->enrichWithEmpleadoData($data->all());

        return response()->json(['success' => true, 'data' => $result]);
    }

}
