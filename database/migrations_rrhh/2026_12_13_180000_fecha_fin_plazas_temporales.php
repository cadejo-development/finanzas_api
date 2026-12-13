<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Plazas temporales sin fecha_fin: tomar la fecha_liberacion registrada al crearlas. */
return new class extends Migration
{
    public function up(): void
    {
        DB::connection('pgsql')->table('plazas')
            ->where('tipo_plaza', 'temporal')->whereNull('fecha_fin')->whereNotNull('fecha_liberacion')
            ->update(['fecha_fin' => DB::raw('fecha_liberacion'), 'updated_at' => now()]);
    }

    public function down(): void {}
};
