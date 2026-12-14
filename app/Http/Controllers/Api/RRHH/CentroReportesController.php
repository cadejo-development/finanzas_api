<?php

namespace App\Http\Controllers\Api\RRHH;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Centro de Reportes de Nómina y RRHH.
 *
 * Cubre las tres planillas de Cadejo:
 *   - salarios   → rrhh.planillas / planilla_lineas (tipo_planilla = 'salarios')
 *   - honorarios → rrhh.planillas_sp / planilla_sp_lineas
 *   - propinas   → rrhh.propina_periodos / propina_detalles
 *
 * Solo lectura. Los montos se devuelven tal como están guardados en cada planilla.
 */
class CentroReportesController extends Controller
{
    private const TIPOS = ['salarios', 'honorarios', 'propinas'];

    // ─── Resumen (encabezado + tarjetas de bancos) ───────────────────────────

    /** GET /rrhh/reportes/centro/resumen */
    public function resumen(): JsonResponse
    {
        $ultima = DB::connection('rrhh')->table('planillas')
            ->where('tipo_planilla', 'salarios')
            ->orderByDesc('anio')->orderByDesc('mes')->orderByDesc('quincena')
            ->first(['id', 'anio', 'mes', 'quincena', 'estado']);

        // Órdenes activas a bancos, agrupadas por acreedor
        $hoy = Carbon::today()->toDateString();
        $ordenes = DB::connection('pgsql')
            ->table('ordenes_descuento as od')
            ->join('estados_orden_descuento as e', 'e.id', '=', 'od.estado_id')
            ->join('acreedores as a', 'a.id', '=', 'od.acreedor_id')
            ->join('tipos_acreedor as t', 't.id', '=', 'a.tipo_acreedor_id')
            ->where('e.nombre', 'Activa')
            ->where('t.nombre', 'Banco')
            ->where(fn($q) => $q->whereNull('od.fecha_fin')->orWhere('od.fecha_fin', '>=', $hoy))
            ->select('a.id as acreedor_id', 'a.nombre', 'od.empleado_id', 'od.monto_q1', 'od.monto_q2')
            ->get();

        // Empleados con ese acreedor en la última planilla de salarios
        $enPlanilla = [];
        if ($ultima) {
            $enPlanilla = DB::connection('rrhh')->table('planilla_movimientos')
                ->where('planilla_id', $ultima->id)
                ->where('tipo', 'orden_descuento')->where('estado', 'activo')
                ->whereNotNull('referencia_id')
                ->selectRaw('referencia_id, COUNT(DISTINCT empleado_id) AS n')
                ->groupBy('referencia_id')
                ->pluck('n', 'referencia_id')->all();
        }

        $bancos = $ordenes->groupBy('acreedor_id')->map(fn($g, $id) => [
            'acreedor_id'   => (int) $id,
            'nombre'        => $g->first()->nombre,
            'empleados'     => $g->pluck('empleado_id')->unique()->count(),
            'prestamos'     => $g->count(),
            'en_planilla'   => (int) ($enPlanilla[$id] ?? 0),
            'cuota_mensual' => round($g->sum(fn($o) => (float) $o->monto_q1 + (float) $o->monto_q2), 2),
        ])->sortByDesc('empleados')->values();

        return response()->json(['success' => true, 'data' => [
            'ultimo_periodo' => $ultima,
            'bancos'         => $bancos,
        ]]);
    }

    // ─── Planilla consolidada mensual ────────────────────────────────────────

    /** GET /rrhh/reportes/consolidada?anio&mes&tipo=salarios|honorarios|propinas */
    public function consolidada(Request $request): JsonResponse
    {
        $v    = $this->validarPeriodo($request, true);
        $tipo = $v['tipo'];

        $filas = match ($tipo) {
            'salarios'   => $this->consolidadaSalarios($v['anio'], $v['mes']),
            'honorarios' => $this->consolidadaHonorarios($v['anio'], $v['mes']),
            'propinas'   => $this->consolidadaPropinas($v['anio'], $v['mes']),
        };

        $filas = $this->conEmpleado($filas)->sortBy('apellidos')->values();

        return response()->json(['success' => true, 'data' => [
            'tipo'    => $tipo,
            'anio'    => $v['anio'],
            'mes'     => $v['mes'],
            'filas'   => $filas,
            'totales' => $this->sumar($filas),
        ]]);
    }

    private function consolidadaSalarios(int $anio, int $mes)
    {
        return DB::connection('rrhh')->table('planilla_lineas as pl')
            ->join('planillas as p', 'p.id', '=', 'pl.planilla_id')
            ->where('p.anio', $anio)->where('p.mes', $mes)
            ->where('p.tipo_planilla', 'salarios')->where('pl.estado', 'activo')
            ->groupBy('pl.empleado_id')
            ->selectRaw("pl.empleado_id,
                COUNT(DISTINCT p.quincena)                   AS quincenas,
                SUM(pl.dias_laborados)                       AS dias_laborados,
                SUM(pl.salario_proporcional)                 AS salario,
                SUM(COALESCE(pl.salario_asueto,0))           AS asueto,
                SUM(COALESCE(pl.monto_horas_extras,0))       AS horas_extras,
                SUM(COALESCE(pl.monto_nocturnidades,0))      AS nocturnidad,
                SUM(COALESCE(pl.vacaciones,0))               AS vacaciones,
                SUM(COALESCE(pl.comisiones,0))               AS comisiones,
                SUM(COALESCE(pl.bonificaciones,0))           AS bonificaciones,
                SUM(pl.salario_proporcional + COALESCE(pl.salario_asueto,0) + COALESCE(pl.monto_horas_extras,0)
                    + COALESCE(pl.monto_nocturnidades,0) + COALESCE(pl.vacaciones,0) + COALESCE(pl.comisiones,0)
                    + COALESCE(pl.bonificaciones,0))         AS total_ingresos,
                SUM(pl.afp_empleado)                         AS afp,
                SUM(pl.isss_empleado)                        AS isss,
                SUM(pl.renta)                                AS renta,
                SUM(COALESCE(pl.otros_descuentos,0))         AS otros_descuentos,
                SUM(pl.total_descuentos_empleado)            AS total_descuentos,
                SUM(pl.salario_neto)                         AS liquido,
                SUM(pl.afp_patronal)                         AS afp_patronal,
                SUM(pl.isss_patronal)                        AS isss_patronal,
                SUM(pl.insaforp_patronal)                    AS incaf,
                SUM(pl.total_patronal)                       AS total_patronal")
            ->get();
    }

    private function consolidadaHonorarios(int $anio, int $mes)
    {
        return DB::connection('rrhh')->table('planilla_sp_lineas as l')
            ->join('planillas_sp as p', 'p.id', '=', 'l.planilla_sp_id')
            ->where('p.anio', $anio)->where('p.mes', $mes)
            ->groupBy('l.empleado_id')
            ->selectRaw("l.empleado_id,
                COUNT(DISTINCT p.quincena)               AS quincenas,
                SUM(l.dias_trabajados)                   AS dias_laborados,
                SUM(l.monto_honorario)                   AS honorarios,
                SUM(COALESCE(l.monto_hrs_ext,0))         AS horas_extras,
                SUM(COALESCE(l.monto_hrs_noc,0))         AS nocturnidad,
                SUM(COALESCE(l.monto_hrs_fer,0))         AS asueto,
                SUM(l.total_ingresos)                    AS total_ingresos,
                SUM(l.retencion_isr)                     AS renta,
                SUM(l.retencion_isr)                     AS total_descuentos,
                SUM(l.liquido)                           AS liquido")
            ->get();
    }

    private function consolidadaPropinas(int $anio, int $mes)
    {
        return DB::connection('rrhh')->table('propina_detalles as d')
            ->join('propina_periodos as p', 'p.id', '=', 'd.periodo_id')
            ->where('p.anio', $anio)->where('p.mes', $mes)
            ->where('d.incluido', true)
            ->groupBy('d.empleado_id')
            ->selectRaw("d.empleado_id,
                COUNT(DISTINCT p.quincena)               AS quincenas,
                SUM(d.dias_laborados)                    AS dias_laborados,
                SUM(COALESCE(d.puntos_propina,0))        AS puntos,
                SUM(COALESCE(d.propina_quincena,0))      AS propina,
                SUM(COALESCE(d.sobrante_aplicado,0))     AS sobrante,
                SUM(COALESCE(d.propina_adicional,0))     AS adicional,
                SUM(COALESCE(d.total_propina,0))         AS total_ingresos,
                SUM(COALESCE(d.total_propina,0))         AS liquido")
            ->get();
    }

    // ─── Conciliación con el archivo del banco (.PRN del BAC) ────────────────

    /**
     * POST /rrhh/reportes/conciliacion-banco  (archivo, tipo, anio, mes, quincena)
     * Compara el líquido de la planilla del portal contra el archivo de transferencias del BAC.
     * Identifica a cada persona del archivo por DUI y, si no, por número de cuenta.
     * Quien está marcado con pago con cheque no debe venir en el archivo.
     */
    public function conciliacionBanco(Request $request): JsonResponse
    {
        $v = $request->validate([
            'archivo'  => 'required|file|max:4096',
            'tipo'     => 'required|in:' . implode(',', self::TIPOS),
            'anio'     => 'required|integer|min:2020|max:2099',
            'mes'      => 'required|integer|min:1|max:12',
            'quincena' => 'required|integer|in:1,2',
        ]);
        [$anio, $mes, $q, $tipo] = [(int) $v['anio'], (int) $v['mes'], (int) $v['quincena'], $v['tipo']];

        // 1. Archivo del banco
        $txt = file_get_contents($request->file('archivo')->getRealPath());
        if (!mb_check_encoding($txt, 'UTF-8')) $txt = mb_convert_encoding($txt, 'UTF-8', 'ISO-8859-1');
        $enc = null; $lineas = [];
        foreach (preg_split('/\r\n|\n|\r/', $txt) as $ln) {
            if (preg_match('/^B\d{9}\s+(\d{8})\s+(\d+)\s+(\d+)/', $ln, $m)) {
                $enc = ['fecha' => $m[1], 'total' => round($m[2] / 100, 2), 'registros' => (int) $m[3], 'planilla_no' => (int) substr($ln, 6, 4)];
            } elseif (preg_match('/^T\d{9}(\d+)\s+\d*?(\d{8})\s+(\d+)\s+(.*)$/', $ln, $m)) {
                $resto = rtrim($m[4]);
                $dui = preg_match('/(\d{9})$/', $resto, $d) ? $d[1] : null;
                $concepto = trim(preg_replace('/\d{9}$/', '', $resto));
                $nombre = trim(preg_replace('/^Pago Planilla\s+.{0,16}/u', '', $concepto));
                $lineas[] = ['cuenta' => $m[1], 'monto' => round($m[3] / 100, 2), 'dui' => $dui, 'nombre' => $nombre];
            }
        }
        if (!$lineas) {
            return response()->json(['success' => false, 'message' => 'El archivo no tiene el formato de remesa del BAC (.PRN).'], 422);
        }

        // 2. Líquido de la planilla del portal
        $planilla = match ($tipo) {
            'salarios' => DB::connection('rrhh')->table('planilla_lineas as pl')
                ->join('planillas as p', 'p.id', '=', 'pl.planilla_id')
                ->where('p.anio', $anio)->where('p.mes', $mes)->where('p.quincena', $q)
                ->where('p.tipo_planilla', 'salarios')->where('pl.estado', 'activo')
                ->groupBy('pl.empleado_id')->selectRaw('pl.empleado_id, SUM(pl.salario_neto) AS liquido')->pluck('liquido', 'empleado_id'),
            'honorarios' => DB::connection('rrhh')->table('planilla_sp_lineas as l')
                ->join('planillas_sp as p', 'p.id', '=', 'l.planilla_sp_id')
                ->where('p.anio', $anio)->where('p.mes', $mes)->where('p.quincena', $q)
                ->groupBy('l.empleado_id')->selectRaw('l.empleado_id, SUM(l.liquido) AS liquido')->pluck('liquido', 'empleado_id'),
            'propinas' => DB::connection('rrhh')->table('propina_detalles as d')
                ->join('propina_periodos as p', 'p.id', '=', 'd.periodo_id')
                ->where('p.anio', $anio)->where('p.mes', $mes)->where('p.quincena', $q)->where('d.incluido', true)
                ->groupBy('d.empleado_id')->selectRaw('d.empleado_id, SUM(COALESCE(d.total_propina,0)) AS liquido')->pluck('liquido', 'empleado_id'),
        };
        if ($planilla->isEmpty()) {
            return response()->json(['success' => false, 'message' => "No hay planilla de {$tipo} en el portal para ese período."], 422);
        }

        // 3. Identificar cada transferencia: DUI y, si no, número de cuenta
        $soloDig = fn ($s) => preg_replace('/\D/', '', (string) $s);
        $porDui = DB::connection('rrhh')->table('expediente_documentos')->where('tipo', 'dui')->whereNotNull('numero')
            ->get(['empleado_id', 'numero'])->mapWithKeys(fn ($d) => [$soloDig($d->numero) => $d->empleado_id]);
        $porCuenta = DB::connection('rrhh')->table('expediente_cuentas_banco')->whereNotNull('numero_cuenta')
            ->get(['empleado_id', 'numero_cuenta'])->mapWithKeys(fn ($c) => [ltrim($soloDig($c->numero_cuenta), '0') => $c->empleado_id]);
        $cheque = DB::connection('rrhh')->table('empleado_pago_cheque')->where('activo', true)->pluck('empleado_id')->flip();

        $banco = []; $sinIdentificar = [];
        foreach ($lineas as $l) {
            $emp = ($l['dui'] ? ($porDui[$l['dui']] ?? null) : null) ?? ($porCuenta[ltrim($l['cuenta'], '0')] ?? null);
            if ($emp) $banco[$emp] = round(($banco[$emp] ?? 0) + $l['monto'], 2);
            else $sinIdentificar[] = $l;
        }

        // 4. Filas
        $filas = [];
        foreach (collect(array_keys($planilla->all()))->merge(array_keys($banco))->unique() as $empId) {
            $liq = round((float) ($planilla[$empId] ?? 0), 2);
            $bco = round((float) ($banco[$empId] ?? 0), 2);
            if ($liq == 0 && $bco == 0) continue;
            $esCheque = isset($cheque[$empId]);
            $estado = match (true) {
                $esCheque && $bco == 0        => 'Cheque (fuera del banco)',
                $esCheque                     => 'Marcado con cheque pero va en el banco',
                abs($liq - $bco) < 0.005      => 'Cuadra',
                $bco == 0                     => 'No está en el archivo del banco',
                $liq == 0                     => 'No está en la planilla del portal',
                default                       => 'Diferencia de monto',
            };
            $filas[] = ['empleado_id' => $empId, 'forma_pago' => $esCheque ? 'Cheque' : 'Transferencia',
                'liquido_planilla' => $liq, 'monto_banco' => $bco, 'diferencia' => round($liq - $bco, 2), 'estado' => $estado];
        }
        foreach ($sinIdentificar as $l) {
            $filas[] = ['empleado_id' => null, 'codigo' => '', 'nombres' => $l['nombre'], 'forma_pago' => 'Transferencia',
                'liquido_planilla' => 0, 'monto_banco' => $l['monto'], 'diferencia' => -$l['monto'],
                'estado' => 'No identificado en el portal (cuenta …' . substr($l['cuenta'], -4) . ')'];
        }
        $orden = fn ($r) => str_starts_with($r->estado, 'Cuadra') ? 2 : (str_starts_with($r->estado, 'Cheque') ? 1 : 0);
        $filas = $this->conEmpleado($filas)->sort(fn ($a, $b) => [$orden($a), (string) $a->apellidos] <=> [$orden($b), (string) $b->apellidos])->values();

        $sumaBanco = round(array_sum(array_column($lineas, 'monto')), 2);
        $liquido   = round((float) $planilla->sum(), 2);
        $cheques   = round((float) $filas->where('forma_pago', 'Cheque')->sum('liquido_planilla'), 2);

        return response()->json(['success' => true, 'data' => [
            'archivo'  => ['planilla_no' => $enc['planilla_no'] ?? null, 'fecha' => $enc['fecha'] ?? null,
                           'total_encabezado' => $enc['total'] ?? null, 'registros_encabezado' => $enc['registros'] ?? null,
                           'total_lineas' => $sumaBanco, 'registros' => count($lineas),
                           'encabezado_cuadra' => $enc ? (abs($enc['total'] - $sumaBanco) < 0.005 && $enc['registros'] === count($lineas)) : null],
            'planilla' => ['liquido' => $liquido, 'empleados' => $planilla->filter(fn ($x) => (float) $x != 0)->count()],
            'cheques'  => ['total' => $cheques, 'empleados' => $filas->where('forma_pago', 'Cheque')->where('liquido_planilla', '>', 0)->count()],
            'diferencia' => round($liquido - $sumaBanco - $cheques, 2),
            'por_estado' => $filas->groupBy('estado')->map(fn ($g, $k) => ['estado' => $k, 'empleados' => $g->count(), 'diferencia' => round($g->sum('diferencia'), 2)])->values(),
            'filas'    => $filas,
        ]]);
    }

    // ─── Costo patronal ──────────────────────────────────────────────────────

    /** GET /rrhh/reportes/costo-patronal?anio&mes[&quincena] — solo planilla de salarios */
    public function costoPatronal(Request $request): JsonResponse
    {
        $v = $this->validarPeriodo($request);
        $q = DB::connection('rrhh')->table('planilla_lineas as pl')
            ->join('planillas as p', 'p.id', '=', 'pl.planilla_id')
            ->where('p.anio', $v['anio'])->where('p.mes', $v['mes'])
            ->where('p.tipo_planilla', 'salarios')->where('pl.estado', 'activo');
        if ($v['quincena']) $q->where('p.quincena', $v['quincena']);

        $filas = $q->groupBy('pl.empleado_id')->selectRaw("pl.empleado_id,
                SUM(pl.salario_proporcional + COALESCE(pl.salario_asueto,0) + COALESCE(pl.monto_horas_extras,0)
                    + COALESCE(pl.monto_nocturnidades,0) + COALESCE(pl.vacaciones,0) + COALESCE(pl.comisiones,0)
                    + COALESCE(pl.bonificaciones,0)) AS total_ingresos,
                SUM(pl.afp_patronal)      AS afp_patronal,
                SUM(pl.isss_patronal)     AS isss_patronal,
                SUM(pl.insaforp_patronal) AS incaf,
                SUM(pl.total_patronal)    AS total_patronal")
            ->get()
            ->map(function ($r) {
                $r->costo_total = round((float) $r->total_ingresos + (float) $r->total_patronal, 2);
                return $r;
            });

        $filas = $this->conEmpleado($filas)->sortBy('apellidos')->values();

        // Agrupado por sucursal para el resumen del reporte
        $porSucursal = $filas->groupBy('sucursal')->map(fn($g, $s) => [
            'sucursal'       => $s ?: 'Sin sucursal',
            'empleados'      => $g->count(),
            'total_ingresos' => round($g->sum('total_ingresos'), 2),
            'total_patronal' => round($g->sum('total_patronal'), 2),
            'costo_total'    => round($g->sum('costo_total'), 2),
        ])->sortBy('sucursal')->values();

        return response()->json(['success' => true, 'data' => [
            'filas' => $filas, 'por_sucursal' => $porSucursal, 'totales' => $this->sumar($filas),
        ]]);
    }

    // ─── Descuentos por acreedor ─────────────────────────────────────────────

    /** GET /rrhh/reportes/descuentos-acreedor?anio&mes[&quincena][&acreedor_id] */
    public function descuentosAcreedor(Request $request): JsonResponse
    {
        $v = $this->validarPeriodo($request);
        $q = DB::connection('rrhh')->table('planilla_movimientos as m')
            ->join('planillas as p', 'p.id', '=', 'm.planilla_id')
            ->where('p.anio', $v['anio'])->where('p.mes', $v['mes'])
            ->where('p.tipo_planilla', 'salarios')
            ->where('m.tipo', 'orden_descuento')->where('m.estado', 'activo');
        if ($v['quincena']) $q->where('p.quincena', $v['quincena']);
        if ($request->filled('acreedor_id')) $q->where('m.referencia_id', (int) $request->acreedor_id);

        $movs = $q->get(['m.empleado_id', 'm.referencia_id as acreedor_id', 'm.concepto', 'm.monto', 'p.quincena']);

        $acrIds = $movs->pluck('acreedor_id')->filter()->unique()->values()->all();
        $acr = empty($acrIds) ? [] : DB::connection('pgsql')->table('acreedores as a')
            ->leftJoin('tipos_acreedor as t', 't.id', '=', 'a.tipo_acreedor_id')
            ->whereIn('a.id', $acrIds)->get(['a.id', 'a.nombre', 't.nombre as tipo'])->keyBy('id');

        $filas = $movs->map(function ($m) use ($acr) {
            $a = $m->acreedor_id ? ($acr[$m->acreedor_id] ?? null) : null;
            return (object) [
                'empleado_id' => $m->empleado_id,
                'acreedor_id' => $m->acreedor_id ? (int) $m->acreedor_id : null,
                'acreedor'    => $a->nombre ?? (str_contains($m->concepto, ' — ') ? explode(' — ', $m->concepto)[0] : $m->concepto),
                'tipo'        => $a->tipo ?? 'Otro',
                'quincena'    => (int) $m->quincena,
                'monto'       => abs((float) $m->monto),
            ];
        });
        $filas = $this->conEmpleado($filas);

        $porAcreedor = $filas->groupBy('acreedor')->map(fn($g, $n) => [
            'acreedor'  => $n,
            'tipo'      => $g->first()->tipo,
            'empleados' => $g->pluck('empleado_id')->unique()->count(),
            'total'     => round($g->sum('monto'), 2),
            'detalle'   => $g->sortBy('apellidos')->values(),
        ])->sortBy('acreedor')->values();

        return response()->json(['success' => true, 'data' => [
            'acreedores' => $porAcreedor, 'total' => round($filas->sum('monto'), 2),
        ]]);
    }

    // ─── Reportes de personal ────────────────────────────────────────────────

    /** GET /rrhh/reportes/personal?tipo=altas|bajas|activo|cumpleanos|aniversarios&anio&mes */
    public function personal(Request $request): JsonResponse
    {
        $v = $request->validate([
            'tipo' => 'required|in:altas,bajas,activo,cumpleanos,aniversarios,vacaciones',
            'anio' => 'nullable|integer|min:2020|max:2099',
            'mes'  => 'nullable|integer|min:1|max:12',
        ]);
        $anio = (int) ($v['anio'] ?? now()->year);
        $mes  = (int) ($v['mes']  ?? now()->month);
        $ini  = Carbon::create($anio, $mes, 1)->startOfDay();
        $fin  = $ini->copy()->endOfMonth();

        $base = DB::connection('pgsql')->table('empleados as e')
            ->leftJoin('cargos as c', 'c.id', '=', 'e.cargo_id')
            ->leftJoin('sucursales as s', 's.id', '=', 'e.sucursal_id')
            ->leftJoin('departamentos as d', 'd.id', '=', 'e.departamento_id')
            ->select('e.id as empleado_id', 'e.codigo', 'e.nombres', 'e.apellidos', 'e.fecha_ingreso',
                'e.salario_base', 'e.activo', 'c.nombre as cargo', 's.nombre as sucursal', 'd.nombre as departamento');

        switch ($v['tipo']) {
            case 'altas':
                $filas = $base->whereBetween('e.fecha_ingreso', [$ini->toDateString(), $fin->toDateString()])->get();
                break;

            case 'activo':
                $filas = $base->where('e.activo', true)->get();
                break;

            case 'aniversarios':
                $filas = $base->where('e.activo', true)->whereNotNull('e.fecha_ingreso')
                    ->whereRaw('EXTRACT(MONTH FROM e.fecha_ingreso) = ?', [$mes])->get()
                    ->map(function ($r) use ($anio) {
                        $r->anios = $anio - Carbon::parse($r->fecha_ingreso)->year;
                        $r->dia   = Carbon::parse($r->fecha_ingreso)->day;
                        return $r;
                    })->filter(fn($r) => $r->anios >= 1)->sortBy('dia')->values();
                break;

            case 'vacaciones':
                // Art. 177 CT: al cumplir cada año de servicio, 15 días con 30% de recargo
                $pagadas = DB::connection('rrhh')->table('planilla_lineas as pl')
                    ->join('planillas as p', 'p.id', '=', 'pl.planilla_id')
                    ->where('p.anio', $anio)->where('p.mes', $mes)->where('pl.estado', 'activo')
                    ->where(fn($q) => $q->where('p.tipo_planilla', 'salarios')->orWhereNull('p.tipo_planilla'))
                    ->groupBy('pl.empleado_id')->selectRaw('pl.empleado_id, SUM(COALESCE(pl.vacaciones,0)) AS v')
                    ->pluck('v', 'empleado_id');
                $filas = $base->where('e.activo', true)->whereNotNull('e.fecha_ingreso')
                    ->whereRaw('EXTRACT(MONTH FROM e.fecha_ingreso) = ?', [$mes])->get()
                    ->map(function ($r) use ($anio, $pagadas) {
                        $fi = Carbon::parse($r->fecha_ingreso);
                        $r->anios          = $anio - $fi->year;
                        $r->dia            = $fi->day;
                        $r->fecha_derecho  = Carbon::create($anio, $fi->month, min($fi->day, Carbon::create($anio, $fi->month, 1)->daysInMonth))->toDateString();
                        $r->dias_vacacion  = 15;
                        $r->monto_vacacion = round((float) $r->salario_base / 30 * 15 * 1.30, 2);
                        $r->pagado_mes     = round((float) ($pagadas[$r->empleado_id] ?? 0), 2);
                        $r->estado_pago    = $r->pagado_mes > 0 ? 'Pagada en planilla' : 'Pendiente';
                        return $r;
                    })->filter(fn($r) => $r->anios >= 1)->sortBy('dia')->values();
                break;

            case 'cumpleanos':
                $nac = DB::connection('rrhh')->table('expediente_datos_personales')
                    ->whereNotNull('fecha_nacimiento')
                    ->whereRaw('EXTRACT(MONTH FROM fecha_nacimiento) = ?', [$mes])
                    ->pluck('fecha_nacimiento', 'empleado_id');
                $filas = $base->where('e.activo', true)->whereIn('e.id', $nac->keys()->all())->get()
                    ->map(function ($r) use ($nac, $anio) {
                        $f = Carbon::parse($nac[$r->empleado_id]);
                        $r->dia  = $f->day;
                        $r->edad = $anio - $f->year;
                        return $r;
                    })->sortBy('dia')->values();
                break;

            case 'bajas':
                $des = DB::connection('rrhh')->table('desvinculaciones as dv')
                    ->leftJoin('motivos_desvinculacion as mo', 'mo.id', '=', 'dv.motivo_id')
                    ->whereBetween('dv.fecha_efectiva', [$ini->toDateString(), $fin->toDateString()])
                    ->where(fn($q) => $q->whereNull('dv.estado')->orWhereNotIn('dv.estado', ['rechazada', 'rechazado', 'cancelada']))
                    ->get(['dv.empleado_id', 'dv.fecha_efectiva', 'dv.tipo', 'dv.estado', 'mo.nombre as motivo',
                           'dv.empleado_nombre', 'dv.cargo_nombre', 'dv.sucursal_nombre'])
                    ->keyBy('empleado_id');
                $emps = $base->whereIn('e.id', $des->keys()->all())->get()->keyBy('empleado_id');
                $filas = $des->map(function ($d) use ($emps) {
                    $e = $emps[$d->empleado_id] ?? null;
                    return (object) [
                        'empleado_id'   => $d->empleado_id,
                        'codigo'        => $e->codigo ?? '',
                        'nombres'       => $e->nombres ?? $d->empleado_nombre,
                        'apellidos'     => $e->apellidos ?? '',
                        'cargo'         => $e->cargo ?? $d->cargo_nombre,
                        'sucursal'      => $e->sucursal ?? $d->sucursal_nombre,
                        'departamento'  => $e->departamento ?? null,
                        'fecha_ingreso' => $e->fecha_ingreso ?? null,
                        'fecha_baja'    => $d->fecha_efectiva,
                        'tipo_baja'     => $d->tipo,
                        'motivo'        => $d->motivo,
                        'estado'        => $d->estado,
                    ];
                })->sortBy('fecha_baja')->values();
                break;
        }

        // El salario solo lo ven administrador de RRHH y técnico de planillas (no analistas)
        $u = $request->user();
        if (!$u->hasRole('rrhh_admin') && !$u->hasRole('tecnico_planillas')) {
            $filas = collect($filas)->map(function ($r) { unset($r->salario_base, $r->monto_vacacion, $r->pagado_mes); return $r; });
        }

        if (!in_array($v['tipo'], ['aniversarios', 'cumpleanos', 'bajas', 'vacaciones'])) {
            $filas = collect($filas)->sortBy([['sucursal', 'asc'], ['apellidos', 'asc']])->values();
        }

        return response()->json(['success' => true, 'data' => [
            'tipo' => $v['tipo'], 'anio' => $anio, 'mes' => $mes, 'filas' => $filas, 'total' => count($filas),
        ]]);
    }

    // ─── Planilla Única (SPU) ────────────────────────────────────────────────

    /**
     * GET /rrhh/reportes/spu?anio&mes&nit&patronal&centro[&formato=csv]
     * Vista previa (JSON) o archivo CSV para cargar en el SPU de la SSF.
     */
    public function spu(Request $request, \App\Services\RRHH\PlanillaUnicaService $svc)
    {
        $v = $request->validate([
            'anio'     => 'required|integer|min:2020|max:2099',
            'mes'      => 'required|integer|min:1|max:12',
            'nit'      => ['required', 'regex:/^\d{14}$/'],
            'patronal' => ['required', 'regex:/^\d{9}$/'],
            'centro'   => ['required', 'regex:/^\d{3}$/'],
            'formato'  => 'nullable|in:json,csv',
        ], [
            'nit.regex'      => 'El NIT del empleador debe tener 14 dígitos, sin guiones.',
            'patronal.regex' => 'El número patronal debe tener 9 dígitos.',
            'centro.regex'   => 'El centro de trabajo debe tener 3 dígitos (ej. 001).',
        ]);

        $r = $svc->generar((int) $v['anio'], (int) $v['mes'], [
            'nit' => $v['nit'], 'patronal' => $v['patronal'], 'centro' => $v['centro'],
        ]);

        if (($v['formato'] ?? 'json') === 'csv') {
            $nombre = 'SPU-' . ($r['resumen']['periodo'] ?? '') . '-' . $v['patronal'] . '.csv';
            return response($svc->aCsv($r['filas']), 200, [
                'Content-Type'        => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="' . $nombre . '"',
            ]);
        }

        return response()->json(['success' => true, 'data' => $r]);
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    private function validarPeriodo(Request $request, bool $conTipo = false): array
    {
        $rules = [
            'anio'     => 'required|integer|min:2020|max:2099',
            'mes'      => 'required|integer|min:1|max:12',
            'quincena' => 'nullable|integer|in:1,2',
        ];
        if ($conTipo) $rules['tipo'] = 'nullable|in:' . implode(',', self::TIPOS);
        $v = $request->validate($rules);
        return [
            'anio'     => (int) $v['anio'],
            'mes'      => (int) $v['mes'],
            'quincena' => isset($v['quincena']) ? (int) $v['quincena'] : null,
            'tipo'     => $v['tipo'] ?? 'salarios',
        ];
    }

    /** Agrega código, nombre, cargo y sucursal (pgsql) a filas con empleado_id. */
    private function conEmpleado($filas)
    {
        $filas = collect($filas);
        $ids = $filas->pluck('empleado_id')->filter()->unique()->values()->all();
        $emps = empty($ids) ? collect() : DB::connection('pgsql')->table('empleados as e')
            ->leftJoin('cargos as c', 'c.id', '=', 'e.cargo_id')
            ->leftJoin('sucursales as s', 's.id', '=', 'e.sucursal_id')
            ->whereIn('e.id', $ids)
            ->get(['e.id', 'e.codigo', 'e.nombres', 'e.apellidos', 'c.nombre as cargo', 's.nombre as sucursal'])
            ->keyBy('id');

        return $filas->map(function ($r) use ($emps) {
            $r = (object) $r;
            $e = $emps[$r->empleado_id] ?? null;
            $r->codigo    = $e->codigo    ?? ($r->codigo    ?? '');
            $r->nombres   = $e->nombres   ?? ($r->nombres   ?? '');
            $r->apellidos = $e->apellidos ?? ($r->apellidos ?? '');
            $r->cargo     = $e->cargo     ?? ($r->cargo     ?? '');
            $r->sucursal  = $e->sucursal  ?? ($r->sucursal  ?? '');
            foreach ($r as $k => $val) {
                if (is_string($val) && is_numeric($val) && !in_array($k, ['codigo'])) $r->$k = round((float) $val, 2);
            }
            return $r;
        });
    }

    /** Suma todas las columnas numéricas de las filas. */
    private function sumar($filas): array
    {
        $tot = [];
        foreach ($filas as $r) {
            foreach ((array) $r as $k => $val) {
                if (in_array($k, ['empleado_id', 'codigo', 'quincenas'])) continue;
                if (is_int($val) || is_float($val)) $tot[$k] = round(($tot[$k] ?? 0) + $val, 2);
            }
        }
        $tot['empleados'] = count($filas);
        return $tot;
    }
}
