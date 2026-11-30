<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'rrhh';

    public function up(): void
    {
        Schema::connection('rrhh')->table('expediente_datos_personales', function (Blueprint $table) {
            $table->string('nombre_padre', 150)->nullable()->after('domicilio');
            $table->string('nombre_madre', 150)->nullable()->after('nombre_padre');
            $table->string('nombre_conyuge', 150)->nullable()->after('nombre_madre');
            $table->decimal('estatura_mts', 4, 2)->nullable()->after('nombre_conyuge');
            $table->decimal('peso_lbs', 5, 1)->nullable()->after('estatura_mts');
            $table->text('senales_especiales')->nullable()->after('peso_lbs');
            $table->boolean('es_discapacitado')->nullable()->after('senales_especiales');
            $table->string('tipo_discapacidad', 150)->nullable()->after('es_discapacitado');
            $table->string('num_seguro_vida', 50)->nullable()->after('tipo_discapacidad');
            $table->string('num_ansp', 50)->nullable()->after('num_seguro_vida');
            $table->date('fecha_titulo_ansp')->nullable()->after('num_ansp');
            $table->string('nivel_academico', 60)->nullable()->after('fecha_titulo_ansp');
        });
    }

    public function down(): void
    {
        Schema::connection('rrhh')->table('expediente_datos_personales', function (Blueprint $table) {
            $table->dropColumn([
                'nombre_padre', 'nombre_madre', 'nombre_conyuge',
                'estatura_mts', 'peso_lbs', 'senales_especiales',
                'es_discapacitado', 'tipo_discapacidad',
                'num_seguro_vida', 'num_ansp', 'fecha_titulo_ansp',
                'nivel_academico',
            ]);
        });
    }
};
