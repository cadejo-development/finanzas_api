<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * El organigrama se arma con las plazas: a los empleados activos SIN departamento
 * se les asigna el departamento de la plaza que ocupan. Los que tienen un
 * departamento distinto al de su plaza no se tocan: se revisan en la auditoría.
 */
return new class extends Migration
{
    public function up(): void
    {
        $rows = DB::connection('pgsql')->table('empleados as e')
            ->join('plazas as p', 'p.id', '=', 'e.plaza_id')
            ->where('e.activo', true)->whereNull('e.departamento_id')
            ->whereNotNull('p.departamento_id')
            ->get(['e.id', 'p.departamento_id']);
        foreach ($rows as $r) {
            DB::connection('pgsql')->table('empleados')->where('id', $r->id)
                ->update(['departamento_id' => $r->departamento_id, 'updated_at' => now()]);
            try {
                DB::connection('rrhh')->table('empleados')->where('id', $r->id)
                    ->update(['departamento_id' => $r->departamento_id, 'updated_at' => now()]);
            } catch (\Throwable) {}
        }
    }

    public function down(): void {}
};
