<?php

namespace App\Services\RRHH;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Planilla de liquidación por quincena: junta automáticamente los finiquitos de las bajas
 * (despido, renuncia, abandono) cuya fecha efectiva cae en la quincena.
 *  - Solo el finiquito: indemnización, vacación y aguinaldo proporcional, propinas pendientes y otros.
 *    Los días trabajados de la última quincena se quedan en la planilla normal.
 *  - Si RRHH ya guardó la liquidación se usan sus montos; si no, la propuesta del cálculo.
 *  - La vacación proporcional paga ISSS, AFP y renta (y cuotas patronales); lo demás es exento.
 *  - Se paga con cheque. Mientras está en borrador se vuelve a armar cada vez que se consulta.
 */
class PlanillaLiquidacionService
{
    private const EXCLUIDOS = ['pendiente_gerencia_ops', 'pendiente_rrhh', 'retractada', 'rechazado'];

    public function __construct(private PlanillaCalculatorService $calc, private LiquidacionService $liq) {}

    public static function quincenaDe(string $fecha): array
    {
        $f = Carbon::parse($fecha);
        return [$f->year, $f->month, $f->day <= 15 ? 1 : 2];
    }

    private function rango(int $anio, int $mes, int $q): array
    {
        return $q === 1
            ? [Carbon::create($anio, $mes, 1)->toDateString(), Carbon::create($anio, $mes, 15)->toDateString()]
            : [Carbon::create($anio, $mes, 16)->toDateString(), Carbon::create($anio, $mes, 1)->endOfMonth()->toDateString()];
    }

    /** Arma (o actualiza) la planilla de la quincena. Si ya está aprobada la devuelve tal cual. */
    public function sincronizar(int $anio, int $mes, int $q): object
    {
        $rr = DB::connection('rrhh');
        $pl = $rr->table('planillas_liquidacion')->where(['anio' => $anio, 'mes' => $mes, 'quincena' => $q])->first();
        if ($pl && $pl->estado !== 'borrador') return $pl;

        [$desde, $hasta] = $this->rango($anio, $mes, $q);
        $bajas = $rr->table('desvinculaciones')
            ->whereBetween('fecha_efectiva', [$desde, $hasta])
            ->whereIn('tipo', ['despido', 'renuncia', 'abandono'])
            ->where(fn ($w) => $w->whereNull('estado')->orWhereNotIn('estado', self::EXCLUIDOS))
            ->get();

        if (!$pl) {
            if ($bajas->isEmpty()) {
                return (object) ['id' => null, 'anio' => $anio, 'mes' => $mes, 'quincena' => $q, 'estado' => 'borrador',
                    'total_ingresos' => 0, 'total_descuentos' => 0, 'total_patronal' => 0, 'total_liquido' => 0, 'fecha_pago' => null];
            }
            $id = $rr->table('planillas_liquidacion')->insertGetId([
                'anio' => $anio, 'mes' => $mes, 'quincena' => $q, 'estado' => 'borrador',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        } else {
            $id = $pl->id;
        }

        $afpEnt = $rr->table('expediente_documentos')->whereIn('empleado_id', $bajas->pluck('empleado_id')->all())
            ->where('tipo', 'afp')->pluck('entidad_emisora', 'empleado_id');

        $vigentes = [];
        foreach ($bajas as $d) {
            $m = $this->montos($d);
            if ($m === null || $m['total_ingresos'] <= 0) continue;

            // El finiquito ya no va en la planilla de salarios: quitarlo si quedó cargado de antes
            $this->sacarDePlanillaSalarios($d);

            $vac  = $m['vacacion'];
            $ipsfa = str_contains(strtoupper((string) ($afpEnt[$d->empleado_id] ?? '')), 'IPSFA');
            $isss = $this->calc->calcularISSSEmpleado($vac);
            $afp  = $ipsfa ? $this->calc->calcularIPSFAEmpleado($vac) : $this->calc->calcularAFPEmpleado($vac);
            $renta = $this->calc->calcularRenta(max(0, $vac - $isss - $afp));
            $desc = round($isss + $afp + $renta, 2);

            $fila = $m + [
                'planilla_liquidacion_id' => $id,
                'empleado_id'       => (int) $d->empleado_id,
                'tipo'              => $d->tipo,
                'fecha_retiro'      => Carbon::parse($d->fecha_efectiva)->toDateString(),
                'isss_empleado'     => $isss,
                'afp_empleado'      => $afp,
                'renta'             => $renta,
                'total_descuentos'  => $desc,
                'isss_patronal'     => $this->calc->calcularISSSPatronal($vac),
                'afp_patronal'      => $ipsfa ? $this->calc->calcularIPSFAPatronal($vac) : $this->calc->calcularAFPPatronal($vac),
                'insaforp_patronal' => $this->calc->calcularINCAF($vac),
                'liquido'           => round($m['total_ingresos'] - $desc, 2),
                'updated_at'        => now(),
            ];
            $rr->table('planilla_liquidacion_lineas')->updateOrInsert(['desvinculacion_id' => $d->id], $fila + ['created_at' => now()]);
            $vigentes[] = (int) $d->id;

            // Para el finiquito impreso: descuentos de ley de la vacación
            $det = json_decode((string) ($d->liq_detalle ?? ''), true) ?: [];
            if (($det['descuentos_vacacion'] ?? null) !== $desc && $d->liq_registrada_en) {
                $det['descuentos_vacacion'] = $desc;
                $rr->table('desvinculaciones')->where('id', $d->id)->update(['liq_detalle' => json_encode($det, JSON_UNESCAPED_UNICODE)]);
            }
        }

        // Quien ya no aplica (retractada, rechazada, cambió de fecha) sale de la planilla
        $rr->table('planilla_liquidacion_lineas')->where('planilla_liquidacion_id', $id)
            ->when($vigentes, fn ($w) => $w->whereNotIn('desvinculacion_id', $vigentes))->delete();

        $lin = $rr->table('planilla_liquidacion_lineas')->where('planilla_liquidacion_id', $id);
        $rr->table('planillas_liquidacion')->where('id', $id)->update([
            'total_ingresos'   => round((clone $lin)->sum('total_ingresos'), 2),
            'total_descuentos' => round((clone $lin)->sum('total_descuentos'), 2),
            'total_patronal'   => round((clone $lin)->sum(DB::raw('isss_patronal + afp_patronal + insaforp_patronal')), 2),
            'total_liquido'    => round((clone $lin)->sum('liquido'), 2),
            'updated_at'       => now(),
        ]);
        return $rr->table('planillas_liquidacion')->where('id', $id)->first();
    }

    /** Montos del finiquito: los guardados por RRHH o la propuesta del cálculo. */
    private function montos(object $d): ?array
    {
        if ($d->liq_registrada_en) {
            $r = [
                'registrada'    => true,
                'indemnizacion' => (float) $d->liq_indemnizacion,
                'vacacion'      => (float) $d->liq_vacacion,
                'aguinaldo'     => (float) $d->liq_aguinaldo,
                'propinas'      => (float) ($d->liq_propinas ?? 0),
                'otros'         => (float) $d->liq_otros,
            ];
        } else {
            try {
                $p = $this->liq->calcular((int) $d->empleado_id, (string) $d->tipo, Carbon::parse($d->fecha_efectiva)->toDateString());
            } catch (\Throwable $e) {
                return null; // sin fecha de ingreso u otro dato: aparece cuando RRHH guarde la liquidación
            }
            $r = [
                'registrada'    => false,
                'indemnizacion' => (float) $p['indemnizacion'],
                'vacacion'      => (float) $p['vacacion'],
                'aguinaldo'     => (float) $p['aguinaldo'],
                'propinas'      => (float) $p['propinas'],
                'otros'         => 0.0,
            ];
        }
        foreach (['indemnizacion', 'vacacion', 'aguinaldo', 'propinas', 'otros'] as $k) $r[$k] = round($r[$k], 2);
        $r['total_ingresos'] = round($r['indemnizacion'] + $r['vacacion'] + $r['aguinaldo'] + $r['propinas'] + $r['otros'], 2);
        return $r;
    }

    /** Anula los movimientos de finiquito que se cargaban antes en la planilla de salarios en borrador. */
    private function sacarDePlanillaSalarios(object $d): void
    {
        $hay = DB::connection('rrhh')->table('planilla_movimientos as m')
            ->join('planillas as p', 'p.id', '=', 'm.planilla_id')
            ->where('m.referencia_id', $d->id)->where('m.empleado_id', $d->empleado_id)->where('m.estado', 'activo')
            ->where('p.estado', 'borrador')
            ->whereIn('m.concepto', [
                \App\Http\Controllers\Api\RRHH\PlanillasController::CONCEPTO_LIQUIDACION,
                \App\Http\Controllers\Api\RRHH\PlanillasController::CONCEPTO_VAC_LIQUIDACION,
            ])->exists();
        if ($hay) {
            app(\App\Http\Controllers\Api\RRHH\PlanillasController::class)
                ->aplicarLiquidacionEnPlanilla((int) $d->id, (int) $d->empleado_id, Carbon::parse($d->fecha_efectiva)->toDateString(), 0, 0);
        }
    }

    /** Líneas con código y nombre. */
    public function lineas(int $planillaId)
    {
        $l = DB::connection('rrhh')->table('planilla_liquidacion_lineas')->where('planilla_liquidacion_id', $planillaId)
            ->orderBy('fecha_retiro')->get();
        $emp = DB::connection('pgsql')->table('empleados as e')
            ->leftJoin('departamentos as d', 'd.id', '=', 'e.departamento_id')
            ->whereIn('e.id', $l->pluck('empleado_id')->all())
            ->get(['e.id', 'e.codigo', 'e.nombres', 'e.apellidos', 'e.departamento_id', 'd.nombre as departamento'])->keyBy('id');
        return $l->map(function ($r) use ($emp) {
            $e = $emp[$r->empleado_id] ?? null;
            $r->codigo = $e->codigo ?? null;
            $r->nombre = $e ? trim($e->nombres . ' ' . $e->apellidos) : null;
            $r->departamento_id = $e->departamento_id ?? null;
            $r->departamento = $e->departamento ?? null;
            return $r;
        })->values();
    }

    /** Partida contable de la planilla de liquidación (mismo formato que la de salarios). */
    public function partida(object $pl): array
    {
        $rr  = DB::connection('rrhh');
        $cta = $rr->table('contab_cuentas')->pluck('cuenta', 'clave');
        $cecos = $rr->table('contab_ceco_departamento')->get()->keyBy('departamento_id');
        $lineas = $this->lineas((int) $pl->id);
        $afpEnt = $rr->table('expediente_documentos')->whereIn('empleado_id', $lineas->pluck('empleado_id')->all())
            ->where('tipo', 'afp')->pluck('entidad_emisora', 'empleado_id');

        $adv = []; $mov = [];
        $add = function (string $clave, string $lado, float $monto, ?object $ceco = null) use (&$mov, $cta, &$adv) {
            $monto = round($monto, 2);
            if (abs($monto) < 0.005) return;
            $c = $cta[$clave] ?? null;
            if (!$c) { $adv["cta:$clave"] = "Falta la cuenta contable para \"$clave\"."; $c = 'SIN-CUENTA'; }
            $cc = $ceco->ceco ?? ''; $sc = $ceco->subceco ?? '';
            $k = "$lado|$c|$cc|$sc";
            $mov[$k] ??= ['cuenta' => $c, 'clave' => $clave, 'debe' => 0.0, 'haber' => 0.0, 'ceco' => $cc, 'subceco' => $sc, 'desc' => null];
            $mov[$k][$lado === 'D' ? 'debe' : 'haber'] += $monto;
        };
        $sinCeco = 0;
        foreach ($lineas as $l) {
            $ceco = $cecos[$l->departamento_id ?? 0] ?? null;
            if (!$ceco || !$ceco->ceco) $sinCeco++;
            $e = strtoupper((string) ($afpEnt[$l->empleado_id] ?? ''));
            $afp = str_contains($e, 'IPSFA') ? 'ipsfa' : (str_contains($e, 'CONF') ? 'confia' : 'crecer');

            $add('gasto_indemnizacion', 'D', (float) $l->indemnizacion + (float) $l->otros, $ceco);
            $add('gasto_vacaciones',    'D', (float) $l->vacacion, $ceco);
            $add('gasto_aguinaldo',     'D', (float) $l->aguinaldo, $ceco);
            // Las propinas ya se registraron como gasto en su planilla: aquí se salda la cuenta por pagar
            $add('pagar_propinas',      'D', (float) $l->propinas);
            $add('gasto_pat_isss',      'D', (float) $l->isss_patronal, $ceco);
            $add("gasto_pat_$afp",      'D', (float) $l->afp_patronal, $ceco);
            $add('gasto_pat_incaf',     'D', (float) $l->insaforp_patronal, $ceco);

            $add('pat_isss',  'H', (float) $l->isss_patronal);
            $add("pat_$afp",  'H', (float) $l->afp_patronal);
            $add('pat_incaf', 'H', (float) $l->insaforp_patronal);
            $add('ret_isss',  'H', (float) $l->isss_empleado);
            $add("ret_$afp",  'H', (float) $l->afp_empleado);
            $add('ret_renta', 'H', (float) $l->renta);
            $add('pagar_indemnizacion', 'H', (float) $l->liquido);
        }
        if ($sinCeco) $adv['ceco'] = "$sinCeco persona(s) sin centro de costo: su departamento no tiene código de BRILO asignado.";
        if ($pl->estado === 'borrador') $adv['borrador'] = 'La planilla de liquidación está en borrador: puede cambiar si se registran o modifican bajas de la quincena.';

        $filas = array_values($mov);
        usort($filas, fn ($a, $b) => [$a['haber'] > 0, $a['cuenta'], $a['ceco']] <=> [$b['haber'] > 0, $b['cuenta'], $b['ceco']]);
        foreach ($filas as &$f) { $f['debe'] = round($f['debe'], 2); $f['haber'] = round($f['haber'], 2); }
        unset($f);
        $debe = round(array_sum(array_column($filas, 'debe')), 2);
        $haber = round(array_sum(array_column($filas, 'haber')), 2);
        if (abs($debe - $haber) >= 0.01) $adv['cuadre'] = 'La partida no cuadra por $' . number_format($debe - $haber, 2) . '.';
        $tipoPartida = $cta['tipo_partida_liquidacion'] ?? ($cta['tipo_partida'] ?? null);
        if (!$tipoPartida) $adv['tipo'] = 'Falta el código de tipo de partida de BRILO (Configuración contable).';

        $meses = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
        [, $hasta] = $this->rango((int) $pl->anio, (int) $pl->mes, (int) $pl->quincena);
        return [
            'planilla'    => ['id' => $pl->id, 'anio' => $pl->anio, 'mes' => $pl->mes, 'quincena' => $pl->quincena, 'estado' => $pl->estado],
            'numero'      => sprintf('LIQ%04d%02dQ%d', $pl->anio, $pl->mes, $pl->quincena),
            'tipo'        => $tipoPartida ?? '',
            'fecha'       => Carbon::parse($hasta)->format('d/m/Y'),
            'descripcion' => 'Planilla de liquidación ' . ($pl->quincena == 1 ? '1a' : '2a') . " quincena de {$meses[$pl->mes]} {$pl->anio}",
            'filas'       => $filas,
            'total_debe'  => $debe,
            'total_haber' => $haber,
            'diferencia'  => round($debe - $haber, 2),
            'empleados'   => $lineas->count(),
            'advertencias'=> array_values($adv),
        ];
    }
}
