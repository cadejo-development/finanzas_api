<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Usa la conexión pgsql (core_db) donde viven empleados
    protected $connection = 'pgsql';

    public function up(): void
    {
        // 1. Agregar estado_contrato a empleados
        //    Valores: activo | inactivo | suspendido
        //    Derivado de activo: si activo=true → activo, si activo=false → inactivo
        Schema::connection('pgsql')->table('empleados', function (Blueprint $table) {
            $table->string('estado_contrato', 20)
                  ->default('activo')
                  ->after('activo');
        });

        // Backfill: empleados inactivos quedan como 'inactivo'
        DB::connection('pgsql')
            ->table('empleados')
            ->where('activo', false)
            ->update(['estado_contrato' => 'inactivo']);

        // 2. Crear tabla suspensiones_empleado
        Schema::connection('pgsql')->create('suspensiones_empleado', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empleado_id');
            $table->date('fecha_inicio');
            $table->date('fecha_fin');
            $table->string('motivo', 500)->nullable();
            $table->string('documento_url', 500)->nullable();
            $table->string('estado', 20)->default('activa'); // activa | vencida | cancelada
            $table->unsignedBigInteger('registrado_por_id')->nullable();
            $table->string('aud_usuario', 150)->nullable();
            $table->timestamps();

            $table->foreign('empleado_id')->references('id')->on('empleados')->onDelete('cascade');
            $table->index('empleado_id');
            $table->index(['empleado_id', 'estado']);
        });
    }

    public function down(): void
    {
        Schema::connection('pgsql')->dropIfExists('suspensiones_empleado');

        Schema::connection('pgsql')->table('empleados', function (Blueprint $table) {
            $table->dropColumn('estado_contrato');
        });
    }
};
