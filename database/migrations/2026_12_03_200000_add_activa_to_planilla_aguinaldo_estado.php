<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'rrhh';

    public function up(): void
    {
        // PostgreSQL: drop el check constraint del enum y recrear con 'activa' incluida
        DB::connection('rrhh')->statement(
            "ALTER TABLE planilla_aguinaldo DROP CONSTRAINT IF EXISTS planilla_aguinaldo_estado_check"
        );
        DB::connection('rrhh')->statement(
            "ALTER TABLE planilla_aguinaldo ADD CONSTRAINT planilla_aguinaldo_estado_check
             CHECK (estado IN ('borrador', 'activa', 'cerrada'))"
        );

        // Migrar registros existentes 'borrador' → 'activa'
        DB::connection('rrhh')
            ->table('planilla_aguinaldo')
            ->where('estado', 'borrador')
            ->update(['estado' => 'activa']);
    }

    public function down(): void
    {
        DB::connection('rrhh')->statement(
            "ALTER TABLE planilla_aguinaldo DROP CONSTRAINT IF EXISTS planilla_aguinaldo_estado_check"
        );
        DB::connection('rrhh')->statement(
            "ALTER TABLE planilla_aguinaldo ADD CONSTRAINT planilla_aguinaldo_estado_check
             CHECK (estado IN ('borrador', 'cerrada'))"
        );
        DB::connection('rrhh')
            ->table('planilla_aguinaldo')
            ->where('estado', 'activa')
            ->update(['estado' => 'borrador']);
    }
};
