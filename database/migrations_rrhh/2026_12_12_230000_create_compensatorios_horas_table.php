<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'rrhh';

    public function up(): void
    {
        if (Schema::connection('rrhh')->hasTable('compensatorios_horas')) return;
        Schema::connection('rrhh')->create('compensatorios_horas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empleado_id');
            // Quincena (de trabajo) donde se generaron las horas extras
            $table->unsignedInteger('anio');
            $table->unsignedTinyInteger('mes');
            $table->unsignedTinyInteger('quincena');
            $table->date('semana_origen');      // lunes de la semana con más de 44 h
            $table->date('semana_compensa');    // lunes de la semana siguiente (se descuentan de las 44 h)
            $table->decimal('horas', 5, 2);     // 1 hora extra = 1 hora compensatoria
            $table->string('estado', 20)->default('activo'); // activo | anulado
            $table->text('notas')->nullable();
            $table->unsignedBigInteger('registrado_por_id')->nullable();
            $table->string('registrado_por', 150)->nullable();
            $table->unsignedBigInteger('anulado_por_id')->nullable();
            $table->timestamp('anulado_en')->nullable();
            $table->timestamps();
            $table->index(['empleado_id', 'estado']);
            $table->index(['anio', 'mes', 'quincena']);
            $table->index('semana_compensa');
        });
    }

    public function down(): void
    {
        Schema::connection('rrhh')->dropIfExists('compensatorios_horas');
    }
};
