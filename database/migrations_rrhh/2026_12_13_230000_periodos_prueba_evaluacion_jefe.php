<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Evaluación de período de prueba llenada por el gerente / jefe (desde Mi Equipo).
 * RRHH solo realiza la contratación definitiva con base en ella.
 */
return new class extends Migration
{
    protected $connection = 'rrhh';

    public function up(): void
    {
        if (Schema::connection('rrhh')->hasColumn('periodos_prueba', 'jefe_recomendacion')) return;
        Schema::connection('rrhh')->table('periodos_prueba', function (Blueprint $t) {
            $t->string('jefe_recomendacion', 20)->nullable();   // contratar | no_contratar
            $t->json('jefe_respuestas')->nullable();
            $t->decimal('jefe_puntaje', 4, 1)->nullable();
            $t->text('jefe_comentarios')->nullable();
            $t->unsignedBigInteger('jefe_evaluado_por_id')->nullable();
            $t->string('jefe_evaluado_por', 150)->nullable();
            $t->timestamp('jefe_evaluado_en')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection('rrhh')->table('periodos_prueba', function (Blueprint $t) {
            $t->dropColumn(['jefe_recomendacion', 'jefe_respuestas', 'jefe_puntaje', 'jefe_comentarios',
                'jefe_evaluado_por_id', 'jefe_evaluado_por', 'jefe_evaluado_en']);
        });
    }
};
