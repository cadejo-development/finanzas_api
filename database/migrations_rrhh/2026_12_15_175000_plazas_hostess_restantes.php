<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Plazas que venían del puesto Hostess (ya fusionado en Host) y conservan el texto "Hostess". */
return new class extends Migration
{
    public function up(): void
    {
        DB::connection('pgsql')->table('plazas')
            ->whereRaw("lower(trim(puesto)) = 'hostess'")
            ->whereIn('cargo_id', DB::connection('pgsql')->table('cargos')->whereRaw("lower(nombre) = 'host'")->pluck('id'))
            ->update(['puesto' => 'Host', 'updated_at' => now()]);
    }

    public function down(): void {}
};
