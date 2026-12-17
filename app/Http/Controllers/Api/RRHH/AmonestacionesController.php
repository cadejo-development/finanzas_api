<?php

namespace App\Http\Controllers\Api\RRHH;

use App\Models\RRHH\Amonestacion;
use App\Models\RRHH\DiaSuspension;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class AmonestacionesController extends RRHHBaseController
{
    use \App\Http\Controllers\Api\RRHH\Traits\RRHHCapturesExceptions;

    /**
     * GET /api/rrhh/amonestaciones
     */
    public function index(): JsonResponse
    {
        // Admins y analistas ven TODAS las amonestaciones (incluye empleados inactivos/desvinculados).
        // Jefatura solo ve las de su equipo activo.
        if ($this->esAdminRrhh() || $this->esAnalistaRrhh()) {
            $query = Amonestacion::with(['tipoFalta', 'diasSuspension'])->orderByDesc('id');
        } else {
            $subordinadosIds = $this->getSubordinadosIds();
            $query = Amonestacion::with(['tipoFalta', 'diasSuspension'])
                ->whereIn('empleado_id', $subordinadosIds)
                ->orderByDesc('id');
        }

        $amonestaciones = $query->get();
        $enriched = $this->enrichWithEmpleadoData($amonestaciones->toArray());

        // Fallback: si el nombre no pudo resolverse en core, mostrar referencia por ID
        $data = array_map(function ($item) {
            if (empty($item['empleado_nombre'])) {
                $item['empleado_nombre'] = 'Empleado #' . ($item['empleado_id'] ?? '?');
            }
            return $item;
        }, $enriched);

        return response()->json(['success' => true, 'data' => $data]);
    }

    /**
     * POST /api/rrhh/amonestaciones
     */
    public function store(Request $request): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request) {
            $jefe = $this->getJefeEmpleado();

            $validated = $request->validate([
                'empleado_id'        => 'required|integer',
                'tipo_falta_id'      => 'required|exists:rrhh.tipos_falta,id',
                'fecha_amonestacion' => 'required|date',
                'descripcion'        => 'required|string|max:1000',
                'accion_tomada'      => 'nullable|string|max:500',
                'tipo_sancion'       => 'nullable|in:verbal,escrita,suspension',
                'aplica_suspension'  => 'boolean',
                'dias_suspension'    => 'nullable|array|required_if:aplica_suspension,true',
                'dias_suspension.*'  => 'date',
            ]);

            if ($r = $this->rechazarSobreSiMismo((int) $validated['empleado_id'], 'No puedes registrarte una amonestación a ti mismo.')) return $r;

            if (!$this->puedeGestionar($validated['empleado_id'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'El empleado no pertenece a tu equipo.',
                ], 403);
            }

            $aplica = $validated['aplica_suspension'] ?? false;

            $esRestaurante = $this->esEmpleadoDeRestaurante($validated['empleado_id']);
            // Las amonestaciones no requieren autorización de Operaciones: van directo a RRHH
            $estadoInicial = 'pendiente_rrhh';

            $amonestacion = Amonestacion::create([
                'empleado_id'        => $validated['empleado_id'],
                'jefe_id'            => $jefe->id,
                'tipo_falta_id'      => $validated['tipo_falta_id'],
                'fecha_amonestacion' => $validated['fecha_amonestacion'],
                'descripcion'        => $validated['descripcion'],
                'accion_tomada'      => $validated['accion_tomada'] ?? null,
                'tipo_sancion'       => $validated['tipo_sancion'] ?? null,
                'aplica_suspension'  => $aplica,
                'estado'             => $estadoInicial,
                'aud_usuario'        => Auth::user()->email,
            ]);

            // Guardar días de suspensión si aplica
            if ($aplica && !empty($validated['dias_suspension'])) {
                foreach (array_unique($validated['dias_suspension']) as $fecha) {
                    DiaSuspension::create([
                        'amonestacion_id' => $amonestacion->id,
                        'fecha'           => $fecha,
                        'aud_usuario'     => Auth::user()->email,
                    ]);
                }
            }

            $amonestacion->load(['tipoFalta', 'diasSuspension']);

            $enriched = $this->enrichWithEmpleadoData([$amonestacion->toArray()]);
            $data = $enriched[0];
            if (empty($data['empleado_nombre'])) {
                $data['empleado_nombre'] = 'Empleado #' . ($data['empleado_id'] ?? '?');
            }

            $detallesNotif = [
                'Tipo de falta'  => $amonestacion->tipoFalta?->nombre ?? '—',
                'Fecha'          => $validated['fecha_amonestacion'],
                'Descripción'    => $validated['descripcion'],
                'Acción tomada'  => $validated['accion_tomada'] ?? '—',
                'Suspensión'     => $aplica ? 'Sí' : 'No',
                'Cargo'          => $data['cargo_nombre'] ?? '—',
                'Sucursal'       => $data['sucursal_nombre'] ?? '—',
            ];

            $tipoNotif = 'Amonestación / ' . ($amonestacion->tipoFalta?->nombre ?? 'Falta');

            $this->notificarAdminsRrhh(
                tipo:           $tipoNotif,
                empleadoNombre: $data['empleado_nombre'],
                detalles:       $detallesNotif,
                rutaFrontend:   'amonestaciones',
            );
            if ($this->esEmpleadoDeRestaurante($validated['empleado_id'])) {
                $this->notificarGerenciaOps(
                    tipo:           $tipoNotif,
                    empleadoNombre: $data['empleado_nombre'],
                    detalles:       $detallesNotif,
                    rutaFrontend:   'amonestaciones',
                );
            }

            return response()->json(['success' => true, 'data' => $data], 201);
        });
    }

    /**
     * GET /api/rrhh/amonestaciones/{id}
     */
    public function show(int $id): JsonResponse
    {
        $amonestacion = Amonestacion::with(['tipoFalta', 'diasSuspension'])->findOrFail($id);
        $arr = $this->enrichWithEmpleadoData([$amonestacion->toArray()]);

        return response()->json(['success' => true, 'data' => $arr[0]]);
    }

    /**
     * PUT /api/rrhh/amonestaciones/{id}
     */
    public function update(Request $request, int $id): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request, $id) {
            $amonestacion = Amonestacion::findOrFail($id);
            if ($r = $this->rechazarSobreSiMismo((int) $amonestacion->empleado_id, 'No puedes modificar una amonestación tuya.')) return $r;

            $validated = $request->validate([
                'tipo_falta_id'      => 'sometimes|exists:rrhh.tipos_falta,id',
                'fecha_amonestacion' => 'sometimes|date',
                'descripcion'        => 'sometimes|string|max:1000',
                'accion_tomada'      => 'nullable|string|max:500',
                'tipo_sancion'       => 'sometimes|nullable|in:verbal,escrita,suspension',
                'aplica_suspension'  => 'sometimes|boolean',
                'dias_suspension'    => 'nullable|array',
                'dias_suspension.*'  => 'date',
            ]);

            $diasSuspension = $validated['dias_suspension'] ?? null;
            unset($validated['dias_suspension']);

            $amonestacion->update(array_merge($validated, ['aud_usuario' => Auth::user()->email]));

            // Reemplazar días de suspensión si se envían
            if ($diasSuspension !== null) {
                $amonestacion->diasSuspension()->delete();

                if ($amonestacion->aplica_suspension) {
                    foreach (array_unique($diasSuspension) as $fecha) {
                        DiaSuspension::create([
                            'amonestacion_id' => $amonestacion->id,
                            'fecha'           => $fecha,
                            'aud_usuario'     => Auth::user()->email,
                        ]);
                    }
                }
            }

            $amonestacion->load(['tipoFalta', 'diasSuspension']);

            $enriched = $this->enrichWithEmpleadoData([$amonestacion->toArray()]);
            $data = $enriched[0];
            if (empty($data['empleado_nombre'])) {
                $data['empleado_nombre'] = 'Empleado #' . ($data['empleado_id'] ?? '?');
            }

            return response()->json(['success' => true, 'data' => $data]);
        });
    }

    /**
     * GET /api/rrhh/amonestaciones/{id}/pdf
     */
    public function pdf(int $id): Response
    {
        $amonestacion = Amonestacion::with(['tipoFalta', 'diasSuspension'])->findOrFail($id);

        // Datos del empleado desde core_db
        $emp = DB::connection('pgsql')
            ->table('empleados as e')
            ->leftJoin('cargos as c',      'c.id', '=', 'e.cargo_id')
            ->leftJoin('sucursales as s',   's.id', '=', 'e.sucursal_id')
            ->where('e.id', $amonestacion->empleado_id)
            ->select('e.nombres', 'e.apellidos', 'c.nombre as cargo', 's.nombre as sucursal')
            ->first();

        // Datos del jefe desde core_db
        $jefe = DB::connection('pgsql')
            ->table('empleados as e')
            ->leftJoin('cargos as c', 'c.id', '=', 'e.cargo_id')
            ->where('e.id', $amonestacion->jefe_id)
            ->select('e.nombres', 'e.apellidos', 'c.nombre as cargo')
            ->first();

        $tipoSancion = match ($amonestacion->tipo_sancion ?? '') {
            'suspension' => 'con Suspensión',
            'escrita'    => 'Escrita',
            default      => 'Verbal',
        };

        $empleadoNombre = $emp
            ? trim($emp->nombres . ' ' . $emp->apellidos)
            : "Empleado #{$amonestacion->empleado_id}";

        $pdf = Pdf::setOptions([
            'isRemoteEnabled' => true,
            'defaultFont'     => 'helvetica',
            'dpi'             => 96,
        ])->loadView('pdf.amonestacion', [
            'amonestacion'   => $amonestacion,
            'tipoLabel'      => $tipoSancion,
            'fecha'          => $amonestacion->fecha_amonestacion->format('d/m/Y'),
            'empleadoNombre' => $empleadoNombre,
            'cargoNombre'    => $emp?->cargo ?? '—',
            'unidad'         => $emp?->sucursal ?? '—',
            'tipoFaltaNombre'=> $amonestacion->tipoFalta?->nombre ?? '—',
            'descripcion'    => $amonestacion->descripcion,
            'observacion'    => $amonestacion->observacion ?? null,
            'accionTomada'   => $amonestacion->accion_tomada ?? null,
            'jefeCargo'      => $jefe?->cargo ?? 'Jefe inmediato',
        ])->setPaper('letter', 'portrait');

        $nombre = 'Amonestacion_' . str_replace(' ', '_', $empleadoNombre) . "_{$id}.pdf";

        return $pdf->download($nombre);
    }

    /**
     * POST /api/rrhh/amonestaciones/{id}/aprobar
     */
    public function aprobar(Request $request, int $id): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($id) {
            $amonestacion = Amonestacion::findOrFail($id);
            if ($r = $this->rechazarSobreSiMismo((int) $amonestacion->empleado_id, 'No puedes aprobar una amonestación tuya.')) return $r;

            // Gerencia de Operaciones: pendiente_gerencia_ops → pendiente_rrhh
            if ($this->esGerenciaOps() && $amonestacion->estado === 'pendiente_gerencia_ops') {
                $amonestacion->update([
                    'estado'      => 'pendiente_rrhh',
                    'aud_usuario' => Auth::user()->email,
                ]);

                $amonestacion->load(['tipoFalta', 'diasSuspension']);
                $enriched = $this->enrichWithEmpleadoData([$amonestacion->toArray()]);
                $data = $enriched[0];
                if (empty($data['empleado_nombre'])) {
                    $data['empleado_nombre'] = 'Empleado #' . ($data['empleado_id'] ?? '?');
                }

                $this->notificarAdminsRrhh(
                    tipo:           'Aprobada por Ops — pendiente RRHH',
                    empleadoNombre: $data['empleado_nombre'],
                    detalles: [
                        'Tipo de falta'   => $amonestacion->tipoFalta?->nombre ?? '—',
                        'Fecha'           => $amonestacion->fecha_amonestacion->format('d/m/Y'),
                        'Descripción'     => $amonestacion->descripcion,
                        'Cargo'           => $data['cargo_nombre'] ?? '—',
                        'Sucursal'        => $data['sucursal_nombre'] ?? '—',
                        'Aprobada por Ops' => Auth::user()->name ?? Auth::user()->email,
                    ],
                    rutaFrontend: 'amonestaciones',
                );

                return response()->json([
                    'success' => true,
                    'data'    => $data,
                    'message' => 'Aprobado por Operaciones. Pendiente de aprobación final por RRHH.',
                ]);
            }

            // RRHH Admin: pendiente_rrhh → aprobado
            if ($this->esAdminRrhh() && in_array($amonestacion->estado, ['pendiente_rrhh', 'pendiente_gerencia_ops'], true)) {
                $amonestacion->update([
                    'estado'          => 'aprobado',
                    'aprobado_por_id' => Auth::user()->id,
                    'aprobado_en'     => now(),
                    'aud_usuario'     => Auth::user()->email,
                ]);

                $amonestacion->load(['tipoFalta', 'diasSuspension']);
                $enriched = $this->enrichWithEmpleadoData([$amonestacion->toArray()]);
                $data = $enriched[0];
                if (empty($data['empleado_nombre'])) {
                    $data['empleado_nombre'] = 'Empleado #' . ($data['empleado_id'] ?? '?');
                }

                return response()->json([
                    'success' => true,
                    'data'    => $data,
                    'message' => 'Amonestación aprobada y efectiva en el expediente.',
                ]);
            }

            return response()->json([
                'success' => false,
                'message' => 'No tienes permiso para aprobar esta amonestación en su estado actual.',
            ], 403);
        });
    }

    /**
     * POST /api/rrhh/amonestaciones/{id}/rechazar
     */
    public function rechazar(Request $request, int $id): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request, $id) {
            $amonestacion = Amonestacion::findOrFail($id);
            if ($r = $this->rechazarSobreSiMismo((int) $amonestacion->empleado_id, 'No puedes rechazar una amonestación tuya.')) return $r;

            $validated = $request->validate([
                'motivo' => 'required|string|min:10|max:1000',
            ]);

            $puedeRechazar =
                ($this->esGerenciaOps() && $amonestacion->estado === 'pendiente_gerencia_ops') ||
                ($this->esAdminRrhh()   && in_array($amonestacion->estado, ['pendiente_rrhh', 'pendiente_gerencia_ops'], true));

            if (!$puedeRechazar) {
                return response()->json([
                    'success' => false,
                    'message' => 'No tienes permiso para rechazar esta amonestación en su estado actual.',
                ], 403);
            }

            $amonestacion->update([
                'estado'          => 'rechazado',
                'aprobado_por_id' => Auth::user()->id,
                'aprobado_en'     => now(),
                'rechazo_motivo'  => $validated['motivo'],
                'aud_usuario'     => Auth::user()->email,
            ]);

            $amonestacion->load(['tipoFalta', 'diasSuspension']);
            $enriched = $this->enrichWithEmpleadoData([$amonestacion->toArray()]);
            $data = $enriched[0];
            if (empty($data['empleado_nombre'])) {
                $data['empleado_nombre'] = 'Empleado #' . ($data['empleado_id'] ?? '?');
            }

            return response()->json(['success' => true, 'data' => $data, 'message' => 'Amonestación rechazada.']);
        });
    }

    /**
     * DELETE /api/rrhh/amonestaciones/{id}
     */
    public function destroy(int $id): JsonResponse
    {
        return $this->captureAndRespond(request(), function () use ($id) {
            $amonestacion = Amonestacion::findOrFail($id);
            if ($r = $this->rechazarSobreSiMismo((int) $amonestacion->empleado_id, 'No puedes eliminar una amonestación tuya.')) return $r;
            $amonestacion->diasSuspension()->delete();
            $amonestacion->delete();

            return response()->json(['success' => true, 'message' => 'Amonestación eliminada.']);
        });
    }
}
