<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Corrección puntual de datos (no cambia fórmulas): honorarios 1Q diciembre 2026, ya cerrada.
 * Las horas de 5 personas se dejan como la planilla definitiva de BRILO
 * (solo horas nocturnas, sin extra diurnas). Los montos se calculan igual que el portal:
 * tarifa hora = salario / 30 / 8; nocturna = tarifa × 0.25; renta 10 %.
 */
return new class extends Migration
{
    private const HORAS = [ // código => [ext. diurnas, nocturnas, feriadas]
        '2725' => [0, 10, 0],
        '2729' => [0, 10, 0],
        '2733' => [0, 40, 0],
        '2735' => [0, 6, 0],
        '2739' => [0, 29, 0],
    ];

    public function up(): void
    {
        if (!Schema::connection('rrhh')->hasTable('planilla_sp_lineas')) return;
        $rr = DB::connection('rrhh');
        $planillaId = $rr->table('planillas_sp')->where('anio', 2026)->where('mes', 12)->where('quincena', 1)->value('id');
        if (!$planillaId) return;

        $ids = DB::connection('pgsql')->table('empleados')->whereIn('codigo', array_keys(self::HORAS))->pluck('id', 'codigo');
        foreach (self::HORAS as $cod => [$ext, $noc, $fer]) {
            $empId = $ids[$cod] ?? null;
            if (!$empId) continue;
            $l = $rr->table('planilla_sp_lineas')->where('planilla_sp_id', $planillaId)->where('empleado_id', $empId)->first();
            if (!$l) continue;

            $th   = (float) $l->salario_base / 30.0 / 8.0;
            $mExt = round($th * 2.00 * $ext, 2);
            $mNoc = round($th * 0.25 * $noc, 2);
            $mFer = round($th * 1.00 * $fer, 2);
            $tot  = round((float) $l->monto_honorario + $mExt + $mNoc + $mFer, 2);
            $isr  = round($tot * 0.10, 2);

            $rr->table('planilla_sp_lineas')->where('id', $l->id)->update([
                'hrs_ext_diurnas' => $ext, 'hrs_nocturnas' => $noc, 'hrs_feriadas' => $fer,
                'monto_hrs_ext'   => $mExt, 'monto_hrs_noc' => $mNoc, 'monto_hrs_fer' => $mFer,
                'total_ingresos'  => $tot, 'retencion_isr' => $isr, 'liquido' => round($tot - $isr, 2),
                'notas'           => trim(($l->notas ? $l->notas . ' | ' : '') . 'Horas ajustadas a BRILO definitiva 1Q Dic'),
                'updated_at'      => now(),
            ]);
        }
    }

    public function down(): void {}
};
