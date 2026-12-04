<?php

namespace App\Http\Controllers\Api\RRHH;

use App\Models\Empleado;
use App\Models\SuspensionEmpleado;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Gestión de suspensiones de contrato de empleados.
 *
 * Un empleado suspendido:
 *  - No aparece en planilla (igual que inactivo)
 *  - Pausa la contabilidad de días (vacaciones, etc.)
 *  - Tiene una fecha inicio y fin (lapso determinado, renovable)
 *  - Se puede adjuntar un documento de respaldo
 */
class SuspensionEmpleadoController extends RRHHBaseController
{
    use \App\Http\Controllers\Api\RRHH\Traits\RRHHCapturesExceptions;

    /**
     * GET /rrhh/empleados/{empleadoId}/suspensiones
     */
    public function index(int $empleadoId): JsonResponse
    {
        return $this->captureAndRespond(request(), function () use ($empleadoId) {
            $suspensiones = SuspensionEmpleado::where('empleado_id', $empleadoId)
                ->orderByDesc('fecha_inicio')
                ->get();

            return response()->json($suspensiones);
        });
    }

    /**
     * POST /rrhh/empleados/{empleadoId}/suspensiones
     * Crea una nueva suspensión y pone el empleado en estado "suspendido".
     */
    public function store(Request $request, int $empleadoId): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request, $empleadoId) {
            $data = $request->validate([
                'fecha_inicio'   => 'required|date',
                'fecha_fin'      => 'required|date|after_or_equal:fecha_inicio',
                'motivo'         => 'nullable|string|max:500',
                'documento_url'  => 'nullable|url|max:500',
            ]);

            $empleado = Empleado::findOrFail($empleadoId);

            DB::connection('pgsql')->transaction(function () use ($data, $empleado, $request) {
                // Cancelar cualquier suspensión activa anterior
                SuspensionEmpleado::where('empleado_id', $empleado->id)
                    ->where('estado', 'activa')
                    ->update(['estado' => 'cancelada', 'updated_at' => now()]);

                SuspensionEmpleado::create([
                    'empleado_id'       => $empleado->id,
                    'fecha_inicio'      => $data['fecha_inicio'],
                    'fecha_fin'         => $data['fecha_fin'],
                    'motivo'            => $data['motivo'] ?? null,
                    'documento_url'     => $data['documento_url'] ?? null,
                    'estado'            => 'activa',
                    'registrado_por_id' => $request->user()?->id,
                    'aud_usuario'       => $request->user()?->email,
                ]);

                $empleado->update(['estado_contrato' => 'suspendido']);
            });

            return response()->json(['ok' => true, 'estado_contrato' => 'suspendido'], 201);
        });
    }

    /**
     * DELETE /rrhh/empleados/{empleadoId}/suspensiones/{id}
     * Cancela la suspensión y restaura el estado del empleado a "activo".
     */
    public function destroy(int $empleadoId, int $id): JsonResponse
    {
        return $this->captureAndRespond(request(), function () use ($empleadoId, $id) {
            $suspension = SuspensionEmpleado::where('empleado_id', $empleadoId)
                ->where('id', $id)
                ->firstOrFail();

            DB::connection('pgsql')->transaction(function () use ($suspension, $empleadoId) {
                $suspension->update(['estado' => 'cancelada']);

                // Solo restaurar si no hay otra suspensión activa
                $hayOtra = SuspensionEmpleado::where('empleado_id', $empleadoId)
                    ->where('estado', 'activa')
                    ->exists();

                if (!$hayOtra) {
                    Empleado::where('id', $empleadoId)
                        ->update(['estado_contrato' => 'activo']);
                }
            });

            return response()->json(['ok' => true, 'estado_contrato' => 'activo']);
        });
    }

    /**
     * POST /rrhh/suspensiones/vencer-expiradas
     * Comando/cron: marca como "vencida" las suspensiones cuya fecha_fin ya pasó
     * y restaura el estado_contrato del empleado a "activo".
     */
    public function vencerExpiradas(): JsonResponse
    {
        return $this->captureAndRespond(request(), function () {
            $hoy = Carbon::now('America/El_Salvador')->toDateString();

            $vencidas = SuspensionEmpleado::where('estado', 'activa')
                ->where('fecha_fin', '<', $hoy)
                ->get();

            foreach ($vencidas as $s) {
                DB::connection('pgsql')->transaction(function () use ($s) {
                    $s->update(['estado' => 'vencida']);

                    $hayOtra = SuspensionEmpleado::where('empleado_id', $s->empleado_id)
                        ->where('estado', 'activa')
                        ->exists();

                    if (!$hayOtra) {
                        Empleado::where('id', $s->empleado_id)
                            ->update(['estado_contrato' => 'activo']);
                    }
                });
            }

            return response()->json(['vencidas' => $vencidas->count()]);
        });
    }
}
