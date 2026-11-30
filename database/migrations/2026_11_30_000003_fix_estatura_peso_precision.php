<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'rrhh';

    public function up(): void
    {
        // Brilo almacena estatura en cm (150, 165, etc.) y peso en lbs o kg con valores > 99
        // decimal(4,2) solo cubre hasta 99.99 → usar decimal(6,2)
        DB::connection('rrhh')->statement(
            'ALTER TABLE expediente_datos_personales ALTER COLUMN estatura_mts TYPE NUMERIC(6,2)'
        );
        DB::connection('rrhh')->statement(
            'ALTER TABLE expediente_datos_personales ALTER COLUMN peso_lbs TYPE NUMERIC(6,2)'
        );
    }

    public function down(): void
    {
        DB::connection('rrhh')->statement(
            'ALTER TABLE expediente_datos_personales ALTER COLUMN estatura_mts TYPE NUMERIC(4,2)'
        );
        DB::connection('rrhh')->statement(
            'ALTER TABLE expediente_datos_personales ALTER COLUMN peso_lbs TYPE NUMERIC(4,2)'
        );
    }
};
