<?php

namespace App\Http\Controllers\Api\RRHH;

use App\Http\Controllers\Controller;
use App\Models\TipoPlanilla;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TipoPlanillaController extends Controller
{
    /** GET /api/rrhh/tipo-planilla — catálogo completo */
    public function index(): JsonResponse
    {
        $tipos = TipoPlanilla::where('activo', true)->orderBy('id')->get();
        return response()->json(['success' => true, 'data' => $tipos]);
    }

    /**
     * GET /api/rrhh/tipo-planilla/empleados
     * Todos los empleados activos con sus tipos de planilla asignados (con fechas).
     */
    public function empleados(): JsonResponse
    {
        $empleados = DB::connection('pgsql')
            ->table('empleados as e')
            ->leftJoin('sucursales as s', 's.id', '=', 'e.sucursal_id')
            ->where('e.activo', true)
            ->orderBy('e.apellidos')
            ->select('e.id', 'e.codigo', 'e.nombres', 'e.apellidos', 's.nombre as sucursal')
            ->get();

        // Mapa empleado_id → tipos (con fechas)
        $asignaciones = DB::table('empleado_tipo_planilla as etp')
            ->join('tipo_planilla as tp', 'tp.id', '=', 'etp.tipo_planilla_id')
            ->select('etp.empleado_id', 'tp.id', 'tp.slug', 'tp.nombre', 'etp.fecha_inicio', 'etp.fecha_fin')
            ->get()
            ->groupBy('empleado_id');

        $data = $empleados->map(function ($emp) use ($asignaciones) {
            $tipos = collect($asignaciones->get($emp->id, []))
                ->map(fn($t) => [
                    'id'          => $t->id,
                    'slug'        => $t->slug,
                    'nombre'      => $t->nombre,
                    'fecha_inicio'=> $t->fecha_inicio,
                    'fecha_fin'   => $t->fecha_fin,
                ])
                ->values();
            return [
                'id'       => $emp->id,
                'codigo'   => $emp->codigo,
                'nombres'  => $emp->nombres,
                'apellidos'=> $emp->apellidos,
                'sucursal' => $emp->sucursal,
                'tipos'    => $tipos,
            ];
        });

        return response()->json(['success' => true, 'data' => $data]);
    }

    /** GET /api/rrhh/empleados/{id}/tipo-planilla — tipos asignados al empleado (con fechas) */
    public function getEmpleado(int $empleadoId): JsonResponse
    {
        $asignados = DB::table('empleado_tipo_planilla as etp')
            ->join('tipo_planilla as tp', 'tp.id', '=', 'etp.tipo_planilla_id')
            ->where('etp.empleado_id', $empleadoId)
            ->select(array_merge(['tp.id', 'tp.slug', 'tp.nombre', 'tp.descripcion', 'etp.fecha_inicio', 'etp.fecha_fin'], $this->tieneManual() ? ['etp.manual'] : []))
            ->orderBy('tp.id')
            ->get();

        return response()->json(['success' => true, 'data' => $asignados]);
    }

    /**
     * PUT /api/rrhh/empleados/{id}/tipo-planilla
     * Body: { tipos: [{tipo_planilla_id, fecha_inicio, fecha_fin?}] }
     * Reemplaza los tipos asignados (sync). Debe tener al menos 1.
     */
    public function syncEmpleado(int $empleadoId, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tipos'                     => 'required|array|min:1',
            'tipos.*.tipo_planilla_id'  => 'required|integer|exists:tipo_planilla,id',
            'tipos.*.fecha_inicio'      => 'required|date',
            'tipos.*.fecha_fin'         => 'nullable|date|after_or_equal:tipos.*.fecha_inicio',
            'tipos.*.manual'            => 'nullable|boolean',
        ]);

        // Eliminar duplicados por tipo_planilla_id (quedarse con el último)
        $tiposMapa = [];
        foreach ($validated['tipos'] as $t) {
            $tiposMapa[$t['tipo_planilla_id']] = $t;
        }

        // Ajuste manual: si no se indica, se conserva el valor anterior del tipo (nuevo = manual)
        $previos = $this->tieneManual()
            ? DB::table('empleado_tipo_planilla')->where('empleado_id', $empleadoId)->pluck('manual', 'tipo_planilla_id')
            : collect();
        $conManual = $this->tieneManual();
        foreach ($tiposMapa as $k => $t) {
            $tiposMapa[$k]['manual'] = array_key_exists('manual', $t) && $t['manual'] !== null
                ? (bool) $t['manual']
                : (isset($previos[$k]) ? (bool) $previos[$k] : true);
        }

        DB::transaction(function () use ($empleadoId, $tiposMapa, $conManual) {
            DB::table('empleado_tipo_planilla')->where('empleado_id', $empleadoId)->delete();
            DB::table('empleado_tipo_planilla')->insert(
                array_map(fn($t) => array_merge([
                    'empleado_id'      => $empleadoId,
                    'tipo_planilla_id' => $t['tipo_planilla_id'],
                    'fecha_inicio'     => $t['fecha_inicio'],
                    'fecha_fin'        => $t['fecha_fin'] ?? null,
                    'created_at'       => now(),
                    'updated_at'       => now(),
                ], $conManual ? ['manual' => $t['manual']] : []), array_values($tiposMapa))
            );
        });

        return $this->getEmpleado($empleadoId);
    }

    /** La columna `manual` existe (la crea la migración del 15/12). */
    private function tieneManual(): bool
    {
        static $v = null;
        return $v ??= \Illuminate\Support\Facades\Schema::hasColumn('empleado_tipo_planilla', 'manual');
    }

    /**
     * GET /api/rrhh/empleados/{id}/condiciones-pago
     * Propina vigente (por cargo o ajuste manual) y datos que le faltan para pagarle.
     */
    public function condiciones(int $empleadoId): JsonResponse
    {
        $cargoId = DB::connection('pgsql')->table('empleados')->where('id', $empleadoId)->value('cargo_id');
        $svc = app(\App\Services\RRHH\CondicionesPagoService::class);
        $rev = $svc->revisar([$empleadoId])[$empleadoId] ?? null;

        return response()->json(['success' => true, 'data' => [
            'propina'   => $svc->propina($empleadoId, $cargoId ? (int) $cargoId : null),
            'faltantes' => $rev['faltantes'] ?? [],
        ]]);
    }

    /**
     * PUT /api/rrhh/empleados/{id}/propina  {modo: cargo|si|no, puntos?, desde, motivo?}
     * Ajuste manual de propina: cierra el ajuste vigente y, si no es "según cargo", crea uno nuevo.
     */
    public function guardarPropina(int $empleadoId, Request $request): JsonResponse
    {
        $v = $request->validate([
            'modo'   => 'required|in:cargo,si,no',
            'puntos' => 'required_if:modo,si|nullable|numeric|min:0.01|max:99',
            'desde'  => 'required|date',
            'motivo' => 'nullable|string|max:300',
        ]);
        $desde = \Carbon\Carbon::parse($v['desde'])->toDateString();

        DB::connection('rrhh')->transaction(function () use ($empleadoId, $v, $desde) {
            // Ajustes que empiezan desde esa fecha se reemplazan; el vigente se cierra el día anterior
            \App\Models\RRHH\PropinaPuntosEmpleado::where('empleado_id', $empleadoId)->where('fecha_desde', '>=', $desde)->delete();
            \App\Models\RRHH\PropinaPuntosEmpleado::where('empleado_id', $empleadoId)
                ->where(fn ($q) => $q->whereNull('fecha_hasta')->orWhere('fecha_hasta', '>=', $desde))
                ->update(['fecha_hasta' => \Carbon\Carbon::parse($desde)->subDay()->toDateString(), 'updated_at' => now()]);

            if ($v['modo'] !== 'cargo') {
                \App\Models\RRHH\PropinaPuntosEmpleado::create([
                    'empleado_id'             => $empleadoId,
                    'puntos_propina'          => $v['modo'] === 'si' ? round((float) $v['puntos'], 2) : 0,
                    'aplica_propina_override' => $v['modo'] === 'si',
                    'fecha_desde'             => $desde,
                    'fecha_hasta'             => null,
                    'motivo'                  => $v['motivo'] ?? 'Ajuste manual desde el expediente',
                    'registrado_por'          => \Illuminate\Support\Facades\Auth::id(),
                ]);
            }
        });

        return $this->condiciones($empleadoId);
    }

    /**
     * GET /api/rrhh/tipo-planilla/datos-faltantes
     * Empleados activos a los que les falta algún dato para pagarles según sus planillas y propina.
     */
    public function datosFaltantes(): JsonResponse
    {
        $rev = app(\App\Services\RRHH\CondicionesPagoService::class)->revisar();
        $filas = collect($rev)->filter(fn ($r) => !empty($r['faltantes']))
            ->map(fn ($r) => [
                'empleado_id' => $r['empleado_id'], 'codigo' => $r['codigo'], 'apellidos' => $r['apellidos'],
                'nombres' => $r['nombres'], 'cargo' => $r['cargo'], 'sucursal' => $r['sucursal'],
                'planillas' => implode(', ', array_filter([$r['salarios'] ? 'Salarios' : null, $r['honorarios'] ? 'Honorarios' : null,
                    $r['propina'] ? 'Propina' . ($r['propina_fuente'] === 'manual' ? ' (manual)' : '') : null])) ?: '—',
                'faltan' => implode('; ', array_map(fn ($x) => $x['planilla'] . ': ' . $x['dato'], $r['faltantes'])),
                'cantidad' => count($r['faltantes']),
            ])
            ->sortBy([['sucursal', 'asc'], ['apellidos', 'asc']])->values();

        return response()->json(['success' => true, 'data' => [
            'filas' => $filas, 'revisados' => count($rev), 'con_faltantes' => $filas->count(),
        ]]);
    }
}
