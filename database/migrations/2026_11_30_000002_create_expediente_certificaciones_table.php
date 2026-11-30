<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'rrhh';

    public function up(): void
    {
        Schema::connection('rrhh')->create('expediente_certificaciones', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('empleado_id')->unique();

            // Constancias médicas / psicológicas
            $table->boolean('constancia_medica')->nullable();
            $table->date('fecha_constancia_medica')->nullable();
            $table->boolean('constancia_psicologica')->nullable();
            $table->date('fecha_constancia_psicologica')->nullable();

            // Pruebas
            $table->boolean('prueba_poligrafo')->nullable();
            $table->boolean('prueba_alcohol')->nullable();
            $table->boolean('capacitado_seg')->nullable();         // capacitado en seguridad (AGNSEG)

            // Antecedentes / policiales
            $table->boolean('fue_policia')->nullable();
            $table->string('num_en_inst_policial', 100)->nullable();
            $table->date('fecha_rep_policia')->nullable();
            $table->boolean('solvencia_policial')->nullable();
            $table->date('fecha_solvencia_policial')->nullable();
            $table->boolean('antecedentes_penales')->nullable();
            $table->date('fecha_antecedentes_penales')->nullable();

            // Estudios
            $table->boolean('certificado_estudio_original')->nullable();

            $table->string('aud_usuario', 150)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection('rrhh')->dropIfExists('expediente_certificaciones');
    }
};
