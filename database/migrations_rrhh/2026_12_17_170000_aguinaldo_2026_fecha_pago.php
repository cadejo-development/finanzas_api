<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** El aguinaldo 2026 se pagó el 8 de diciembre (dato de RRHH). */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::connection('rrhh')->hasTable('planilla_aguinaldo')) return;
        DB::connection('rrhh')->table('planilla_aguinaldo')
            ->where('anio', 2026)->where('estado', '!=', 'cerrada')
            ->update(['fecha_pago' => '2026-12-08', 'updated_at' => now()]);
    }

    public function down(): void {}
};
