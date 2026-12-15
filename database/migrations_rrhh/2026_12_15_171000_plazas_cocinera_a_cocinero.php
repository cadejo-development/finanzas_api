<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** RRHH 15/12/2026: "Cocinera" es el mismo puesto que Cocinero. */
return new class extends Migration
{
    public function up(): void
    {
        DB::connection('pgsql')->table('plazas as p')
            ->whereRaw("lower(trim(p.puesto)) = 'cocinera'")
            ->whereIn('p.cargo_id', DB::connection('pgsql')->table('cargos')->whereRaw("lower(nombre) = 'cocinero'")->pluck('id'))
            ->update(['puesto' => 'Cocinero', 'updated_at' => now()]);
    }

    public function down(): void {}
};
