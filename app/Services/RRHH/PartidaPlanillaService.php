<?php

namespace App\Services\RRHH;

use Illuminate\Support\Facades\DB;

/**
 * Partida contable de una planilla quincenal de salarios, resumida por cuenta y centro de costo,
 * en el formato "Importación de múltiples partidas contables" de BRILO.
 *
 *  DEBE  (gasto, por centro de costo del departamento): sueldos/asuetos, bonificaciones, horas extra y
 *        nocturnidad, vacaciones, comisiones, indemnización (otros ingresos), cuotas patronales.
 *  HABER: ISSS/AFP/IPSFA del empleado, renta, órdenes de descuento por acreedor, cuotas patronales por
 *        pagar, liquidaciones por pagar y sueldos por pagar (neto).
 */
class PartidaPlanillaService
{
    public function generar(int $planillaId): array
    {
        $rr = DB::connection('rrhh');
        $pl = $rr->table('planillas')->where('id', $planillaId)->first();
        abort_if(!$pl, 404, 'Planilla no encontrada.');
        abort_unless(in_array($pl->estado, ['aprobada', 'pagada', 'cerrada'], true), 422,
            'La partida contable se genera cuando la planilla está aprobada (ya no se puede modificar).');

        $cta  = $rr->table('contab_cuentas')->pluck('cuenta', 'clave');
        $adv  = [];

        $lineas = $rr->table('planilla_lineas')->where('planilla_id', $planillaId)->where('estado', 'activo')->get();
        $empIds = $lineas->pluck('empleado_id')->unique()->values()->all();

        $deptoEmp = DB::connection('pgsql')->table('empleados')->whereIn('id', $empIds)->pluck('departamento_id', 'id');
        $cecos    = $rr->table('contab_ceco_departamento')->get()->keyBy('departamento_id');
        $afpEnt   = $rr->table('expediente_documentos')->whereIn('empleado_id', $empIds)->where('tipo', 'afp')
            ->pluck('entidad_emisora', 'empleado_id');

        // Órdenes de descuento por acreedor (movimientos de la planilla)
        $ordenes = $rr->table('planilla_movimientos')->where('planilla_id', $planillaId)
            ->where('tipo', 'orden_descuento')->where('estado', 'activo')
            ->get(['empleado_id', 'referencia_id', 'monto']);
        $ctaAcr  = $rr->table('contab_cuenta_acreedor')->get()->keyBy('acreedor_id');
        $acrIds  = $ordenes->pluck('referencia_id')->filter()->unique()->values()->all();
        $acrNom  = $acrIds ? DB::connection('pgsql')->table('acreedores')->whereIn('id', $acrIds)->pluck('nombre', 'id') : collect();

        $mov = [];   // key => [cuenta, debe, haber, ceco, subceco, desc]
        $add = function (string $clave, string $lado, float $monto, ?object $ceco = null, ?string $cuenta = null, ?string $desc = null, ?string $aux = null) use (&$mov, $cta, &$adv) {
            $monto = round($monto, 2);
            if (abs($monto) < 0.005) return;
            $c = $cuenta ?? ($cta[$clave] ?? null);
            if (!$c) { $adv["cta:$clave"] = "Falta la cuenta contable para \"$clave\"."; $c = 'SIN-CUENTA'; }
            $cc = $ceco->ceco ?? '';
            $sc = $ceco->subceco ?? '';
            $k  = "$lado|$c|$cc|$sc|" . ($aux ?? '') . '|' . ($desc ?? $clave);
            $mov[$k] ??= ['cuenta' => $c, 'clave' => $clave, 'debe' => 0.0, 'haber' => 0.0, 'ceco' => $cc, 'subceco' => $sc, 'desc' => $desc, 'auxiliar' => $aux];
            $mov[$k][$lado === 'D' ? 'debe' : 'haber'] += $monto;
        };

        $sinCeco = 0;
        $afpSufijo = function (int $eid) use ($afpEnt) {
            $e = strtoupper((string) ($afpEnt[$eid] ?? ''));
            if (str_contains($e, 'IPSFA')) return 'ipsfa';
            if (str_contains($e, 'CONF')) return 'confia';
            return 'crecer';
        };
        $sinAfp = 0;

        foreach ($lineas as $l) {
            $eid  = (int) $l->empleado_id;
            $ceco = $cecos[$deptoEmp[$eid] ?? 0] ?? null;
            if (!$ceco || !$ceco->ceco) $sinCeco++;

            $sueldo = (float) $l->salario_proporcional + (float) ($l->salario_asueto ?? 0);
            $add('gasto_salarios',       'D', $sueldo, $ceco);
            $add('gasto_bonificaciones', 'D', (float) $l->bonificaciones, $ceco);
            $add('gasto_horas_extras',   'D', (float) ($l->monto_horas_extras ?? 0) + (float) ($l->monto_nocturnidades ?? 0), $ceco);
            $add('gasto_vacaciones',     'D', (float) ($l->vacaciones ?? 0), $ceco);
            $add('gasto_comisiones',     'D', (float) ($l->comisiones ?? 0), $ceco);
            $otrosIng = (float) ($l->otros_ingresos ?? 0);
            $add('gasto_indemnizacion',  'D', $otrosIng, $ceco);

            $afp = $afpSufijo($eid);
            if ((float) $l->afp_empleado > 0 && !isset($afpEnt[$eid])) $sinAfp++;

            // Cuotas patronales: gasto (debe) y por pagar (haber)
            $add('gasto_pat_isss',   'D', (float) $l->isss_patronal, $ceco);
            $add("gasto_pat_$afp",   'D', (float) $l->afp_patronal, $ceco);
            $add('gasto_pat_incaf',  'D', (float) $l->insaforp_patronal, $ceco);
            $add('pat_isss',  'H', (float) $l->isss_patronal);
            $add("pat_$afp",  'H', (float) $l->afp_patronal);
            $add('pat_incaf', 'H', (float) $l->insaforp_patronal);

            // Retenciones al empleado
            $add('ret_isss',  'H', (float) $l->isss_empleado);
            $add("ret_$afp",  'H', (float) $l->afp_empleado);
            $add('ret_renta', 'H', (float) $l->renta);

            // Órdenes de descuento por acreedor; lo no identificado va a anticipos/préstamos a empleados
            $ordEmp = $ordenes->where('empleado_id', $eid);
            $sumOrd = 0.0;
            foreach ($ordEmp as $o) {
                $aid = (int) $o->referencia_id;
                $cfg = $ctaAcr[$aid] ?? null;
                $nom = $acrNom[$aid] ?? 'Acreedor';
                if (!$cfg || !$cfg->cuenta) $adv["acr:$aid"] = "El acreedor \"$nom\" no tiene cuenta contable; se usó la de anticipos/préstamos a empleados.";
                // Auxiliar de BRILO del acreedor dentro de su cuenta (p. ej. cada banco en 21090403)
                $aux = trim((string) ($cfg->auxiliar ?? '')) ?: null;
                if ($cfg && $cfg->cuenta && !$aux && str_starts_with((string) $cfg->cuenta, '21090403')) $adv["aux:$aid"] = "El acreedor \"$nom\" no tiene código de auxiliar de BRILO.";
                $add('ret_acreedor', 'H', abs((float) $o->monto), null, $cfg->cuenta ?? ($cta['ret_otros_desc'] ?? null), $nom, $aux);
                $sumOrd += abs((float) $o->monto);
            }
            $resto = round((float) $l->otros_descuentos - $sumOrd, 2);
            if ($resto > 0) $add('ret_otros_desc', 'H', $resto);

            // Neto: la parte exenta de la liquidación va a compensaciones por pagar; el resto a sueldos por pagar
            $neto = (float) $l->salario_neto;
            $liq  = min($otrosIng, max(0, $neto));
            $add('pagar_indemnizacion', 'H', $liq);
            $add('pagar_salarios',      'H', $neto - $liq);
        }

        if ($sinCeco) $adv['ceco'] = "$sinCeco empleado(s) sin centro de costo: su departamento no tiene código de BRILO asignado.";
        if ($sinAfp)  $adv['afp']  = "$sinAfp empleado(s) con AFP sin institución en el expediente; se tomaron como AFP Crecer.";

        $filas = array_values($mov);
        usort($filas, fn($a, $b) => [$a['haber'] > 0, $a['cuenta'], $a['ceco']] <=> [$b['haber'] > 0, $b['cuenta'], $b['ceco']]);
        foreach ($filas as &$f) { $f['debe'] = round($f['debe'], 2); $f['haber'] = round($f['haber'], 2); }
        unset($f);

        $debe  = round(array_sum(array_column($filas, 'debe')), 2);
        $haber = round(array_sum(array_column($filas, 'haber')), 2);
        $dif   = round($debe - $haber, 2);
        if (abs($dif) >= 0.01) {
            $adv['cuadre'] = 'La partida no cuadra por $' . number_format($dif, 2) . '. Revisa líneas con descuentos o ingresos fuera de lo normal.';
        }

        $meses = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
        $q     = $pl->quincena == 1 ? '1a' : '2a';
        if (!($cta['tipo_partida'] ?? null)) $adv['tipo'] = 'Falta el código de tipo de partida de BRILO (Configuración contable).';

        return [
            'planilla' => ['id' => $pl->id, 'anio' => $pl->anio, 'mes' => $pl->mes, 'quincena' => $pl->quincena, 'estado' => $pl->estado],
            'numero'      => sprintf('PLA%04d%02dQ%d', $pl->anio, $pl->mes, $pl->quincena),
            'tipo'        => $cta['tipo_partida'] ?? '',
            'fecha'       => \Carbon\Carbon::parse($pl->fecha_fin)->format('d/m/Y'),
            'descripcion' => "Planilla de salarios {$q} quincena de {$meses[$pl->mes]} {$pl->anio}",
            'filas'       => $filas,
            'total_debe'  => $debe,
            'total_haber' => $haber,
            'diferencia'  => $dif,
            'empleados'   => count($empIds),
            'advertencias'=> array_values($adv),
        ];
    }

    /** CSV para "Importación de múltiples partidas contables" de BRILO (coma, con encabezado, ANSI). */
    public function csv(array $p): string
    {
        $head = ['Número Partida', 'Código Tipo Partida', 'Fecha Partida', 'Descripción Partida', 'Bloqueada?',
                 'Cuenta Contable Asiento', 'Descripción Asiento', 'Monto Debe', 'Monto Haber', 'Código Centro de Costo',
                 'Código Sub-Centro de Costo', 'Referencia', 'Fecha Documento', 'Tipo Documento', 'Número Documento'];
        $out = fopen('php://temp', 'r+');
        fputcsv($out, $head);
        foreach ($p['filas'] as $f) {
            fputcsv($out, [
                $p['numero'], $p['tipo'], $p['fecha'], $p['descripcion'], 'No',
                $f['cuenta'], ($f['desc'] ?: $p['descripcion']) . (!empty($f['auxiliar']) ? " (aux. {$f['auxiliar']})" : ''),
                number_format($f['debe'], 2, '.', ''), number_format($f['haber'], 2, '.', ''),
                $f['ceco'], $f['subceco'], $p['numero'], '', '', '',
            ]);
        }
        rewind($out);
        $csv = str_replace("\n", "\r\n", stream_get_contents($out));
        return mb_convert_encoding($csv, 'Windows-1252', 'UTF-8');
    }
}
