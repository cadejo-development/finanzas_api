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

    // ─── Remesa bancaria: pagos de la quincena por transferencia y por cheque ─

    /**
     * GET /rrhh/reportes/remesa-banco?tipo&anio&mes&quincena
     * Líquido por persona con su cuenta bancaria principal y forma de pago.
     * El total "transferencia" es lo que debe sumar el archivo del banco; los marcados
     * con pago con cheque van aparte. Alerta a quien no tiene cuenta y no es cheque.
     */
    public function remesaBanco(Request $request): JsonResponse
    {
        $v = $request->validate([
            'tipo'     => 'required|in:' . implode(',', [...self::TIPOS, 'aguinaldo']),
            'anio'     => 'required|integer|min:2020|max:2099',
            'mes'      => 'required_unless:tipo,aguinaldo|nullable|integer|min:1|max:12',
            'quincena' => 'required_unless:tipo,aguinaldo|nullable|integer|in:1,2',
        ]);
        // Aguinaldo: una planilla por año (se registra como diciembre, 1a quincena)
        if ($v['tipo'] === 'aguinaldo') { $v['mes'] = 12; $v['quincena'] = 1; }
        [$anio, $mes, $q, $tipo] = [(int) $v['anio'], (int) $v['mes'], (int) $v['quincena'], $v['tipo']];
        $agu = $tipo === 'aguinaldo'
            ? DB::connection('rrhh')->table('planilla_aguinaldo')->where('anio', $anio)->first(['id', 'fecha_pago', 'fecha_corte'])
            : null;

        $planilla = match ($tipo) {
            'salarios' => DB::connection('rrhh')->table('planilla_lineas as pl')
                ->join('planillas as p', 'p.id', '=', 'pl.planilla_id')
                ->where('p.anio', $anio)->where('p.mes', $mes)->where('p.quincena', $q)
                ->where('p.tipo_planilla', 'salarios')->where('pl.estado', 'activo')
                ->groupBy('pl.empleado_id')->selectRaw('pl.empleado_id, SUM(pl.salario_neto) AS liquido')->pluck('liquido', 'empleado_id'),
            'honorarios' => DB::connection('rrhh')->table('planilla_sp_lineas as l')
                ->join('planillas_sp as p', 'p.id', '=', 'l.planilla_sp_id')
                ->where('p.anio', $anio)->where('p.mes', $mes)->where('p.quincena', $q)->whereNotNull('l.empleado_id')
                ->groupBy('l.empleado_id')->selectRaw('l.empleado_id, SUM(l.liquido) AS liquido')->pluck('liquido', 'empleado_id'),
            // La propina que se paga en esta quincena es la de las ventas de la quincena anterior
            'propinas' => DB::connection('rrhh')->table('propina_detalles as d')
                ->join('propina_periodos as p', 'p.id', '=', 'd.periodo_id')
                ->where('p.anio', $q === 1 ? ($mes === 1 ? $anio - 1 : $anio) : $anio)
                ->where('p.mes', $q === 1 ? ($mes === 1 ? 12 : $mes - 1) : $mes)
                ->where('p.quincena', $q === 1 ? 2 : 1)->where('d.incluido', true)
                ->groupBy('d.empleado_id')->selectRaw('d.empleado_id, SUM(COALESCE(d.total_propina,0)) AS liquido')->pluck('liquido', 'empleado_id'),
            'aguinaldo' => DB::connection('rrhh')->table('planilla_aguinaldo_lineas')
                ->where('planilla_aguinaldo_id', $agu->id ?? 0)->where('estado', 'activo')
                ->groupBy('empleado_id')->selectRaw('empleado_id, SUM(aguinaldo_neto) AS liquido')->pluck('liquido', 'empleado_id'),
        };

        $ids = $planilla->keys()->all();

        // Propinas de quien ya se retiró antes del día de pago: van en el cheque de su liquidación
        $enLiquidacion = collect();
        // Salarios/honorarios: quien renunció o abandonó cobra con el cheque del finiquito (entrevista de salida)
        if ($ids) {
            $diaPago = $agu ? Carbon::parse($agu->fecha_pago ?? $agu->fecha_corte ?? "{$anio}-12-20")
                : ($q === 1 ? Carbon::create($anio, $mes, 15) : Carbon::create($anio, $mes, 1)->endOfMonth()->startOfDay());
            $ingresos = DB::connection('pgsql')->table('empleados')->whereIn('id', $ids)->pluck('fecha_ingreso', 'id');
            $enLiquidacion = DB::connection('rrhh')->table('desvinculaciones')->whereIn('empleado_id', $ids)
                ->when($tipo !== 'propinas', fn ($w) => $w->whereIn('tipo', ['renuncia', 'abandono']))
                ->where(fn ($w) => $w->whereNull('estado')->orWhereNotIn('estado', ['pendiente_gerencia_ops', 'pendiente_rrhh', 'retractada', 'rechazado']))
                ->groupBy('empleado_id')->selectRaw('empleado_id, MAX(fecha_efectiva) AS salida')->pluck('salida', 'empleado_id')
                ->filter(fn ($salida, $id) => Carbon::parse($salida)->lessThan($diaPago)
                    && !(!empty($ingresos[$id]) && Carbon::parse($ingresos[$id])->greaterThan(Carbon::parse($salida))));
        }
        $cuentas = DB::connection('rrhh')->table('expediente_cuentas_banco')->whereIn('empleado_id', $ids)
            ->orderByDesc('es_principal')->orderBy('id')->get(['empleado_id', 'banco', 'tipo_cuenta', 'numero_cuenta'])
            ->unique('empleado_id')->keyBy('empleado_id');
        $cheque = DB::connection('rrhh')->table('empleado_pago_cheque')->where('activo', true)->whereIn('empleado_id', $ids)->pluck('empleado_id')->flip();

        $filas = [];
        foreach ($planilla as $empId => $liq) {
            $liq = round((float) $liq, 2);
            if ($liq <= 0) continue;
            $cta = $cuentas[$empId] ?? null;
            $esCheque = isset($cheque[$empId]);
            $esLiq    = isset($enLiquidacion[$empId]);
            $filas[] = [
                'empleado_id'   => $empId,
                'forma_pago'    => $esLiq ? 'Liquidación' : ($esCheque ? 'Cheque' : 'Transferencia'),
                'banco'         => $cta->banco ?? '',
                'tipo_cuenta'   => $cta->tipo_cuenta ?? '',
                'numero_cuenta' => $cta->numero_cuenta ?? '',
                'liquido'       => $liq,
                'observacion'   => $esLiq ? 'Retirado: se paga con el cheque del finiquito' : ((!$esCheque && !$cta) ? 'Sin cuenta bancaria: registrar cuenta o marcar cheque' : ''),
            ];
        }
        $filas = $this->conEmpleado($filas)
            ->sort(fn ($a, $b) => [$a->forma_pago, (string) $a->apellidos] <=> [$b->forma_pago, (string) $b->apellidos])->values();

        $remesa = DB::connection('rrhh')->table('remesas_banco')
            ->where(['tipo' => $tipo, 'anio' => $anio, 'mes' => $mes, 'quincena' => $q])->first();

        $grupo = fn ($f) => ['empleados' => $filas->where('forma_pago', $f)->count(), 'total' => round($filas->where('forma_pago', $f)->sum('liquido'), 2)];
        return response()->json(['success' => true, 'data' => [
            'tipo' => $tipo, 'anio' => $anio, 'mes' => $mes, 'quincena' => $q,
            'correlativo'          => $this->correlativoPara($tipo, $anio, $mes, $q),
            'correlativo_asignado' => (bool) $remesa,
            'fecha_pago'           => $remesa->fecha_pago ?? null,
            'transferencia' => $grupo('Transferencia'),
            'cheque'        => $grupo('Cheque'),
            'liquidacion'   => $grupo('Liquidación'),
            'sin_cuenta'    => $filas->where('forma_pago', 'Transferencia')->where('numero_cuenta', '')->count(),
            'liquido'       => round($filas->sum('liquido'), 2),
            'filas'         => $filas,
        ]]);
    }

    /** Código de cliente de Cadejo en el BAC (posiciones 2-6 del archivo). */
    private const BAC_CLIENTE = '46020';
    /** Último correlativo usado por BRILO antes del portal (2Q noviembre 2026: 959, 960, 961). */
    private const BAC_ULTIMO_BRILO = 961;

    /** Orden dentro del bloque de cada quincena (como en BRILO: 959 salarios, 960 propinas, 961 honorarios). */
    private const BAC_ORDEN = ['salarios' => 0, 'propinas' => 1, 'honorarios' => 2];

    /**
     * Correlativo que le corresponde a una planilla: cada quincena reserva un bloque de 3
     * números (salarios, propinas, honorarios), sin importar cuál se genere primero.
     */
    private function correlativoPara(string $tipo, int $anio, int $mes, int $q): int
    {
        $t = DB::connection('rrhh')->table('remesas_banco');
        $propio = (clone $t)->where(['tipo' => $tipo, 'anio' => $anio, 'mes' => $mes, 'quincena' => $q])->value('numero');
        if ($propio) return (int) $propio;
        // Aguinaldo: fuera de los bloques quincenales, toma el siguiente número libre
        if (!isset(self::BAC_ORDEN[$tipo])) return max(self::BAC_ULTIMO_BRILO, (int) (clone $t)->max('numero')) + 1;
        $hermana = (clone $t)->where(['anio' => $anio, 'mes' => $mes, 'quincena' => $q])->whereIn('tipo', array_keys(self::BAC_ORDEN))->first(['tipo', 'numero']);
        $base = $hermana
            ? $hermana->numero - self::BAC_ORDEN[$hermana->tipo]
            : max(self::BAC_ULTIMO_BRILO, (int) (clone $t)->max('numero')) + 1;
        return $base + self::BAC_ORDEN[$tipo];
    }

    /**
     * GET /rrhh/reportes/remesa-banco/prn?tipo&anio&mes&quincena&numero&fecha
     * Archivo de transferencias en el formato del BAC (.PRN, ancho fijo, ISO-8859-1, CRLF):
     *   Encabezado (61): B + cliente(5) + planilla(4) + 25 esp + fecha AAAAMMDD + total centavos (13, der.) + registros (5, der.)
     *   Detalle (131):   T + cliente(5) + planilla(4) + documento DUI 9 / NIT 14 (20, izq.) + correlativo+fecha (13, der.)
     *                    + monto centavos (13, der.) + 5 esp + concepto (61, izq.) + número de cuenta (9, der.)
     * Solo transferencias: quedan fuera los marcados con cheque y quienes no tienen cuenta.
     */
    public function remesaBancoPrn(Request $request)
    {
        $v = $request->validate([
            'numero' => 'nullable|integer|min:1|max:9999',
            'fecha'  => 'required|date',
        ]);
        $datos = $this->remesaBanco($request)->getData(true)['data'];

        // Correlativo: el ya asignado a esta planilla; si no, el indicado o el siguiente libre
        $clave  = ['tipo' => $datos['tipo'], 'anio' => $datos['anio'], 'mes' => $datos['mes'], 'quincena' => $datos['quincena']];
        $tabla  = fn () => DB::connection('rrhh')->table('remesas_banco');
        $previa = $tabla()->where($clave)->first();
        $num    = (int) ($v['numero'] ?? 0) ?: $this->correlativoPara($clave['tipo'], $clave['anio'], $clave['mes'], $clave['quincena']);
        if ($tabla()->where('numero', $num)->where(fn ($w) => $w->where('tipo', '!=', $clave['tipo'])->orWhere('anio', '!=', $clave['anio'])
                ->orWhere('mes', '!=', $clave['mes'])->orWhere('quincena', '!=', $clave['quincena']))->exists()) {
            return response()->json(['success' => false, 'message' => "El correlativo {$num} ya se usó en otra planilla."], 422);
        }
        $numero = str_pad((string) $num, 4, '0', STR_PAD_LEFT);
        $v['numero'] = $num;
        $fecha  = Carbon::parse($v['fecha'])->format('Ymd');
        $desc   = ['salarios' => 'PLANILLA DE SALARIOS', 'honorarios' => 'PLANILLA DE HONORARIOS', 'propinas' => 'PLANILLA DE PROPINA', 'aguinaldo' => 'PLANILLA DE AGUINALDO'][$datos['tipo']];

        $trans = collect($datos['filas'])->filter(fn ($r) => $r['forma_pago'] === 'Transferencia' && $r['numero_cuenta'] !== '')
            ->sortBy(fn ($r) => str_pad((string) $r['codigo'], 10, '0', STR_PAD_LEFT))->values();
        $docs = DB::connection('rrhh')->table('expediente_documentos')->whereIn('tipo', ['dui', 'nit'])
            ->whereIn('empleado_id', $trans->pluck('empleado_id'))->get(['empleado_id', 'tipo', 'numero'])
            ->groupBy('empleado_id')->map(fn ($g) => $g->firstWhere('tipo', 'dui')->numero ?? $g->firstWhere('tipo', 'nit')->numero ?? '');

        $mayus = fn ($s) => mb_strtoupper(trim(preg_replace('/\s+/', ' ', (string) $s)), 'UTF-8');
        $lineas = []; $total = 0;
        foreach ($trans as $i => $r) {
            $cent  = (int) round($r['liquido'] * 100);
            $total += $cent;
            $cuenta = preg_replace('/\D/', '', $r['numero_cuenta']);
            $concepto = mb_substr('Pago Planilla ' . mb_substr($desc, 0, 16) . ' ' . $mayus($r['nombres'] . ' ' . $r['apellidos']), 0, 61);
            $doc = substr(preg_replace('/\D/', '', (string) ($docs[$r['empleado_id']] ?? '')), 0, 20);
            $lineas[] = 'T' . self::BAC_CLIENTE . $numero
                . str_pad($doc, 20)
                . str_pad(($i + 1) . $fecha, 13, ' ', STR_PAD_LEFT)
                . str_pad((string) $cent, 13, ' ', STR_PAD_LEFT)
                . str_repeat(' ', 5)
                . $concepto . str_repeat(' ', 61 - mb_strlen($concepto))
                . str_pad($cuenta, 9, ' ', STR_PAD_LEFT);
        }
        $enc = 'B' . self::BAC_CLIENTE . $numero . str_repeat(' ', 25) . $fecha
            . str_pad((string) $total, 13, ' ', STR_PAD_LEFT) . str_pad((string) count($lineas), 5, ' ', STR_PAD_LEFT);

        $tabla()->updateOrInsert($clave, [
            'numero' => $num, 'fecha_pago' => Carbon::parse($v['fecha'])->toDateString(),
            'total' => round($total / 100, 2), 'registros' => count($lineas),
            'generado_por' => $request->user()?->email, 'updated_at' => now(), 'created_at' => $previa->created_at ?? now(),
        ]);

        $txt = mb_convert_encoding(implode("\r\n", array_merge([$enc], $lineas)) . "\r\n", 'ISO-8859-1', 'UTF-8');
        $tipo = ['salarios' => 'SALARIOS', 'honorarios' => 'HONORARIOS', 'propinas' => 'PROPINA', 'aguinaldo' => 'AGUINALDO'][$datos['tipo']];
        $meses = ['ENERO','FEBRERO','MARZO','ABRIL','MAYO','JUNIO','JULIO','AGOSTO','SEPTIEMBRE','OCTUBRE','NOVIEMBRE','DICIEMBRE'];
        $nombre = $datos['tipo'] === 'aguinaldo'
            ? "{$v['numero']}_PLANILLA AGUINALDO_{$datos['anio']}.PRN"
            : "{$v['numero']}_PLANILLA {$tipo}_{$datos['quincena']}Q{$meses[$datos['mes'] - 1]}{$datos['anio']}.PRN";

        return response($txt, 200, [
            'Content-Type'        => 'text/plain; charset=ISO-8859-1',
            'Content-Disposition' => 'attachment; filename="' . $nombre . '"',
            'X-Archivo'           => rawurlencode($nombre),
            'Access-Control-Expose-Headers' => 'X-Archivo',
        ]);
    }

    /**
     * GET /rrhh/reportes/remesa-banco/brilo?tipo&anio&mes&quincena&fecha
     * "BAN_Formato Importacion Transacciones Bancarias" de BRILO (CSV con comas, 13 columnas):
     *   - 1 cargo (C) con el total de transferencias (tipo de cargo de transferencia, documento = correlativo BAC),
     *     igual al total del .PRN, para conciliar contra el estado de cuenta.
     *   - 1 cargo (C) por cada cheque (tipo de cargo de cheque), con el nombre de la persona como acreedor.
     * Omitir contabilización = No: el pago genera su asiento (sueldos por pagar contra banco).
     * Quedan fuera quienes se pagan con el cheque de su liquidación.
     */
    public function remesaBancoBrilo(Request $request)
    {
        $v = $request->validate(['fecha' => 'required|date']);
        $datos = $this->remesaBanco($request)->getData(true)['data'];

        $cta = DB::connection('rrhh')->table('contab_cuentas')
            ->whereIn('clave', ['cuenta_bancaria', 'tipo_cargo_transferencia', 'tipo_cargo_cheque'])->pluck('cuenta', 'clave');
        $banco = trim((string) ($cta['cuenta_bancaria'] ?? ''));
        if ($banco === '') {
            return response()->json(['success' => false, 'message' => 'Falta la cuenta bancaria en Configuración contable (Partida).'], 422);
        }
        $ncp = trim((string) ($cta['tipo_cargo_transferencia'] ?? '')) ?: 'NCP';
        $che = trim((string) ($cta['tipo_cargo_cheque'] ?? '')) ?: 'CHE';

        $fecha  = Carbon::parse($v['fecha'])->format('d/m/Y');
        $meses  = ['enero','febrero','marzo','abril','mayo','junio','julio','agosto','septiembre','octubre','noviembre','diciembre'];
        $nomTipo = ['salarios' => 'salarios', 'honorarios' => 'honorarios', 'propinas' => 'propinas', 'aguinaldo' => 'aguinaldo'][$datos['tipo']];
        $periodo = $datos['tipo'] === 'aguinaldo' ? (string) $datos['anio']
            : ($datos['quincena'] == 1 ? '1a' : '2a') . " quincena {$meses[$datos['mes'] - 1]} {$datos['anio']}";
        $remesa  = DB::connection('rrhh')->table('remesas_banco')
            ->where(['tipo' => $datos['tipo'], 'anio' => $datos['anio'], 'mes' => $datos['mes'], 'quincena' => $datos['quincena']])->first();
        $doc = (string) ($remesa->numero ?? $datos['correlativo']);

        $filas = collect($datos['filas']);
        $trans = $filas->filter(fn ($r) => $r['forma_pago'] === 'Transferencia' && $r['numero_cuenta'] !== '');
        $cheques = $filas->where('forma_pago', 'Cheque')->sortBy(fn ($r) => (string) $r['apellidos'])->values();

        $lim = fn ($t, $n) => mb_substr(trim(preg_replace('/\s+/', ' ', (string) $t)), 0, $n);
        $reg = [];
        if ($trans->count()) {
            $reg[] = ['C', $fecha, $fecha, $banco, $ncp, $doc, number_format($trans->sum('liquido'), 2, '.', ''),
                $lim("Planilla de {$nomTipo}", 150),
                $lim("Pago planilla de {$nomTipo} {$periodo} por transferencia ({$trans->count()} personas)" . ($doc ? " - remesa BAC {$doc}" : ''), 1000),
                '', '', 'No', 'No'];
        }
        foreach ($cheques as $r) {
            $nombre = trim(($r['nombres'] ?? '') . ' ' . ($r['apellidos'] ?? ''));
            $reg[] = ['C', $fecha, '', $banco, $che, '', number_format($r['liquido'], 2, '.', ''),
                $lim($nombre, 150), $lim("Pago planilla de {$nomTipo} {$periodo} con cheque - código {$r['codigo']}", 1000),
                '', '', 'No', 'No'];
        }
        if (!$reg) {
            return response()->json(['success' => false, 'message' => 'No hay pagos por transferencia ni cheque en esta planilla.'], 422);
        }

        $head = ['Tipo de Transacción', 'Fecha', 'Fecha Aplicación Banco', 'Número Cuenta Bancaria', 'Código Tipo de Cargo/Tipo de Abono',
            'Número Documento', 'Monto', 'Nombre Acreedor (Cargos)', 'Motivo/Observaciones', 'Código Centro de Costo',
            'Codigo Sub-Centro de Costo', 'Cheque Entregado', 'Omitir Generar Contabilización'];
        $out = fopen('php://temp', 'r+');
        fputcsv($out, $head);
        foreach ($reg as $r) fputcsv($out, $r);
        rewind($out);
        $csv = mb_convert_encoding(str_replace("\n", "\r\n", stream_get_contents($out)), 'Windows-1252', 'UTF-8');

        $nombre = $datos['tipo'] === 'aguinaldo'
            ? "BAN_AGUINALDO_{$datos['anio']}.csv"
            : 'BAN_' . strtoupper($nomTipo) . "_{$datos['quincena']}Q" . strtoupper($meses[$datos['mes'] - 1]) . $datos['anio'] . '.csv';
        return response($csv, 200, [
            'Content-Type'        => 'text/csv; charset=Windows-1252',
            'Content-Disposition' => 'attachment; filename="' . $nombre . '"',
            'X-Archivo'           => rawurlencode($nombre),
            'Access-Control-Expose-Headers' => 'X-Archivo',
        ]);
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
        if (!$u->hasRole('rrhh_admin') && !$u->hasRole('tecnico_planillas') && !$u->hasRole('contador')) {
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
