<?php

namespace App\Http\Controllers\Api\RRHH;

use App\Models\RRHH\PropinaAdicionalConfig;
use App\Models\RRHH\PropinaConfigSucursal;
use App\Models\RRHH\PropinaFija;
use App\Models\RRHH\PropinaPuntosEmpleado;
use App\Models\RRHH\PropinaPuntosCargo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PropinasMantenimientoController extends RRHHBaseController
{
    // ─── Configuración por sucursal ──────────────────────────────────────────

    public function getConfigSucursales(): JsonResponse
    {
        $configs = PropinaConfigSucursal::orderBy('sucursal_id')->get();

        // Enriquecer con nombre de sucursal
        $sucursales = DB::connection('pgsql')
            ->table('sucursales')
            ->whereIn('id', $configs->pluck('sucursal_id'))
            ->pluck('nombre', 'id');

        $data = $configs->map(fn($c) => array_merge($c->toArray(), [
            'sucursal_nombre' => $sucursales[$c->sucursal_id] ?? null,
        ]));

        return response()->json(['success' => true, 'data' => $data]);
    }

    public function updateConfigSucursal(Request $request, int $id): JsonResponse
    {
        $config = PropinaConfigSucursal::findOrFail($id);

        $validated = $request->validate([
            'nombre_grupo'               => 'nullable|string|max:100',
            'pct_propina_sobre_venta'    => 'required|numeric|min:0|max:1',
            'pct_distribucion_empleados' => 'required|numeric|min:0|max:1',
            'monto_fijo_mensual'         => 'nullable|numeric|min:0',
            'puntos_tabla'               => 'nullable|numeric|min:0|max:999',
            'escalon_venta'              => 'nullable|numeric|min:0',
            'pct_piso'                   => 'nullable|numeric|min:0|max:1',
            'quincenas_piso'             => 'nullable|integer|min:1|max:24',
            'dias_quincena_1'            => 'required|integer|min:1|max:16',
            'dias_quincena_2'            => 'required|integer|min:1|max:16',
            'activa'                     => 'boolean',
            'notas'                      => 'nullable|string',
        ]);

        $config->update($validated);
        return response()->json(['success' => true, 'data' => $config]);
    }

    public function storeConfigSucursal(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sucursal_id'                => 'required|integer',
            'nombre_grupo'               => 'nullable|string|max:100',
            'pct_propina_sobre_venta'    => 'required|numeric|min:0|max:1',
            'pct_distribucion_empleados' => 'required|numeric|min:0|max:1',
            'monto_fijo_mensual'         => 'nullable|numeric|min:0',
            'puntos_tabla'               => 'nullable|numeric|min:0|max:999',
            'escalon_venta'              => 'nullable|numeric|min:0',
            'pct_piso'                   => 'nullable|numeric|min:0|max:1',
            'quincenas_piso'             => 'nullable|integer|min:1|max:24',
            'dias_quincena_1'            => 'required|integer|min:1|max:16',
            'dias_quincena_2'            => 'required|integer|min:1|max:16',
            'activa'                     => 'boolean',
        ]);

        $config = PropinaConfigSucursal::create($validated);
        return response()->json(['success' => true, 'data' => $config], 201);
    }

    // ─── Puntos por cargo ────────────────────────────────────────────────────

    public function getPuntosCargo(): JsonResponse
    {
        $puntos = PropinaPuntosCargo::orderBy('cargo_id')->get();

        $cargoIds = $puntos->pluck('cargo_id')->all();

        $cargos = DB::connection('pgsql')
            ->table('cargos')
            ->whereIn('id', $cargoIds)
            ->pluck('nombre', 'id');

        $data = $puntos->map(fn($cfg) => [
            'cargo_id'       => $cfg->cargo_id,
            'cargo_nombre'   => $cargos[$cfg->cargo_id] ?? "Cargo #{$cfg->cargo_id}",
            'puntos_propina' => (float) $cfg->puntos_propina,
            'aplica_propina' => (bool) $cfg->aplica_propina,
            'config_id'      => $cfg->id,
            'notas'          => $cfg->notas,
        ])->sortBy('cargo_nombre')->values();

        return response()->json(['success' => true, 'data' => $data]);
    }

    public function upsertPuntosCargo(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'cargo_id'       => 'required|integer',
            'puntos_propina' => 'required|numeric|min:0|max:5',
            'aplica_propina' => 'sometimes|boolean',
            'notas'          => 'nullable|string',
        ]);

        $config = PropinaPuntosCargo::updateOrCreate(
            ['cargo_id' => $validated['cargo_id']],
            [
                'puntos_propina' => $validated['puntos_propina'],
                'aplica_propina' => $validated['aplica_propina'] ?? false,
                'notas'          => $validated['notas'] ?? null,
            ]
        );

        return response()->json(['success' => true, 'data' => $config]);
    }

    // ─── Puntos por empleado (overrides) ─────────────────────────────────────

    public function getPuntosEmpleado(Request $request): JsonResponse
    {
        $query = PropinaPuntosEmpleado::orderByDesc('fecha_desde');

        if ($request->filled('empleado_id')) {
            $query->where('empleado_id', $request->empleado_id);
        }

        $registros = $query->get();

        $empIds = $registros->pluck('empleado_id')->unique();
        $empleados = DB::connection('pgsql')
            ->table('empleados as e')
            ->join('cargos as c', 'c.id', '=', 'e.cargo_id')
            ->whereIn('e.id', $empIds)
            ->select('e.id', 'e.nombres', 'e.apellidos', 'c.nombre as cargo_nombre')
            ->get()->keyBy('id');

        $data = $registros->map(fn($r) => array_merge($r->toArray(), [
            'empleado_nombre' => isset($empleados[$r->empleado_id])
                ? trim($empleados[$r->empleado_id]->nombres . ' ' . $empleados[$r->empleado_id]->apellidos)
                : null,
            'cargo_nombre' => $empleados[$r->empleado_id]?->cargo_nombre,
        ]));

        return response()->json(['success' => true, 'data' => $data]);
    }

    public function storePuntosEmpleado(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'empleado_id'    => 'required|integer',
            'puntos_propina' => 'required|numeric|min:0|max:5',
            'fecha_desde'    => 'required|date',
            'fecha_hasta'    => 'nullable|date|after_or_equal:fecha_desde',
            'motivo'         => 'nullable|string|max:300',
        ]);

        $validated['registrado_por'] = auth()->id();

        $registro = PropinaPuntosEmpleado::create($validated);
        return response()->json(['success' => true, 'data' => $registro], 201);
    }

    public function updatePuntosEmpleado(Request $request, int $id): JsonResponse
    {
        $registro = PropinaPuntosEmpleado::findOrFail($id);

        $validated = $request->validate([
            'puntos_propina' => 'required|numeric|min:0|max:5',
            'fecha_desde'    => 'required|date',
            'fecha_hasta'    => 'nullable|date|after_or_equal:fecha_desde',
            'motivo'         => 'nullable|string|max:300',
        ]);

        $registro->update($validated);
        return response()->json(['success' => true, 'data' => $registro]);
    }

    public function destroyPuntosEmpleado(int $id): JsonResponse
    {
        PropinaPuntosEmpleado::findOrFail($id)->delete();
        return response()->json(['success' => true]);
    }

    // ─── Propina adicional por cargo/sucursal ─────────────────────────────────

    public function getAdicionales(): JsonResponse
    {
        $configs = PropinaAdicionalConfig::orderBy('sucursal_id')->orderBy('cargo_id')->get();

        $cargoIds   = $configs->pluck('cargo_id')->filter()->unique();
        $sucIds     = $configs->pluck('sucursal_id')->filter()->unique();

        $cargos = DB::connection('pgsql')->table('cargos')->whereIn('id', $cargoIds)->pluck('nombre', 'id');
        $sucs   = DB::connection('pgsql')->table('sucursales')->whereIn('id', $sucIds)->pluck('nombre', 'id');

        $data = $configs->map(fn($c) => array_merge($c->toArray(), [
            'cargo_nombre'    => $c->cargo_id    ? ($cargos[$c->cargo_id] ?? null)    : 'Todos',
            'sucursal_nombre' => $c->sucursal_id ? ($sucs[$c->sucursal_id] ?? null)   : 'Todas',
        ]));

        return response()->json(['success' => true, 'data' => $data]);
    }

    public function storeAdicional(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sucursal_id' => 'nullable|integer',
            'cargo_id'    => 'nullable|integer',
            'monto'       => 'required|numeric|min:0',
            'descripcion' => 'nullable|string|max:200',
            'activa'      => 'boolean',
        ]);

        $config = PropinaAdicionalConfig::create($validated);
        return response()->json(['success' => true, 'data' => $config], 201);
    }

    public function updateAdicional(Request $request, int $id): JsonResponse
    {
        $config = PropinaAdicionalConfig::findOrFail($id);

        $validated = $request->validate([
            'sucursal_id' => 'nullable|integer',
            'cargo_id'    => 'nullable|integer',
            'monto'       => 'required|numeric|min:0',
            'descripcion' => 'nullable|string|max:200',
            'activa'      => 'boolean',
        ]);

        $config->update($validated);
        return response()->json(['success' => true, 'data' => $config]);
    }

    public function destroyAdicional(int $id): JsonResponse
    {
        PropinaAdicionalConfig::findOrFail($id)->delete();
        return response()->json(['success' => true]);
    }

    // ─── Flujos entre sucursales ──────────────────────────────────────────────

    public function getFlujos(): JsonResponse
    {
        $flujos = DB::connection('rrhh')->table('propina_flujos_sucursal')->get();

        $sucIds = $flujos->flatMap(fn($f) => [$f->sucursal_origen_id, $f->sucursal_destino_id])->unique();
        $sucs   = DB::connection('pgsql')->table('sucursales')->whereIn('id', $sucIds)->pluck('nombre', 'id');

        $data = $flujos->map(fn($f) => [
            'id'                   => $f->id,
            'sucursal_origen_id'   => $f->sucursal_origen_id,
            'sucursal_origen'      => $sucs[$f->sucursal_origen_id] ?? null,
            'sucursal_destino_id'  => $f->sucursal_destino_id,
            'sucursal_destino'     => $sucs[$f->sucursal_destino_id] ?? null,
            'activo'               => $f->activo,
        ]);

        return response()->json(['success' => true, 'data' => $data]);
    }

    public function storeFlujo(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sucursal_origen_id'  => 'required|integer',
            'sucursal_destino_id' => 'required|integer|different:sucursal_origen_id',
            'activo'              => 'boolean',
        ]);

        $id = DB::connection('rrhh')->table('propina_flujos_sucursal')->insertGetId(
            array_merge($validated, ['created_at' => now(), 'updated_at' => now()])
        );

        return response()->json(['success' => true, 'data' => ['id' => $id] + $validated], 201);
    }

    public function destroyFlujo(int $id): JsonResponse
    {
        DB::connection('rrhh')->table('propina_flujos_sucursal')->where('id', $id)->delete();
        return response()->json(['success' => true]);
    }

    // ─── Propinas fijas por plaza o persona ──────────────────────────────────
    // Monto mensual (la mitad por quincena, proporcional a días). Se paga primero de la bolsa
    // de la sucursal y la persona no lleva puntos. La de persona tiene prioridad sobre la de plaza.

    public function getFijas(): JsonResponse
    {
        $regs = PropinaFija::orderByDesc('activo')->orderByDesc('fecha_desde')->get();
        $emps = DB::connection('pgsql')->table('empleados as e')
            ->leftJoin('cargos as c', 'c.id', '=', 'e.cargo_id')
            ->leftJoin('sucursales as s', 's.id', '=', 'e.sucursal_id')
            ->whereIn('e.id', $regs->pluck('empleado_id')->filter()->unique())
            ->get(['e.id', 'e.codigo', 'e.nombres', 'e.apellidos', 'c.nombre as cargo', 's.nombre as sucursal'])->keyBy('id');
        $plazas = DB::connection('pgsql')->table('plazas as p')
            ->leftJoin('cargos as c', 'c.id', '=', 'p.cargo_id')
            ->whereIn('p.id', $regs->pluck('plaza_id')->filter()->unique())
            ->get(['p.id', 'p.codigo', 'c.nombre as cargo'])->keyBy('id');
        $ocupantes = DB::connection('pgsql')->table('empleados')->where('activo', true)
            ->whereIn('plaza_id', $regs->pluck('plaza_id')->filter()->unique())
            ->get(['plaza_id', 'codigo', 'nombres', 'apellidos'])->keyBy('plaza_id');

        $data = $regs->map(function ($r) use ($emps, $plazas, $ocupantes) {
            $e = $r->empleado_id ? ($emps[$r->empleado_id] ?? null) : null;
            $p = $r->plaza_id ? ($plazas[$r->plaza_id] ?? null) : null;
            $o = $r->plaza_id ? ($ocupantes[$r->plaza_id] ?? null) : null;
            return array_merge($r->toArray(), [
                'tipo'            => $r->empleado_id ? 'persona' : 'plaza',
                'empleado_codigo' => $e?->codigo,
                'empleado_nombre' => $e ? trim($e->nombres . ' ' . $e->apellidos) : null,
                'plaza_codigo'    => $p?->codigo,
                'cargo'           => $e?->cargo ?? $p?->cargo,
                'sucursal'        => $e?->sucursal,
                'ocupante'        => $o ? trim($o->codigo . ' — ' . $o->nombres . ' ' . $o->apellidos) : null,
            ]);
        });
        return response()->json(['success' => true, 'data' => $data]);
    }

    /** Valida y resuelve código de empleado o de plaza → ids. */
    private function datosFija(Request $request): array
    {
        $v = $request->validate([
            'empleado_codigo' => 'nullable|string|max:20',
            'plaza_codigo'    => 'nullable|string|max:30',
            'monto_mensual'   => 'required|numeric|min:0.01',
            'fecha_desde'     => 'required|date',
            'fecha_hasta'     => 'nullable|date|after_or_equal:fecha_desde',
            'activo'          => 'boolean',
            'motivo'          => 'nullable|string|max:300',
        ]);
        $emp = trim((string) ($v['empleado_codigo'] ?? ''));
        $pla = trim((string) ($v['plaza_codigo'] ?? ''));
        if (($emp === '') === ($pla === '')) {
            abort(response()->json(['success' => false, 'message' => 'Indica el código de la persona o el de la plaza (solo uno).'], 422));
        }
        $empleadoId = null; $plazaId = null;
        if ($emp !== '') {
            $empleadoId = DB::connection('pgsql')->table('empleados')->where('codigo', $emp)->orderByDesc('activo')->value('id');
            if (!$empleadoId) abort(response()->json(['success' => false, 'message' => "No existe la persona con código {$emp}."], 422));
        } else {
            $plazaId = DB::connection('pgsql')->table('plazas')->whereRaw('UPPER(codigo) = ?', [strtoupper($pla)])->value('id');
            if (!$plazaId) abort(response()->json(['success' => false, 'message' => "No existe la plaza {$pla}."], 422));
        }
        return [
            'empleado_id'   => $empleadoId,
            'plaza_id'      => $plazaId,
            'monto_mensual' => $v['monto_mensual'],
            'fecha_desde'   => $v['fecha_desde'],
            'fecha_hasta'   => $v['fecha_hasta'] ?? null,
            'activo'        => $v['activo'] ?? true,
            'motivo'        => $v['motivo'] ?? null,
        ];
    }

    public function storeFija(Request $request): JsonResponse
    {
        $reg = PropinaFija::create($this->datosFija($request) + ['registrado_por' => auth()->id()]);
        return response()->json(['success' => true, 'data' => $reg], 201);
    }

    public function updateFija(Request $request, int $id): JsonResponse
    {
        $reg = PropinaFija::findOrFail($id);
        $reg->update($this->datosFija($request));
        return response()->json(['success' => true, 'data' => $reg->fresh()]);
    }

    public function destroyFija(int $id): JsonResponse
    {
        PropinaFija::findOrFail($id)->delete();
        return response()->json(['success' => true]);
    }
}
