<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accesos al portal programados para nuevos colaboradores:
 *  - condicion 'se_presento': con período de prueba o temporal → al confirmar que se presentó.
 *  - condicion 'fecha':       directo a planilla → el día de ingreso.
 */
return new class extends Migration
{
    protected $connection = 'rrhh';

    public function up(): void
    {
        if (Schema::connection('rrhh')->hasTable('accesos_pendientes')) return;
        Schema::connection('rrhh')->create('accesos_pendientes', function (Blueprint $t) {
            $t->id();
            $t->bigInteger('empleado_id')->index();
            $t->string('condicion', 20);           // se_presento | fecha
            $t->date('fecha')->nullable();         // para condicion = fecha
            $t->string('estado', 20)->default('pendiente'); // pendiente | creado | cancelado
            $t->timestamp('procesado_en')->nullable();
            $t->string('aud_usuario', 150)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection('rrhh')->dropIfExists('accesos_pendientes');
    }
};
