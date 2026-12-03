<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'rrhh';

    public function up(): void
    {
        Schema::connection('rrhh')->create('planilla_aguinaldo', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('anio');
            $table->enum('estado', ['borrador', 'cerrada'])->default('borrador');
            $table->date('fecha_corte');
            $table->date('fecha_pago')->nullable();
            $table->decimal('exencion_isr', 10, 2)->default(1500.00);
            $table->boolean('descuenta_isss_afp')->default(false);
            $table->decimal('total_bruto', 12, 2)->default(0);
            $table->decimal('total_isr', 12, 2)->default(0);
            $table->decimal('total_neto', 12, 2)->default(0);
            $table->unsignedInteger('total_empleados')->default(0);
            $table->unsignedBigInteger('creado_por')->nullable();
            $table->timestamps();

            $table->unique('anio');
        });

        Schema::connection('rrhh')->create('planilla_aguinaldo_lineas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('planilla_aguinaldo_id')
                  ->constrained('planilla_aguinaldo')
                  ->cascadeOnDelete();
            $table->unsignedBigInteger('empleado_id');
            $table->enum('estado', ['activo', 'excluido'])->default('activo');

            // Snapshot de datos al momento del cálculo
            $table->date('fecha_ingreso');
            $table->date('fecha_desvinculacion')->nullable();
            $table->decimal('anios_antiguedad', 6, 4);
            $table->enum('tramo', ['proporcional', '15dias', '19dias', '21dias']);

            // Días
            $table->decimal('dias_calculado', 6, 4);
            $table->decimal('dias_override', 6, 4)->nullable();

            // Montos
            $table->decimal('salario_base', 10, 2);
            $table->decimal('aguinaldo_bruto', 10, 2);
            $table->decimal('isr_aguinaldo', 10, 2)->default(0);
            $table->decimal('aguinaldo_neto', 10, 2);

            $table->text('notas')->nullable();
            $table->unsignedBigInteger('override_por')->nullable();
            $table->timestamps();

            $table->index('empleado_id');
        });
    }

    public function down(): void
    {
        Schema::connection('rrhh')->dropIfExists('planilla_aguinaldo_lineas');
        Schema::connection('rrhh')->dropIfExists('planilla_aguinaldo');
    }
};
