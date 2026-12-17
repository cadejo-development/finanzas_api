<?php

namespace App\Http\Controllers\Api\RRHH;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Revisión y aprobación de horas extras antes del cierre de planilla.
 *
 * El gerente ve las horas calculadas para cada empleado en la quincena
 * y puede marcarlas como "aprobada" (se pagan) o "compensada" (no se pagan).
 * La planilla solo excluye extras marcadas como "compensada".
 */
class AprobacionHorasExtrasController extends RRHHBaseController
{
    use \App\Http\Controllers\Api\RRHH\Traits\RRHHCapturesExceptions;

    /**
     * GET /rrhh/aprobaciones-horas-extras
     * Params: anio, mes, quincena, sucursal_id?
     *
     * Devuelve la lista de empleados con sus horas calculadas y estado de aprobación.
     */
    public function index(Request $request): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request) {
            $request->validate([
                'anio'      => 'required|integer|min:2020',
                'mes'       => 'required|integer|min:1|max:12',
                'quincena'  => 'required|integer|in:1,2',
            ]);

            $anio     = (int) $request->anio;
            $mes      = (int) $request->mes;
            $quincena = (int) $request->quincena;

            // Período de TRABAJO (vencidas: Q1 paga trabajo de Q2 anterior, Q2 paga Q1 mismo mes)
            [$desde, $hasta] = $this->periodoTrabajo($anio, $mes, $quincena);

            // IDs de empleados visibles para este usuario
            $empIds = $this->resolverEmpleadosIds($request);
            if (empty($empIds)) {
                return response()->json([]);
            }

            // Calcular horas desde horarios
            $horasMap = $this->calcularHorasExtras($empIds, $desde, $hasta);

            // Cargar aprobaciones existentes para esta quincena
            $aprobaciones = DB::connection('rrhh')
                ->table('aprobaciones_horas_extras')
                ->whereIn('empleado_id', $empIds)
                ->where('anio', $anio)->where('mes', $mes)->where('quincena', $quincena)
                ->get()
                ->keyBy('empleado_id');

            // Datos de empleados
            $empleados = DB::connection('pgsql')
                ->table('empleados as e')
                ->join('cargos as c', 'c.id', '=', 'e.cargo_id')
                ->leftJoin('sucursales as s', 's.id', '=', 'e.sucursal_id')
                ->whereIn('e.id', $empIds)
                ->select('e.id', 'e.nombres', 'e.apellidos', 'c.nombre as cargo', 's.nombre as sucursal')
                ->get()
                ->keyBy('id');

            $resultado = collect($horasMap)
                ->filter(fn($h) => $h > 0)
                ->map(function ($horas, $eid) use ($empleados, $aprobaciones, $anio, $mes, $quincena) {
                    $emp  = $empleados[$eid] ?? null;
                    $apro = $aprobaciones[$eid] ?? null;
                    return [
                        'empleado_id'       => $eid,
                        'nombre'            => $emp ? "{$emp->nombres} {$emp->apellidos}" : "Empleado #{$eid}",
                        'cargo'             => $emp?->cargo ?? '',
                        'sucursal'          => $emp?->sucursal ?? '',
                        'horas_calculadas'  => $horas,
                        'estado'            => $apro?->estado ?? 'pendiente',
                        'notas'             => $apro?->notas ?? null,
                        'aprobacion_id'     => $apro?->id ?? null,
                    ];
                })
                ->values();

            return response()->json([
                'periodo'     => ['anio' => $anio, 'mes' => $mes, 'quincena' => $quincena],
                'trabajo'     => ['desde' => $desde, 'hasta' => $hasta],
                'aprobaciones' => $resultado,
            ]);
        });
    }

    /**
     * POST /rrhh/aprobaciones-horas-extras
     * Body: { anio, mes, quincena, empleado_id, estado: aprobada|compensada|pendiente, notas? }
     *
     * Crea o actualiza la aprobación para un empleado en una quincena.
     */
    public function store(Request $request): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request) {
            $data = $request->validate([
                'anio'        => 'required|integer|min:2020',
                'mes'         => 'required|integer|min:1|max:12',
                'quincena'    => 'required|integer|in:1,2',
                'empleado_id' => 'required|integer',
                'estado'      => 'required|in:pendiente,aprobada,compensada',
                'notas'       => 'nullable|string|max:500',
                'horas_calculadas' => 'nullable|numeric|min:0',
            ]);

            if ($r = $this->validarQuienAprueba([(int) $data['empleado_id']])) return $r;

            $ahora = now();

            DB::connection('rrhh')->table('aprobaciones_horas_extras')->upsert(
                [[
                    'empleado_id'      => $data['empleado_id'],
                    'anio'             => $data['anio'],
                    'mes'              => $data['mes'],
                    'quincena'         => $data['quincena'],
                    'horas_calculadas' => $data['horas_calculadas'] ?? 0,
                    'estado'           => $data['estado'],
                    'notas'            => $data['notas'] ?? null,
                    'gestionado_por_id' => $request->user()?->id,
                    'aud_usuario'      => $request->user()?->email,
                    'created_at'       => $ahora,
                    'updated_at'       => $ahora,
                ]],
                ['empleado_id', 'anio', 'mes', 'quincena'],
                ['estado', 'notas', 'horas_calculadas', 'gestionado_por_id', 'aud_usuario', 'updated_at']
            );

            return response()->json(['ok' => true]);
        });
    }

    /**
     * POST /rrhh/aprobaciones-horas-extras/bulk
     * Body: { anio, mes, quincena, items: [{empleado_id, estado, notas?, horas_calculadas?}] }
     *
     * Aprueba/compensa múltiples empleados de una vez.
     */
    public function bulk(Request $request): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request) {
            $data = $request->validate([
                'anio'               => 'required|integer|min:2020',
                'mes'                => 'required|integer|min:1|max:12',
                'quincena'           => 'required|integer|in:1,2',
                'items'              => 'required|array|min:1',
                'items.*.empleado_id' => 'required|integer',
                'items.*.estado'     => 'required|in:pendiente,aprobada,compensada',
                'items.*.notas'      => 'nullable|string|max:500',
                'items.*.horas_calculadas' => 'nullable|numeric|min:0',
            ]);

            if ($r = $this->validarQuienAprueba(array_map(fn ($i) => (int) $i['empleado_id'], $data['items']))) return $r;

            $ahora = now();
            $rows  = [];
            foreach ($data['items'] as $item) {
                $rows[] = [
                    'empleado_id'       => $item['empleado_id'],
                    'anio'              => $data['anio'],
                    'mes'               => $data['mes'],
                    'quincena'          => $data['quincena'],
                    'horas_calculadas'  => $item['horas_calculadas'] ?? 0,
                    'estado'            => $item['estado'],
                    'notas'             => $item['notas'] ?? null,
                    'gestionado_por_id' => $request->user()?->id,
                    'aud_usuario'       => $request->user()?->email,
                    'created_at'        => $ahora,
                    'updated_at'        => $ahora,
                ];
            }

            DB::connection('rrhh')->table('aprobaciones_horas_extras')->upsert(
                $rows,
                ['empleado_id', 'anio', 'mes', 'quincena'],
                ['estado', 'notas', 'horas_calculadas', 'gestionado_por_id', 'aud_usuario', 'updated_at']
            );

            return response()->json(['ok' => true, 'procesados' => count($rows)]);
        });
    }

    // ── Helpers ────────────────────────────────────────────────────────────────

    /**
     * Nadie aprueba sus propias horas extras, y las de los Gerentes de Sucursal
     * las decide únicamente Gerencia de Operaciones.
     */
    private function validarQuienAprueba(array $empIds): ?JsonResponse
    {
        $propio = null;
        try { $propio = (int) $this->getJefeEmpleado()->id; } catch (\Throwable) {}
        if ($propio && in_array($propio, $empIds, true)) {
            return response()->json(['success' => false, 'message' => 'No puedes aprobar tus propias horas extras: las decide Gerencia de Operaciones.'], 403);
        }
        if (!$this->esGerenciaOps()) {
            $gerentes = DB::connection('pgsql')->table('empleados as e')->join('cargos as c', 'c.id', '=', 'e.cargo_id')
                ->whereIn('e.id', $empIds)->where('c.nombre', 'ilike', 'gerente de sucursal')->count();
            if ($gerentes > 0) {
                return response()->json(['success' => false, 'message' => 'Las horas extras de los Gerentes de Sucursal las decide Gerencia de Operaciones.'], 403);
            }
        }
        return null;
    }

    private function periodoTrabajo(int $anio, int $mes, int $quincena): array
    {
        if ($quincena === 1) {
            $mesTrab  = $mes === 1 ? 12 : $mes - 1;
            $anioTrab = $mes === 1 ? $anio - 1 : $anio;
            $desde = \Carbon\Carbon::create($anioTrab, $mesTrab, 16)->toDateString();
            $hasta = \Carbon\Carbon::create($anioTrab, $mesTrab)->endOfMonth()->toDateString();
        } else {
            $desde = \Carbon\Carbon::create($anio, $mes, 1)->toDateString();
            $hasta = \Carbon\Carbon::create($anio, $mes, 15)->toDateString();
        }
        return [$desde, $hasta];
    }

    private function calcularHorasExtras(array $empIds, string $desde, string $hasta): array
    {
        $horarios = DB::connection('pgsql')
            ->table('horarios_empleado')
            ->whereIn('empleado_id', $empIds)
            ->whereBetween('fecha', [$desde, $hasta])
            ->where('tipo', 'normal')
            ->whereNotNull('hora_inicio')
            ->whereNotNull('hora_fin')
            ->get(['empleado_id', 'fecha', 'hora_inicio', 'hora_fin']);

        $toMins  = fn(string $t): int => (int) explode(':', $t)[0] * 60 + (int) (explode(':', $t)[1] ?? 0);
        $horasNoct = function (int $i, int $f): float {
            $n = 0;
            $z2s = max($i, 19 * 60); $z2e = min($f, 24 * 60);
            if ($z2e > $z2s) $n += $z2e - $z2s;
            if ($f > 24 * 60) $n += min($f, 30 * 60) - 24 * 60;
            return $n / 60.0;
        };

        $grouped = [];
        foreach ($horarios as $h) {
            $grouped[(int) $h->empleado_id][$h->fecha][] = $h;
        }

        $result = [];
        foreach ($grouped as $eid => $dias) {
            $result[$eid] = 0.0;
            foreach ($dias as $turnos) {
                $totalH = 0.0; $totalN = 0.0;
                foreach ($turnos as $t) {
                    $i = $toMins($t->hora_inicio); $f = $toMins($t->hora_fin);
                    if ($f <= $i) $f += 1440;
                    $totalH += ($f - $i) / 60.0;
                    $totalN += $horasNoct($i, $f);
                }
                $maxHoras = $totalN > 4 ? 7 : 8;
                $result[$eid] += max(0.0, $totalH - $maxHoras);
            }
        }

        return array_map(fn($h) => round($h, 2), $result);
    }
}
