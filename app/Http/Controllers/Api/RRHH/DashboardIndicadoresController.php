<?php

namespace App\Http\Controllers\Api\RRHH;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Indicadores para el panel de inicio (Gerencia / RRHH):
 *  - gerencial: grandes números del mes y tendencia de 12 meses.
 *  - ausentismo y rotación por mes y por sucursal.
 *  - planilla de salarios por mes y por sucursal (solo rrhh_admin, tecnico_planillas, portal_admin).
 */
class DashboardIndicadoresController extends Controller
{
    private const BAJAS_EXCLUIDAS = ['rechazada', 'rechazado', 'cancelada', 'retractada', 'retractado'];

    /** GET /rrhh/dashboard/indicadores */
    public function index(Request $request): JsonResponse
    {
        $u = $request->user();
        $verDinero = $u->hasRole('rrhh_admin') || $u->hasRole('tecnico_planillas') || $u->hasRole('portal_admin') || $u->hasRole('direccion');

        $hoy   = now();
        $meses = [];
        for ($i = 11; $i >= 0; $i--) {
            $m = $hoy->copy()->startOfMonth()->subMonths($i);
            $meses[] = ['anio' => $m->year, 'mes' => $m->month, 'ini' => $m->copy(), 'fin' => $m->copy()->endOfMonth()];
        }
        $desde = $meses[0]['ini']->toDateString();
        $hasta = $hoy->copy()->endOfMonth()->toDateString();

        $pg = DB::connection('pgsql');
        $rr = DB::connection('rrhh');

        // ── Personal: ingresos y bajas ─────────────────────────────────────────
        $emps = $pg->table('empleados as e')->leftJoin('sucursales as s', 's.id', '=', 'e.sucursal_id')
            ->get(['e.id', 'e.activo', 'e.fecha_ingreso', 'e.salario_base', 'e.sucursal_id', 's.nombre as sucursal']);
        $bajas = $rr->table('desvinculaciones')
            ->where(fn($q) => $q->whereNull('estado')->orWhereNotIn('estado', self::BAJAS_EXCLUIDAS))
            ->whereNotNull('fecha_efectiva')
            ->get(['empleado_id', 'fecha_efectiva', 'tipo'])->keyBy('empleado_id');

        $activos = $emps->where('activo', true);
        $headAt = function (Carbon $f) use ($emps, $bajas) {
            $d = $f->toDateString();
            return $emps->filter(function ($e) use ($d, $bajas) {
                if (!$e->fecha_ingreso || $e->fecha_ingreso > $d) return false;
                $b = $bajas[$e->id] ?? null;
                if ($e->activo) return !$b || $b->fecha_efectiva > $d;
                return $b && $b->fecha_efectiva > $d;
            })->count();
        };

        // ── Ausentismo: días perdidos por mes ──────────────────────────────────
        $aus = $rr->table('ausencias_injustificadas')->whereBetween('fecha', [$desde, $hasta])->whereNull('cubierta_por_incapacidad_id')
            ->get(['empleado_id', 'fecha']);
        $inc = $rr->table('incapacidades')->where('fecha_fin', '>=', $desde)->where('fecha_inicio', '<=', $hasta)
            ->get(['empleado_id', 'fecha_inicio', 'fecha_fin']);
        $per = $rr->table('permisos as p')->join('tipos_permiso as t', 't.id', '=', 'p.tipo_permiso_id')
            ->where('t.categoria', 'sin_goce')->whereIn('p.estado', ['aprobado', 'aprobada'])
            ->whereBetween('p.fecha', [$desde, $hasta])->get(['p.empleado_id', 'p.fecha', 'p.dias', 'p.horas_solicitadas']);
        $sucEmp = $emps->pluck('sucursal', 'id');

        $solape = function ($ini, $fin, Carbon $a, Carbon $b) {
            $i = max(Carbon::parse($ini)->startOfDay()->timestamp, $a->timestamp);
            $f = min(Carbon::parse($fin)->startOfDay()->timestamp, $b->copy()->startOfDay()->timestamp);
            return $f >= $i ? (int) round(($f - $i) / 86400) + 1 : 0;
        };

        $serie = [];
        foreach ($meses as $m) {
            $ini = $m['ini']; $fin = $m['fin']->copy()->min($hoy);
            $hIni = $headAt($ini->copy()->subDay());
            $hFin = $headAt($fin);
            $prom = max(1, ($hIni + $hFin) / 2);
            $bajasMes = $bajas->filter(fn($b) => $b->fecha_efectiva >= $ini->toDateString() && $b->fecha_efectiva <= $m['fin']->toDateString());
            $altas = $emps->filter(fn($e) => $e->fecha_ingreso >= $ini->toDateString() && $e->fecha_ingreso <= $m['fin']->toDateString())->count();

            $dAus = $aus->filter(fn($a) => $a->fecha >= $ini->toDateString() && $a->fecha <= $fin->toDateString())->count();
            $dInc = $inc->sum(fn($x) => $solape($x->fecha_inicio, $x->fecha_fin, $ini, $fin));
            $dPer = $per->filter(fn($p) => $p->fecha >= $ini->toDateString() && $p->fecha <= $fin->toDateString())
                ->sum(fn($p) => (float) ($p->dias ?: ((float) $p->horas_solicitadas / 8)));
            $diasLab = max(1, $ini->diffInDays($fin) + 1);
            $perdidos = $dAus + $dInc + $dPer;

            $serie[] = [
                'anio' => $m['anio'], 'mes' => $m['mes'],
                'personal' => $hFin, 'altas' => $altas, 'bajas' => $bajasMes->count(),
                'renuncias' => $bajasMes->where('tipo', 'renuncia')->count(),
                'despidos'  => $bajasMes->where('tipo', 'despido')->count(),
                'abandonos' => $bajasMes->where('tipo', 'abandono')->count(),
                'rotacion'  => round($bajasMes->count() / $prom * 100, 1),
                'dias_ausencia' => $dAus, 'dias_incapacidad' => $dInc, 'dias_permiso_sg' => round($dPer, 1),
                'ausentismo' => round($perdidos / ($prom * $diasLab) * 100, 2),
            ];
        }

        // Ausentismo y rotación por sucursal (últimos 3 meses)
        $d3 = $meses[9]['ini']->toDateString();
        $porSuc = [];
        foreach ($activos->groupBy('sucursal') as $suc => $g) {
            $porSuc[$suc ?: 'Sin sucursal'] = ['sucursal' => $suc ?: 'Sin sucursal', 'personal' => $g->count(), 'bajas' => 0, 'ausencias' => 0, 'incapacidad' => 0];
        }
        foreach ($bajas as $b) {
            if ($b->fecha_efectiva < $d3) continue;
            $s = $sucEmp[$b->empleado_id] ?? 'Sin sucursal'; $s = $s ?: 'Sin sucursal';
            $porSuc[$s] ??= ['sucursal' => $s, 'personal' => 0, 'bajas' => 0, 'ausencias' => 0, 'incapacidad' => 0];
            $porSuc[$s]['bajas']++;
        }
        foreach ($aus as $a) {
            if ($a->fecha < $d3) continue;
            $s = ($sucEmp[$a->empleado_id] ?? null) ?: 'Sin sucursal';
            if (isset($porSuc[$s])) $porSuc[$s]['ausencias']++;
        }
        foreach ($inc as $x) {
            $s = ($sucEmp[$x->empleado_id] ?? null) ?: 'Sin sucursal';
            if (isset($porSuc[$s])) $porSuc[$s]['incapacidad'] += $solape($x->fecha_inicio, $x->fecha_fin, Carbon::parse($d3), $hoy);
        }
        $porSuc = collect($porSuc)->map(fn($r) => $r + ['rotacion' => $r['personal'] ? round($r['bajas'] / $r['personal'] * 100, 1) : 0])
            ->sortByDesc('rotacion')->values();

        // ── Por restaurante: personal, plazas y rotación (mes y 12 meses) ─────
        $plz = collect();
        try {
            $plz = collect($pg->select("SELECT s.nombre AS sucursal, COUNT(*)::int AS plazas,
                    COUNT(*) FILTER (WHERE e.id IS NOT NULL)::int AS ocupadas,
                    COUNT(*) FILTER (WHERE e.id IS NULL)::int AS vacantes,
                    COUNT(*) FILTER (WHERE p.fecha_fin IS NOT NULL OR p.codigo ~* 'T[0-9]{3}-[0-9]{2}$')::int AS temporales
                FROM plazas p
                JOIN departamentos d ON d.id = p.departamento_id
                LEFT JOIN sucursales s ON s.id = d.sucursal_id
                LEFT JOIN empleados e ON e.plaza_id = p.id AND e.activo = true
                WHERE p.activo = true GROUP BY s.nombre"))->keyBy(fn($r) => $r->sucursal ?: 'Sin sucursal');
        } catch (\Throwable) {}
        $iniMes = $meses[11]['ini']->toDateString();
        $porRest = [];
        foreach ($activos->groupBy(fn($e) => $e->sucursal ?: 'Sin sucursal') as $suc => $g) {
            $porRest[$suc] = ['sucursal' => $suc, 'personal' => $g->count(), 'bajas_mes' => 0, 'bajas_12m' => 0];
        }
        foreach ($bajas as $b) {
            if ($b->fecha_efectiva < $desde) continue;
            $s = ($sucEmp[$b->empleado_id] ?? null) ?: 'Sin sucursal';
            $porRest[$s] ??= ['sucursal' => $s, 'personal' => 0, 'bajas_mes' => 0, 'bajas_12m' => 0];
            $porRest[$s]['bajas_12m']++;
            if ($b->fecha_efectiva >= $iniMes) $porRest[$s]['bajas_mes']++;
        }
        $porRest = collect($porRest)->map(function ($r) use ($plz) {
            $p = $plz[$r['sucursal']] ?? null;
            $base = max(1, $r['personal']);
            return $r + [
                'plazas' => $p->plazas ?? 0, 'ocupadas' => $p->ocupadas ?? 0, 'vacantes' => $p->vacantes ?? 0, 'temporales' => $p->temporales ?? 0,
                'rotacion_mes' => $r['personal'] ? round($r['bajas_mes'] / $base * 100, 1) : 0,
                'rotacion_12m' => $r['personal'] ? round($r['bajas_12m'] / $base * 100, 1) : 0,
            ];
        })->filter(fn($r) => $r['personal'] > 0 || $r['plazas'] > 0)->sortByDesc('personal')->values();

        $motivos = $rr->table('desvinculaciones as d')->leftJoin('motivos_desvinculacion as m', 'm.id', '=', 'd.motivo_id')
            ->where('d.fecha_efectiva', '>=', $meses[0]['ini']->toDateString())
            ->where(fn($q) => $q->whereNull('d.estado')->orWhereNotIn('d.estado', self::BAJAS_EXCLUIDAS))
            ->groupBy('m.nombre')->selectRaw("COALESCE(m.nombre, 'Sin motivo') AS motivo, COUNT(*) AS n")
            ->orderByDesc('n')->limit(8)->get();

        // ── Plazas ─────────────────────────────────────────────────────────────
        $plazas = null;
        try {
            $plazas = $pg->table('plazas')->selectRaw('COUNT(*) AS total')->first();
        } catch (\Throwable) {}

        // ── Planilla de salarios (dinero) ──────────────────────────────────────
        $planilla = null;
        if ($verDinero) {
            $porMes = $rr->table('planilla_lineas as l')->join('planillas as p', 'p.id', '=', 'l.planilla_id')
                ->where('l.estado', 'activo')
                ->where(fn($q) => $q->where('p.tipo_planilla', 'salarios')->orWhereNull('p.tipo_planilla'))
                ->whereRaw('make_date(p.anio, p.mes, 1) >= ?', [$desde])
                ->groupBy('p.anio', 'p.mes')->orderBy('p.anio')->orderBy('p.mes')
                ->selectRaw("p.anio, p.mes, COUNT(DISTINCT l.empleado_id) AS empleados,
                    SUM(COALESCE(l.salario_proporcional,0) + COALESCE(l.salario_asueto,0)) AS sueldos,
                    SUM(COALESCE(l.monto_horas_extras,0) + COALESCE(l.monto_nocturnidades,0)) AS extras,
                    SUM(COALESCE(l.vacaciones,0)) AS vacaciones,
                    SUM(COALESCE(l.bonificaciones,0) + COALESCE(l.comisiones,0)) AS bonif_comis,
                    SUM(COALESCE(l.otros_ingresos,0)) AS otros_ingresos,
                    SUM(COALESCE(l.total_descuentos_empleado,0)) AS descuentos,
                    SUM(COALESCE(l.salario_neto,0)) AS neto,
                    SUM(COALESCE(l.total_patronal,0)) AS patronal,
                    SUM(COALESCE(l.costo_total,0)) AS costo")
                ->get()->map(function ($r) {
                    foreach (['sueldos', 'extras', 'vacaciones', 'bonif_comis', 'otros_ingresos', 'descuentos', 'neto', 'patronal', 'costo'] as $k) $r->$k = round((float) $r->$k, 2);
                    return $r;
                });

            // Honorarios (servicios profesionales) por mes
            $hon = collect();
            try {
                $hon = $rr->table('planillas_sp')->whereRaw('make_date(anio, mes, 1) >= ?', [$desde])
                    ->groupBy('anio', 'mes')->selectRaw('anio, mes, SUM(total_honorarios) AS honorarios')->get()
                    ->keyBy(fn($r) => $r->anio . '-' . $r->mes);
            } catch (\Throwable) {}
            $keys = $porMes->keyBy(fn($r) => $r->anio . '-' . $r->mes);
            foreach ($hon as $k => $h) {
                if (!isset($keys[$k])) $keys[$k] = (object) ['anio' => $h->anio, 'mes' => $h->mes, 'empleados' => 0, 'sueldos' => 0, 'extras' => 0, 'vacaciones' => 0, 'bonif_comis' => 0, 'otros_ingresos' => 0, 'descuentos' => 0, 'neto' => 0, 'patronal' => 0, 'costo' => 0];
            }
            $porMes = $keys->map(function ($r) use ($hon) {
                $r->honorarios = round((float) ($hon[$r->anio . '-' . $r->mes]->honorarios ?? 0), 2);
                $r->salarios = round($r->sueldos + $r->extras + $r->vacaciones + $r->bonif_comis + $r->otros_ingresos, 2);
                $r->costo_total = round($r->costo + $r->honorarios, 2);
                return $r;
            })->sortBy(fn($r) => $r->anio * 100 + $r->mes)->values();

            $ult = $porMes->last();
            $porSucPl = collect();
            if ($ult) {
                $porSucPl = $rr->table('planilla_lineas as l')->join('planillas as p', 'p.id', '=', 'l.planilla_id')
                    ->where('l.estado', 'activo')->where('p.anio', $ult->anio)->where('p.mes', $ult->mes)
                    ->where(fn($q) => $q->where('p.tipo_planilla', 'salarios')->orWhereNull('p.tipo_planilla'))
                    ->get(['l.empleado_id', 'l.costo_total', 'l.monto_horas_extras', 'l.monto_nocturnidades'])
                    ->groupBy(fn($l) => ($sucEmp[$l->empleado_id] ?? null) ?: 'Sin sucursal')
                    ->map(fn($g, $s) => [
                        'sucursal' => $s, 'empleados' => $g->pluck('empleado_id')->unique()->count(),
                        'costo' => round($g->sum('costo_total'), 2),
                        'extras' => round($g->sum(fn($l) => (float) $l->monto_horas_extras + (float) $l->monto_nocturnidades), 2),
                    ])->sortByDesc('costo')->values();
            }
            $planilla = ['por_mes' => $porMes->values(), 'por_sucursal' => $porSucPl,
                'salario_promedio' => round((float) $activos->avg('salario_base'), 2),
                'masa_salarial' => round((float) $activos->sum('salario_base'), 2)];
        }

        $actual = end($serie);
        $anterior = $serie[count($serie) - 2];
        $antig = $activos->filter(fn($e) => $e->fecha_ingreso)->avg(fn($e) => Carbon::parse($e->fecha_ingreso)->diffInDays($hoy) / 365.25);
        $bajas12 = array_sum(array_column($serie, 'bajas'));
        $prom12  = max(1, array_sum(array_column($serie, 'personal')) / 12);

        return response()->json(['success' => true, 'data' => [
            'kpis' => [
                'personal' => $activos->count(), 'personal_anterior' => $anterior['personal'],
                'altas_mes' => $actual['altas'], 'bajas_mes' => $actual['bajas'],
                'rotacion_mes' => $actual['rotacion'], 'rotacion_12m' => round($bajas12 / $prom12 * 100, 1),
                'ausentismo_mes' => $actual['ausentismo'], 'ausentismo_anterior' => $anterior['ausentismo'],
                'antiguedad_promedio' => round((float) $antig, 1),
                'plazas_total' => $plazas->total ?? null,
            ],
            'serie' => $serie,
            'por_sucursal' => $porSuc,
            'por_restaurante' => $porRest,
            'motivos_baja' => $motivos,
            'planilla' => $planilla,
            'ver_dinero' => $verDinero,
        ]]);
    }
}
