<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Corrección puntual de datos (no cambia fórmulas): salarios 1Q diciembre 2026 (planilla 12).
 * En 11 personas BRILO redondeó la renta 1 centavo arriba. Solo en esta planilla se iguala
 * la renta a la de BRILO (+0.01) y el líquido baja 0.01.
 */
return new class extends Migration
{
    private const COD = ['2121', '2487', '2574', '2228', '2563', '2449', '2264', '2118', '1824', '2066', '1010'];

    public function up(): void
    {
        if (!Schema::connection('rrhh')->hasTable('planilla_lineas')) return;
        $rr = DB::connection('rrhh');
        $pl = $rr->table('planillas')->where('id', 12)->where('anio', 2026)->where('mes', 12)->where('quincena', 1)
            ->where('estado', 'borrador')->first(['id']);
        if (!$pl) return;

        $nota = 'Renta redondeada como BRILO definitiva 1Q Dic (+0.01)';
        $ids = DB::connection('pgsql')->table('empleados')->whereIn('codigo', self::COD)->pluck('id')->all();
        $lineas = $rr->table('planilla_lineas')->where('planilla_id', $pl->id)->whereIn('empleado_id', $ids)
            ->where('estado', 'activo')->get();
        foreach ($lineas as $l) {
            if (str_contains((string) $l->notas, $nota)) continue;
            $rr->table('planilla_lineas')->where('id', $l->id)->update([
                'renta'                     => round((float) $l->renta + 0.01, 2),
                'total_descuentos_empleado' => round((float) $l->total_descuentos_empleado + 0.01, 2),
                'salario_neto'              => round((float) $l->salario_neto - 0.01, 2),
                'notas'                     => trim(($l->notas ? $l->notas . ' | ' : '') . $nota),
                'updated_at'                => now(),
            ]);
        }

        $tot = $rr->table('planilla_lineas')->where('planilla_id', $pl->id)->where('estado', 'activo')
            ->selectRaw('SUM(total_descuentos_empleado) d, SUM(salario_neto) n')->first();
        $rr->table('planillas')->where('id', $pl->id)->update([
            'total_descuentos' => round((float) $tot->d, 2),
            'total_neto'       => round((float) $tot->n, 2),
            'updated_at'       => now(),
        ]);
    }

    public function down(): void {}
};
