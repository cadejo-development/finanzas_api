<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Beneficiarios: personas asociadas a un empleado (titular) que necesitan un
 * código en BRILO para tener descuento, pero que NO son empleados.
 * Comparten el correlativo de códigos con empleados (BRILO solo es incremental).
 */
return new class extends Migration
{
    protected $connection = 'rrhh';

    public function up(): void
    {
        if (!Schema::connection('rrhh')->hasTable('beneficiarios')) {
            Schema::connection('rrhh')->create('beneficiarios', function (Blueprint $table) {
                $table->id();
                $table->string('codigo', 20)->unique();
                $table->string('nombres', 150);
                $table->string('apellidos', 150)->nullable();
                $table->string('parentesco', 60)->nullable();
                $table->unsignedBigInteger('empleado_titular_id');
                $table->string('estado', 20)->default('activo'); // activo | inactivo
                $table->date('fecha_alta');
                $table->date('fecha_baja')->nullable();
                $table->string('motivo_baja', 150)->nullable();
                $table->unsignedBigInteger('empleado_origen_id')->nullable(); // registro de empleado que se reclasificó
                $table->string('origen', 20)->default('nuevo');               // nuevo | reclasificado
                $table->text('notas')->nullable();
                $table->string('registrado_por', 150)->nullable();
                $table->string('baja_por', 150)->nullable();
                $table->timestamps();
                $table->index(['empleado_titular_id', 'estado']);
                $table->index('estado');
            });
        }

        foreach (['pgsql', 'rrhh'] as $cx) {
            if (Schema::connection($cx)->hasTable('empleados')
                && !Schema::connection($cx)->hasColumn('empleados', 'es_beneficiario')) {
                Schema::connection($cx)->table('empleados', function (Blueprint $table) {
                    $table->boolean('es_beneficiario')->default(false);
                });
            }
        }
    }

    public function down(): void
    {
        Schema::connection('rrhh')->dropIfExists('beneficiarios');
        foreach (['pgsql', 'rrhh'] as $cx) {
            if (Schema::connection($cx)->hasColumn('empleados', 'es_beneficiario')) {
                Schema::connection($cx)->table('empleados', fn (Blueprint $t) => $t->dropColumn('es_beneficiario'));
            }
        }
    }
};
