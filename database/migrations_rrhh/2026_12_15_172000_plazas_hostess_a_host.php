<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** RRHH 15/12/2026: "Hostess" es el mismo puesto que Host. */
return new class extends Migration
{
    public function up(): void
    {
        DB::connection('pgsql')->table('plazas as p')
            ->whereRaw("lower(trim(p.puesto)) = 'hostess'")
            ->whereIn('p.cargo_id', DB::connection('pgsql')->table('cargos')->whereRaw("lower(nombre) = 'host'")->pluck('id'))
            ->update(['puesto' => 'Host', 'updated_at' => now()]);
    }

    public function down(): void {}
};
