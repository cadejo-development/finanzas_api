<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fecha desde la que el empleado entra a la planilla de salarios, fijada por RRHH.
 * Tiene prioridad sobre la regla del período de prueba (estado / fecha_fin_estimada).
 */
return new class extends Migration
{
    protected $connection = 'rrhh';

    public function up(): void
    {
        if (Schema::connection('rrhh')->hasColumn('periodos_prueba', 'fecha_inicio_salarios')) return;
        Schema::connection('rrhh')->table('periodos_prueba', function (Blueprint $t) {
            $t->date('fecha_inicio_salarios')->nullable();
            $t->string('inicio_salarios_por', 150)->nullable();
            $t->string('inicio_salarios_nota', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection('rrhh')->table('periodos_prueba', function (Blueprint $t) {
            $t->dropColumn(['fecha_inicio_salarios', 'inicio_salarios_por', 'inicio_salarios_nota']);
        });
    }
};
