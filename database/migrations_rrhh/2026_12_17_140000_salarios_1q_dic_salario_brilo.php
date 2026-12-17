<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Corrección puntual de datos (no cambia fórmulas ni el expediente): salarios 1Q diciembre 2026 (planilla 12).
 * Solo en esta planilla, 3 líneas quedan con el salario base y los montos de la planilla definitiva de BRILO.
 * El salario del expediente de cada persona NO se cambia.
 */
return new class extends Migration
{
    private const NOTA = 'Salario y montos según BRILO definitiva 1Q Dic (solo esta planilla)';

    // código => valores de BRILO
    private const L = [
        '1730' => ['salario_base' => 500, 'salario_proporcional' => 250, 'vacaciones' => 75, 'monto_nocturnidades' => 22.40,
                   'isss_empleado' => 10.42, 'afp_empleado' => 25.19, 'renta' => 12.51, 'otros_descuentos' => 36.39,
                   'isss_patronal' => 26.05, 'afp_patronal' => 30.40, 'insaforp_patronal' => 3.47, 'neto' => 262.89],
        '2114' => ['salario_base' => 425, 'salario_proporcional' => 212.5, 'vacaciones' => 0, 'monto_nocturnidades' => 10.18,
                   'isss_empleado' => 6.68, 'afp_empleado' => 16.14, 'renta' => 0, 'otros_descuentos' => 0,
                   'isss_patronal' => 16.70, 'afp_patronal' => 19.48, 'insaforp_patronal' => 2.23, 'neto' => 199.86],
        '2649' => ['salario_base' => 425, 'salario_proporcional' => 212.5, 'vacaciones' => 0, 'monto_nocturnidades' => 20.36,
                   'isss_empleado' => 6.99, 'afp_empleado' => 16.88, 'renta' => 0, 'otros_descuentos' => 0,
                   'isss_patronal' => 17.46, 'afp_patronal' => 20.38, 'insaforp_patronal' => 2.33, 'neto' => 208.99],
    ];

    public function up(): void
    {
        if (!Schema::connection('rrhh')->hasTable('planilla_lineas')) return;
        $rr = DB::connection('rrhh');
        $pl = $rr->table('planillas')->where('id', 12)->where('anio', 2026)->where('mes', 12)->where('quincena', 1)
            ->where('estado', 'borrador')->first(['id']);
        if (!$pl) return;

        $ids = DB::connection('pgsql')->table('empleados')->whereIn('codigo', array_keys(self::L))->pluck('id', 'codigo');
        foreach (self::L as $cod => $v) {
            $eid = $ids[$cod] ?? null;
            if (!$eid) continue;
            $l = $rr->table('planilla_lineas')->where('planilla_id', $pl->id)->where('empleado_id', $eid)->where('estado', 'activo')->first();
            if (!$l) continue;

            $ingresos = round($v['salario_proporcional'] + $v['vacaciones'] + $v['monto_nocturnidades']
                + (float) ($l->monto_horas_extras ?? 0) + (float) ($l->salario_asueto ?? 0)
                + (float) ($l->bonificaciones ?? 0) + (float) ($l->comisiones ?? 0), 2);
            $desc   = round($v['isss_empleado'] + $v['afp_empleado'] + $v['renta'] + $v['otros_descuentos'], 2);
            $pat    = round($v['isss_patronal'] + $v['afp_patronal'] + $v['insaforp_patronal'], 2);
            $otrosI = (float) ($l->otros_ingresos ?? 0);

            $rr->table('planilla_lineas')->where('id', $l->id)->update([
                'salario_base'              => $v['salario_base'],
                'salario_proporcional'      => $v['salario_proporcional'],
                'vacaciones'                => $v['vacaciones'],
                'monto_nocturnidades'       => $v['monto_nocturnidades'],
                'isss_empleado'             => $v['isss_empleado'],
                'afp_empleado'              => $v['afp_empleado'],
                'renta'                     => $v['renta'],
                'otros_descuentos'          => $v['otros_descuentos'],
                'total_descuentos_empleado' => $desc,
                'salario_neto'              => round($ingresos + $otrosI - $desc, 2),
                'isss_patronal'             => $v['isss_patronal'],
                'afp_patronal'              => $v['afp_patronal'],
                'insaforp_patronal'         => $v['insaforp_patronal'],
                'total_patronal'            => $pat,
                'costo_total'               => round($ingresos + $otrosI + $pat, 2),
                'notas'                     => trim(($l->notas ? $l->notas . ' | ' : '') . self::NOTA),
                'updated_at'                => now(),
            ]);

            // Movimientos de la línea con los mismos montos (nocturnidad y vacación)
            $rr->table('planilla_movimientos')->where('planilla_id', $pl->id)->where('empleado_id', $eid)
                ->where('tipo', 'nocturnidad')->where('estado', 'activo')
                ->update(['monto' => $v['monto_nocturnidades'], 'updated_at' => now()]);
            if ($v['vacaciones'] > 0) {
                $rr->table('planilla_movimientos')->where('planilla_id', $pl->id)->where('empleado_id', $eid)
                    ->where('tipo', 'pago_vacaciones')->where('estado', 'activo')
                    ->update(['monto' => $v['vacaciones'], 'updated_at' => now()]);
            }
        }

        // Totales de la planilla
        $tot = $rr->table('planilla_lineas')->where('planilla_id', $pl->id)->where('estado', 'activo')
            ->selectRaw('SUM(salario_proporcional) s, SUM(total_descuentos_empleado) d, SUM(total_patronal) p, SUM(salario_neto) n')->first();
        $rr->table('planillas')->where('id', $pl->id)->update([
            'total_salarios'   => round((float) $tot->s, 2),
            'total_descuentos' => round((float) $tot->d, 2),
            'total_patronal'   => round((float) $tot->p, 2),
            'total_neto'       => round((float) $tot->n, 2),
            'updated_at'       => now(),
        ]);
    }

    public function down(): void {}
};
