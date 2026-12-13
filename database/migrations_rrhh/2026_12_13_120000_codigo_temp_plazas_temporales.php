<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Plazas temporales existentes: marcar tipo_plaza = temporal si tienen fecha de fin
 * y anteponer "TEMP-" al código para contarlas por año.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::connection('pgsql')->table('plazas')
            ->whereNotNull('fecha_fin')
            ->where(fn ($q) => $q->whereNull('tipo_plaza')->orWhere('tipo_plaza', '!=', 'temporal'))
            ->update(['tipo_plaza' => 'temporal', 'updated_at' => now()]);

        DB::connection('pgsql')->table('plazas')
            ->where('tipo_plaza', 'temporal')
            ->whereNotNull('codigo')->where('codigo', '!=', '')
            ->where('codigo', 'not like', 'TEMP-%')
            ->whereRaw('LENGTH(codigo) <= 25')
            ->update(['codigo' => DB::raw("'TEMP-' || codigo"), 'aud_usuario' => 'migracion:codigo-temp', 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::connection('pgsql')->table('plazas')
            ->where('aud_usuario', 'migracion:codigo-temp')
            ->where('codigo', 'like', 'TEMP-%')
            ->update(['codigo' => DB::raw('SUBSTRING(codigo FROM 6)')]);
    }
};
