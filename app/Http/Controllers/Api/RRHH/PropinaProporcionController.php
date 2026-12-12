<?php

namespace App\Http\Controllers\Api\RRHH;

use App\Http\Controllers\Controller;
use App\Models\RRHH\PropinaConfigSucursal;
use App\Services\RRHH\PropinaCalculatorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Proporción de propina por sucursal (para revisión de Gerencia):
 * personal activo por puesto con sus puntos, total de puntos y, con la venta del último
 * período registrado, cuánto se recolecta, cuánto se reparte, cuánto queda a la empresa
 * y cuánto vale el punto.
 */
class PropinaProporcionController extends Controller
{
    public function __construct(private PropinaCalculatorService $calc) {}

    /** GET /rrhh/propinas-proporcion */
    public function index(): JsonResponse
    {
        $configs = PropinaConfigSucursal::where('activa', true)->get();
        $sucIds  = $configs->pluck('sucursal_id')->all();

        $nombres = DB::connection('pgsql')->table('sucursales')->whereIn('id', $sucIds)->pluck('nombre', 'id');
        $emps = DB::connection('pgsql')->table('empleados as e')
            ->leftJoin('cargos as c', 'c.id', '=', 'e.cargo_id')
            ->where('e.activo', true)->whereIn('e.sucursal_id', $sucIds)
            ->get(['e.id', 'e.sucursal_id', 'e.cargo_id', 'c.nombre as cargo']);

        // Último período con venta por sucursal
        $periodos = DB::connection('rrhh')->table('propina_periodos')
            ->whereIn('sucursal_id', $sucIds)->whereNotNull('venta_quincena')->where('venta_quincena', '>', 0)
            ->orderByDesc('anio')->orderByDesc('mes')->orderByDesc('quincena')
            ->get(['sucursal_id', 'anio', 'mes', 'quincena', 'venta_quincena', 'propina_total_recolectada',
                   'propina_repartida', 'estado'])
            ->unique('sucursal_id')->keyBy('sucursal_id');

        $hoy = now();
        $data = $configs->map(function ($cfg) use ($emps, $nombres, $periodos, $hoy) {
            $puestos = [];
            $sinPropina = 0;
            foreach ($emps->where('sucursal_id', $cfg->sucursal_id) as $e) {
                $p = $e->cargo_id ? $this->calc->resolverPuntos((int) $e->id, (int) $e->cargo_id, $hoy) : null;
                $pts = $p ? (float) $p['puntos'] : 0.0;
                $k = ($e->cargo ?: 'Sin cargo') . '|' . $pts;
                $puestos[$k] ??= ['puesto' => $e->cargo ?: 'Sin cargo', 'puntos' => $pts, 'personas' => 0, 'participa' => (bool) $p];
                $puestos[$k]['personas']++;
                if (!$p) $sinPropina++;
            }
            $puestos = collect($puestos)->values()
                ->map(fn($x) => $x + ['puntos_total' => round($x['puntos'] * $x['personas'], 2)])
                ->sortBy([['puntos', 'desc'], ['puesto', 'asc']])->values();
            $totalPuntos = round($puestos->sum('puntos_total'), 2);

            $pct  = (float) $cfg->pct_propina_sobre_venta;
            $dist = (float) $cfg->pct_distribucion_empleados;
            $per  = $periodos[$cfg->sucursal_id] ?? null;
            $venta = $per ? (float) $per->venta_quincena : null;
            $recolectada = $venta !== null ? round($venta * $pct, 2) : null;
            $repartir    = $venta !== null ? round($venta * $pct * $dist, 2) : null;

            return [
                'sucursal_id' => $cfg->sucursal_id,
                'sucursal'    => $cfg->nombre_grupo ?: ($nombres[$cfg->sucursal_id] ?? "Sucursal {$cfg->sucursal_id}"),
                'pct_propina' => $pct,
                'pct_reparto' => $dist,
                'personas'    => $puestos->sum('personas'),
                'personas_sin_propina' => $sinPropina,
                'total_puntos'=> $totalPuntos,
                'puestos'     => $puestos,
                'periodo'     => $per ? ['anio' => $per->anio, 'mes' => $per->mes, 'quincena' => $per->quincena, 'estado' => $per->estado] : null,
                'venta'       => $venta,
                'recolectada' => $recolectada,
                'a_repartir'  => $repartir,
                'empresa'     => $recolectada !== null ? round($recolectada - $repartir, 2) : null,
                'valor_punto' => ($repartir !== null && $totalPuntos > 0) ? round($repartir / $totalPuntos, 2) : null,
                'repartida_real' => $per && $per->propina_repartida !== null ? (float) $per->propina_repartida : null,
            ];
        })->sortBy('sucursal')->values();

        return response()->json(['success' => true, 'data' => $data]);
    }
}
