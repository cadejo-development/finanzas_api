<?php

namespace App\Http\Controllers\Api\RRHH;

use App\Http\Controllers\Api\RRHH\Traits\RRHHCapturesExceptions;
use App\Models\RRHH\PlanillaAguinaldo;
use App\Models\RRHH\PlanillaAguinaldoLinea;
use App\Services\RRHH\PlanillaAguinaldoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class PlanillaAguinaldoController extends RRHHBaseController
{
    use RRHHCapturesExceptions;
    public function __construct(
        private PlanillaAguinaldoService $svc,
    ) {}

    // ─── Listado ─────────────────────────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        $query = PlanillaAguinaldo::query();

        if ($anio = $request->input('anio')) {
            $query->where('anio', (int) $anio);
        }

        $planillas = $query->orderByDesc('anio')->get();

        return response()->json(['success' => true, 'data' => $planillas]);
    }

    // ─── Detalle ─────────────────────────────────────────────────────────────

    public function show(int $id): JsonResponse
    {
        $planilla  = PlanillaAguinaldo::with('lineas')->findOrFail($id);
        $empIds    = $planilla->lineas->pluck('empleado_id')->unique()->all();
        $empleados = $this->buildEmpleadosMap($empIds);

        $lineas = $planilla->lineas->map(function ($l) use ($empleados) {
            $arr = $l->toArray();
            $emp = $empleados[$l->empleado_id] ?? null;
            $arr['empleado_nombre']     = $emp ? trim($emp->nombres . ' ' . $emp->apellidos) : "Empleado #{$l->empleado_id}";
            $arr['empleado_apellidos']  = $emp?->apellidos;
            $arr['empleado_nombres']    = $emp?->nombres;
            $arr['empleado_codigo']     = $emp?->codigo;
            $arr['cargo_nombre']        = $emp?->cargo_nombre;
            $arr['sucursal_nombre']     = $emp?->sucursal_nombre;
            $arr['departamento_nombre'] = $emp?->departamento_nombre;
            return $arr;
        })->sortBy(fn($l) => strtolower($l['empleado_apellidos'] ?? ''))->values();

        return response()->json([
            'success' => true,
            'data'    => array_merge($planilla->toArray(), ['lineas' => $lineas]),
        ]);
    }

    // ─── Generar ─────────────────────────────────────────────────────────────

    public function generar(Request $request): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request) {
            $validated = $request->validate([
                'anio'       => 'required|integer|min:2020|max:2099',
                'fecha_pago' => 'nullable|date',
            ]);

            $anio      = (int) $validated['anio'];
            $fechaPago = $validated['fecha_pago'] ?? null;

            // No regenerar si está cerrada
            $existing = PlanillaAguinaldo::where('anio', $anio)->first();
            if ($existing && $existing->estado === 'cerrada') {
                return response()->json([
                    'success' => false,
                    'message' => 'No se puede regenerar una planilla de aguinaldo cerrada.',
                ], 422);
            }

            $planilla = $this->svc->generar($anio, $fechaPago, Auth::id());

            return response()->json([
                'success' => true,
                'message' => "Planilla de aguinaldo {$anio} generada correctamente.",
                'data'    => $planilla,
            ]);
        });
    }

    // ─── Recalcular ───────────────────────────────────────────────────────────

    public function recalcular(int $id, Request $request): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($id) {
            $planilla = PlanillaAguinaldo::findOrFail($id);

            if ($planilla->estado === 'cerrada') {
                return response()->json([
                    'success' => false,
                    'message' => 'No se puede recalcular una planilla cerrada.',
                ], 422);
            }

            $planilla = $this->svc->recalcular($planilla);

            return response()->json([
                'success' => true,
                'message' => 'Planilla recalculada correctamente.',
                'data'    => $planilla,
            ]);
        });
    }

    // ─── Cerrar ───────────────────────────────────────────────────────────────

    public function cerrar(int $id, Request $request): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($id) {
            $planilla = PlanillaAguinaldo::findOrFail($id);

            if ($planilla->estado === 'cerrada') {
                return response()->json(['success' => false, 'message' => 'La planilla ya está cerrada.'], 422);
            }

            if ($planilla->total_empleados === 0) {
                return response()->json(['success' => false, 'message' => 'No se puede cerrar una planilla sin empleados.'], 422);
            }

            $planilla->update(['estado' => 'cerrada']);

            return response()->json([
                'success' => true,
                'message' => "Planilla de aguinaldo {$planilla->anio} cerrada correctamente.",
                'data'    => $planilla->fresh(),
            ]);
        });
    }

    // ─── Update línea (override días / excluir / restaurar) ──────────────────

    public function updateLinea(int $id, int $lineaId, Request $request): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($id, $lineaId, $request) {
            $planilla = PlanillaAguinaldo::findOrFail($id);

            if ($planilla->estado === 'cerrada') {
                return response()->json(['success' => false, 'message' => 'No se puede modificar una planilla cerrada.'], 422);
            }

            $linea = PlanillaAguinaldoLinea::where('planilla_aguinaldo_id', $id)
                ->where('id', $lineaId)
                ->firstOrFail();

            $validated = $request->validate([
                'dias_override' => 'nullable|numeric|min:0|max:21',
                'monto_manual'  => 'nullable|numeric|min:0|max:100000',
                'estado'        => 'nullable|in:activo,excluido',
                'notas'         => 'nullable|string|max:500',
            ]);

            $changes = [];
            if (array_key_exists('dias_override', $validated)) {
                $changes['dias_override'] = $validated['dias_override'];
                $changes['override_por']  = Auth::id();
            }
            if (array_key_exists('monto_manual', $validated)) {
                $changes['monto_manual'] = $validated['monto_manual'];
                $changes['override_por'] = Auth::id();
            }
            if (isset($validated['estado'])) {
                $changes['estado'] = $validated['estado'];
            }
            if (isset($validated['notas'])) {
                $changes['notas'] = $validated['notas'];
            }

            $linea->update($changes);

            // Recalcular montos de esta línea si cambió el override de días o el monto manual
            if (array_key_exists('dias_override', $validated) || array_key_exists('monto_manual', $validated)) {
                $f = $linea->fresh();
                $diasEfectivos = $f->dias_override !== null ? (float) $f->dias_override : (float) $f->dias_calculado;
                [$bruto, $isr, $neto, $pgr] = $this->svc->montos($diasEfectivos, (float) $f->salario_base,
                    $f->monto_manual !== null ? (float) $f->monto_manual : null, (float) $planilla->exencion_isr, (int) $f->empleado_id);
                $linea->update([
                    'descuento_procuraduria' => $pgr,
                    'aguinaldo_bruto' => $bruto,
                    'isr_aguinaldo'   => $isr,
                    'aguinaldo_neto'  => $neto,
                ]);
            }

            // Recalcular totales de la planilla
            $this->recalcularTotales($planilla);

            return response()->json([
                'success' => true,
                'message' => 'Línea actualizada.',
                'data'    => $linea->fresh(),
            ]);
        });
    }

    // ─── Agregar persona a mano ───────────────────────────────────────────────

    /**
     * POST /rrhh/planillas-aguinaldo/{id}/lineas
     * Agrega a alguien que no entra automáticamente (p. ej. de honorarios) con el aguinaldo indicado.
     * Si ya tenía una línea (excluida), la reactiva con ese monto.
     */
    public function storeLinea(int $id, Request $request): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($id, $request) {
            $planilla = PlanillaAguinaldo::findOrFail($id);
            if ($planilla->estado === 'cerrada') {
                return response()->json(['success' => false, 'message' => 'No se puede modificar una planilla cerrada.'], 422);
            }
            $v = $request->validate([
                'empleado_id' => 'required|integer',
                'monto'       => 'required|numeric|min:0.01|max:100000',
                'notas'       => 'nullable|string|max:500',
            ]);
            $emp = DB::connection('pgsql')->table('empleados')->where('id', $v['empleado_id'])
                ->first(['id', 'fecha_ingreso', 'salario_base']);
            if (!$emp) {
                return response()->json(['success' => false, 'message' => 'Empleado no encontrado.'], 422);
            }
            $salario = (float) ($emp->salario_base ?? 0);
            [$bruto, $isr, $neto, $pgr] = $this->svc->montos(0, $salario, (float) $v['monto'], (float) $planilla->exencion_isr, (int) $emp->id);
            $datos = [
                'estado'          => 'activo',
                'manual'          => true,
                'monto_manual'    => round((float) $v['monto'], 2),
                'salario_base'    => $salario,
                'aguinaldo_bruto' => $bruto,
                'isr_aguinaldo'   => $isr,
                'aguinaldo_neto'  => $neto,
                'descuento_procuraduria' => $pgr,
                'override_por'    => Auth::id(),
                'notas'           => $v['notas'] ?? 'Agregado a mano',
            ];
            $linea = PlanillaAguinaldoLinea::where('planilla_aguinaldo_id', $id)->where('empleado_id', $emp->id)->first();
            if ($linea) {
                $linea->update($datos);
            } else {
                $linea = PlanillaAguinaldoLinea::create($datos + [
                    'planilla_aguinaldo_id' => $id,
                    'empleado_id'           => $emp->id,
                    'fecha_ingreso'         => $emp->fecha_ingreso ? substr((string) $emp->fecha_ingreso, 0, 10) : now()->toDateString(),
                    'anios_antiguedad'      => 0,
                    'tramo'                 => 'manual',
                    'dias_calculado'        => 0,
                ]);
            }
            $this->recalcularTotales($planilla);

            return response()->json(['success' => true, 'message' => 'Persona agregada al aguinaldo.', 'data' => $linea->fresh()]);
        });
    }

    // ─── Exportar (data para Excel) ───────────────────────────────────────────

    public function exportar(int $id): JsonResponse
    {
        $planilla  = PlanillaAguinaldo::with(['lineas' => fn($q) => $q->where('estado', 'activo')])->findOrFail($id);
        $empIds    = $planilla->lineas->pluck('empleado_id')->unique()->all();
        $empleados = $this->buildEmpleadosMap($empIds);

        $cuentasMap = DB::connection('rrhh')
            ->table('expediente_cuentas_banco')
            ->whereIn('empleado_id', $empIds)
            ->where('es_principal', true)
            ->select('empleado_id', 'banco', 'numero_cuenta')
            ->get()
            ->keyBy('empleado_id');

        $lineas = $planilla->lineas->map(function ($l) use ($empleados, $cuentasMap) {
            $emp    = $empleados[$l->empleado_id] ?? null;
            $cuenta = $cuentasMap[$l->empleado_id] ?? null;

            return [
                'empleado_id'          => $l->empleado_id,
                'empleado_codigo'      => $emp?->codigo,
                'empleado_nombre'      => $emp ? trim($emp->nombres . ' ' . $emp->apellidos) : "Empleado #{$l->empleado_id}",
                'cargo_nombre'         => $emp?->cargo_nombre,
                'sucursal_nombre'      => $emp?->sucursal_nombre,
                'departamento_nombre'  => $emp?->departamento_nombre,
                'fecha_ingreso'        => $l->fecha_ingreso,
                'fecha_desvinculacion' => $l->fecha_desvinculacion,
                'anios_antiguedad'     => $l->anios_antiguedad,
                'tramo'                => $l->tramo,
                'dias_calculado'       => $l->dias_calculado,
                'dias_override'        => $l->dias_override,
                'dias'                 => $l->dias,
                'salario_base'         => $l->salario_base,
                'aguinaldo_bruto'      => $l->aguinaldo_bruto,
                'isr_aguinaldo'        => $l->isr_aguinaldo,
                'descuento_procuraduria' => $l->descuento_procuraduria,
                'aguinaldo_neto'       => $l->aguinaldo_neto,
                'banco'                => $cuenta?->banco,
                'numero_cuenta'        => $cuenta?->numero_cuenta,
                'notas'                => $l->notas,
            ];
        })->sortBy(fn($l) => strtolower($l['empleado_nombre']))->values();

        return response()->json([
            'success' => true,
            'data'    => [
                'planilla' => $planilla->toArray(),
                'lineas'   => $lineas,
            ],
        ]);
    }

    // ─── Helpers privados ─────────────────────────────────────────────────────

    private function buildEmpleadosMap(array $empIds): \Illuminate\Support\Collection
    {
        if (empty($empIds)) return collect([]);

        return DB::connection('pgsql')
            ->table('empleados as e')
            ->leftJoin('cargos as c', 'e.cargo_id', '=', 'c.id')
            ->leftJoin('sucursales as s', 'e.sucursal_id', '=', 's.id')
            ->leftJoin('departamentos as d', 'e.departamento_id', '=', 'd.id')
            ->whereIn('e.id', $empIds)
            ->select(
                'e.id', 'e.codigo', 'e.nombres', 'e.apellidos',
                'c.nombre as cargo_nombre',
                's.nombre as sucursal_nombre',
                'd.nombre as departamento_nombre',
            )
            ->get()
            ->keyBy('id');
    }

    private function recalcularTotales(PlanillaAguinaldo $planilla): void
    {
        $totals = DB::connection('rrhh')
            ->table('planilla_aguinaldo_lineas')
            ->where('planilla_aguinaldo_id', $planilla->id)
            ->where('estado', 'activo')
            ->selectRaw('SUM(aguinaldo_bruto) as total_bruto, SUM(isr_aguinaldo) as total_isr, SUM(aguinaldo_neto) as total_neto, COUNT(*) as total_empleados')
            ->first();

        $planilla->update([
            'total_bruto'     => round((float) ($totals->total_bruto ?? 0), 2),
            'total_isr'       => round((float) ($totals->total_isr ?? 0), 2),
            'total_neto'      => round((float) ($totals->total_neto ?? 0), 2),
            'total_empleados' => (int) ($totals->total_empleados ?? 0),
        ]);
    }
}
