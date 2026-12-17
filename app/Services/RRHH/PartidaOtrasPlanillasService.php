<?php

namespace App\Services\RRHH;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Partidas contables de las planillas que no son de salarios, con las cuentas que usa Contabilidad
 * (partidas de BRILO de diciembre 2026 revisadas por Contabilidad):
 *
 *  Honorarios: DEBE honorarios profesionales (todo el ingreso, sin separar horas extra) por centro de costo;
 *              HABER retención ISR personal eventual y sueldos por pagar (líquido).
 *  Propinas:   DEBE propinas por pagar a empleados (Aeropuerto 2 y Malcriadas: propinas Aeropuerto 2), sin centro de costo;
 *              HABER sueldos por pagar (líquido). Quien ya se retiró cobra en su liquidación y queda fuera.
 *  Aguinaldo:  DEBE gasto de aguinaldo por centro de costo (sub-centro de producción: costo de aguinaldo);
 *              HABER retención ISR permanente y aguinaldos por pagar (líquido).
 *
 * Mismo formato de salida que PartidaPlanillaService (vista previa y CSV de múltiples partidas de BRILO).
 */
class PartidaOtrasPlanillasService
{
    private const MESES = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

    private array $mov = [];
    private array $adv = [];
    private $cta;

    private function iniciar(): void
    {
        $this->mov = [];
        $this->adv = [];
        $this->cta = DB::connection('rrhh')->table('contab_cuentas')->pluck('cuenta', 'clave');
    }

    private function add(string $clave, string $lado, float $monto, ?object $ceco = null, ?string $desc = null): void
    {
        $monto = round($monto, 2);
        if (abs($monto) < 0.005) return;
        $c = $this->cta[$clave] ?? null;
        if (!$c) { $this->adv["cta:$clave"] = "Falta la cuenta contable para \"$clave\" (Configuración contable)."; $c = 'SIN-CUENTA'; }
        $cc = $ceco->ceco ?? '';
        $sc = $ceco->subceco ?? '';
        $k  = "$lado|$c|$cc|$sc|" . ($desc ?? $clave);
        $this->mov[$k] ??= ['cuenta' => $c, 'clave' => $clave, 'debe' => 0.0, 'haber' => 0.0, 'ceco' => $cc, 'subceco' => $sc, 'desc' => $desc, 'auxiliar' => null];
        $this->mov[$k][$lado === 'D' ? 'debe' : 'haber'] += $monto;
    }

    /** Centro de costo de cada empleado según su departamento. */
    private function cecos(array $empIds): array
    {
        $depto = DB::connection('pgsql')->table('empleados')->whereIn('id', $empIds)->pluck('departamento_id', 'id');
        $map   = DB::connection('rrhh')->table('contab_ceco_departamento')->get()->keyBy('departamento_id');
        $r = [];
        foreach ($empIds as $id) $r[$id] = $map[$depto[$id] ?? 0] ?? null;
        return $r;
    }

    private function resultado(string $numero, string $fecha, string $descripcion, int $empleados, array $info): array
    {
        $filas = array_values($this->mov);
        usort($filas, fn($a, $b) => [$a['haber'] > 0, $a['cuenta'], $a['ceco'], $a['subceco']] <=> [$b['haber'] > 0, $b['cuenta'], $b['ceco'], $b['subceco']]);
        foreach ($filas as &$f) { $f['debe'] = round($f['debe'], 2); $f['haber'] = round($f['haber'], 2); }
        unset($f);
        $debe  = round(array_sum(array_column($filas, 'debe')), 2);
        $haber = round(array_sum(array_column($filas, 'haber')), 2);
        $dif   = round($debe - $haber, 2);
        if (abs($dif) >= 0.01) $this->adv['cuadre'] = 'La partida no cuadra por $' . number_format($dif, 2) . '. Revisa líneas con descuentos fuera de lo normal.';
        if (!($this->cta['tipo_partida'] ?? null)) $this->adv['tipo'] = 'Falta el código de tipo de partida de BRILO (Configuración contable).';

        return [
            'planilla'    => $info,
            'numero'      => $numero,
            'tipo'        => $this->cta['tipo_partida'] ?? '',
            'fecha'       => $fecha,
            'descripcion' => $descripcion,
            'filas'       => $filas,
            'total_debe'  => $debe,
            'total_haber' => $haber,
            'diferencia'  => $dif,
            'empleados'   => $empleados,
            'advertencias'=> array_values($this->adv),
        ];
    }

    private static function finQuincena(int $anio, int $mes, int $q): Carbon
    {
        return $q === 1 ? Carbon::create($anio, $mes, 15) : Carbon::create($anio, $mes, 1)->endOfMonth()->startOfDay();
    }

    // ─── Honorarios ─────────────────────────────────────────────────────────────

    public function honorarios(int $anio, int $mes, int $q): array
    {
        $this->iniciar();
        $rr = DB::connection('rrhh');
        $pls = $rr->table('planillas_sp')->where(['anio' => $anio, 'mes' => $mes, 'quincena' => $q])->get(['id', 'estado']);
        abort_if($pls->isEmpty(), 404, 'No hay planilla de honorarios en esa quincena.');
        if ($pls->contains(fn($p) => $p->estado !== 'cerrada')) {
            $this->adv['estado'] = 'La planilla de honorarios todavía no está cerrada: la partida puede cambiar.';
        }
        $lineas = $rr->table('planilla_sp_lineas')->whereIn('planilla_sp_id', $pls->pluck('id'))->get();
        $empIds = $lineas->pluck('empleado_id')->filter()->unique()->values()->all();
        $cecos  = $this->cecos($empIds);
        $sinCeco = 0;
        foreach ($lineas as $l) {
            $ceco = $l->empleado_id ? ($cecos[$l->empleado_id] ?? null) : null;
            if (!$ceco) $sinCeco++;
            // Todo el ingreso de honorarios va a honorarios profesionales (Contabilidad: no mezclar sueldos ni horas extra)
            $this->add('gasto_honorarios', 'D', (float) $l->total_ingresos, $ceco);
            $this->add('ret_renta_eventual', 'H', (float) $l->retencion_isr);
            $this->add('pagar_salarios', 'H', (float) $l->liquido, null, 'Honorarios por pagar (líquido)');
        }
        if ($sinCeco) $this->adv['ceco'] = "$sinCeco persona(s) sin centro de costo: su departamento no tiene código de BRILO o no está vinculada a un empleado.";

        $qn = $q === 1 ? '1a' : '2a';
        return $this->resultado(
            sprintf('HON%04d%02dQ%d', $anio, $mes, $q),
            self::finQuincena($anio, $mes, $q)->format('d/m/Y'),
            "Planilla de honorarios {$qn} quincena de " . self::MESES[$mes] . " $anio",
            $lineas->count(),
            ['tipo' => 'honorarios', 'anio' => $anio, 'mes' => $mes, 'quincena' => $q, 'estado' => $pls->pluck('estado')->unique()->implode(', ')],
        );
    }

    // ─── Propinas (se pagan en la quincena siguiente a la de las ventas) ────────

    public function propinas(int $anio, int $mes, int $q): array
    {
        $this->iniciar();
        $rr = DB::connection('rrhh');
        // Ventas de la quincena anterior a la de pago
        [$va, $vm, $vq] = $q === 1 ? [$mes === 1 ? $anio - 1 : $anio, $mes === 1 ? 12 : $mes - 1, 2] : [$anio, $mes, 1];

        $det = $rr->table('propina_detalles as d')->join('propina_periodos as p', 'p.id', '=', 'd.periodo_id')
            ->where(['p.anio' => $va, 'p.mes' => $vm, 'p.quincena' => $vq])->where('d.incluido', true)
            ->get(['d.empleado_id', 'p.sucursal_id', 'p.estado', DB::raw('COALESCE(d.total_propina,0) AS monto')]);
        abort_if($det->isEmpty(), 404, 'No hay propinas calculadas para pagar en esa quincena.');
        if ($det->contains(fn($d) => !in_array($d->estado, ['aprobado', 'integrado', 'pagado'], true))) {
            $this->adv['estado'] = 'Hay sucursales con la propina todavía sin aprobar: la partida puede cambiar.';
        }

        // Quien ya se retiró antes del día de pago cobra la propina en el cheque de su liquidación
        $diaPago = self::finQuincena($anio, $mes, $q);
        $ids = $det->pluck('empleado_id')->unique()->values()->all();
        $ingresos = DB::connection('pgsql')->table('empleados')->whereIn('id', $ids)->pluck('fecha_ingreso', 'id');
        $retirados = $rr->table('desvinculaciones')->whereIn('empleado_id', $ids)
            ->where(fn($w) => $w->whereNull('estado')->orWhereNotIn('estado', ['pendiente_gerencia_ops', 'pendiente_rrhh', 'retractada', 'rechazado']))
            ->groupBy('empleado_id')->selectRaw('empleado_id, MAX(fecha_efectiva) AS salida')->pluck('salida', 'empleado_id')
            ->filter(fn($salida, $id) => Carbon::parse($salida)->lessThan($diaPago)
                && !(!empty($ingresos[$id]) && Carbon::parse($ingresos[$id])->greaterThan(Carbon::parse($salida))));

        // Sucursales cuya propina se lleva en la cuenta de Aeropuerto 2 (Aeropuerto 2 y Malcriadas)
        $ae2 = array_filter(array_map('intval', explode(',', (string) ($this->cta['sucursales_propinas_ae2'] ?? ''))));
        $personas = []; $enLiq = 0;
        foreach ($det as $d) {
            $m = round((float) $d->monto, 2);
            if ($m <= 0) continue;
            if (isset($retirados[$d->empleado_id])) { $enLiq += $m; continue; }
            $personas[$d->empleado_id] = true;
            $this->add(in_array((int) $d->sucursal_id, $ae2, true) ? 'pagar_propinas_ae2' : 'pagar_propinas', 'D', $m);
            $this->add('pagar_salarios', 'H', $m, null, 'Propinas por pagar (líquido)');
        }
        if ($enLiq > 0) $this->adv['liq'] = 'Quedan fuera $' . number_format($enLiq, 2) . ' de propinas de personas retiradas: se pagan en su liquidación.';
        if (!$ae2) $this->adv['ae2'] = 'Falta indicar las sucursales de la cuenta de propinas de Aeropuerto 2 (Configuración contable).';

        $qn = $q === 1 ? '1a' : '2a';
        return $this->resultado(
            sprintf('PRO%04d%02dQ%d', $anio, $mes, $q),
            $diaPago->format('d/m/Y'),
            "Planilla de propinas {$qn} quincena de " . self::MESES[$mes] . " $anio",
            count($personas),
            ['tipo' => 'propinas', 'anio' => $anio, 'mes' => $mes, 'quincena' => $q, 'estado' => $det->pluck('estado')->unique()->implode(', ')],
        );
    }

    // ─── Aguinaldo ──────────────────────────────────────────────────────────────

    public function aguinaldo(int $id): array
    {
        $this->iniciar();
        $rr = DB::connection('rrhh');
        $pl = $rr->table('planilla_aguinaldo')->where('id', $id)->first();
        abort_if(!$pl, 404, 'Planilla de aguinaldo no encontrada.');
        if ($pl->estado !== 'cerrada') $this->adv['estado'] = 'La planilla de aguinaldo todavía no está cerrada: la partida puede cambiar.';

        $lineas = $rr->table('planilla_aguinaldo_lineas')->where('planilla_aguinaldo_id', $id)
            ->where(fn($w) => $w->whereNull('estado')->orWhere('estado', '!=', 'excluido'))->get();
        $empIds = $lineas->pluck('empleado_id')->unique()->values()->all();
        $cecos  = $this->cecos($empIds);
        // Sub-centros de costo cuyo aguinaldo es costo de producción y no gasto
        $costo  = array_filter(array_map('trim', explode(',', (string) ($this->cta['subcecos_costo_produccion'] ?? ''))));
        $sinCeco = 0;
        // Procuraduría (PGR): 30% retenido del aguinaldo, a la cuenta del acreedor PGR
        $pgrAcr = DB::connection('pgsql')->table('acreedores')->where('nombre', 'ilike', '%procuradur%')->first(['id', 'nombre']);
        $pgrCfg = $pgrAcr ? $rr->table('contab_cuenta_acreedor')->where('acreedor_id', $pgrAcr->id)->first() : null;
        $pgrCta = $pgrCfg->cuenta ?? null;
        foreach ($lineas as $l) {
            $pgr = (float) ($l->descuento_procuraduria ?? 0);
            if ($pgr > 0) {
                if (!$pgrCta) $this->adv['pgr'] = 'La Procuraduría no tiene cuenta contable (Configuración contable → acreedores).';
                $this->cta['ret_procuraduria'] = $pgrCta ?: null;
                $this->add('ret_procuraduria', 'H', $pgr, null, $pgrAcr->nombre ?? 'Procuraduría');
            }
            $ceco = $cecos[$l->empleado_id] ?? null;
            if (!$ceco) $sinCeco++;
            $esCosto = $ceco && in_array((string) $ceco->subceco, $costo, true);
            $this->add($esCosto ? 'costo_aguinaldo' : 'gasto_aguinaldo', 'D', (float) $l->aguinaldo_bruto, $ceco);
            $this->add('ret_renta', 'H', (float) $l->isr_aguinaldo);
            $this->add('pagar_aguinaldo', 'H', (float) $l->aguinaldo_neto, null, 'Aguinaldos por pagar (líquido)');
        }
        if ($sinCeco) $this->adv['ceco'] = "$sinCeco empleado(s) sin centro de costo: su departamento no tiene código de BRILO asignado.";

        $fecha = $pl->fecha_pago ? Carbon::parse($pl->fecha_pago) : Carbon::create((int) $pl->anio, 12, 12);
        return $this->resultado(
            sprintf('AGU%04d', $pl->anio),
            $fecha->format('d/m/Y'),
            "Planilla de aguinaldos {$pl->anio}",
            $lineas->count(),
            ['tipo' => 'aguinaldo', 'id' => $pl->id, 'anio' => (int) $pl->anio, 'estado' => $pl->estado],
        );
    }
}
