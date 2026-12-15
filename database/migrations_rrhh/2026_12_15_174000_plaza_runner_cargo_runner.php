<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** RRHH 15/12/2026: Runner y Mesero son puestos distintos. La plaza escrita "Runner" pasa al puesto Runner. */
return new class extends Migration
{
    public function up(): void
    {
        $pg = DB::connection('pgsql');
        $runner = $pg->table('cargos')->whereRaw("lower(trim(nombre)) = 'runner'")->orderByDesc('activo')->orderBy('id')->value('id');
        if (!$runner) return;
        $plazas = $pg->table('plazas')->whereRaw("lower(trim(puesto)) = 'runner'")->where('cargo_id', '<>', $runner)->pluck('id');
        foreach ($plazas as $pid) {
            $pg->table('plazas')->where('id', $pid)->update(['cargo_id' => $runner, 'puesto' => 'Runner', 'updated_at' => now()]);
            $emps = $pg->table('empleados')->where('plaza_id', $pid)->where('activo', true)->pluck('id');
            foreach ($emps as $eid) {
                $pg->table('empleados')->where('id', $eid)->update(['cargo_id' => $runner, 'updated_at' => now()]);
                try { DB::connection('rrhh')->table('empleados')->where('id', $eid)->update(['cargo_id' => $runner, 'updated_at' => now()]); } catch (\Throwable) {}
            }
        }
    }

    public function down(): void {}
};
