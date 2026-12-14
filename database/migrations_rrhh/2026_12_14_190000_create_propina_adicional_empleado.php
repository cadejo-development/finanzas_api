<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Propina adicional por persona y quincena de VENTAS (p. ej. bonos de gerentes que BRILO paga como propina).
 * Tiene prioridad sobre la configuración por cargo/sucursal y se respeta al recalcular el período.
 */
return new class extends Migration
{
    protected $connection = 'rrhh';

    public function up(): void
    {
        if (!Schema::connection('rrhh')->hasTable('propina_adicional_empleado')) {
            Schema::connection('rrhh')->create('propina_adicional_empleado', function (Blueprint $t) {
                $t->id();
                $t->smallInteger('anio');
                $t->tinyInteger('mes');
                $t->tinyInteger('quincena');
                $t->bigInteger('empleado_id');
                $t->decimal('monto', 12, 2)->default(0);
                $t->string('descripcion', 200)->nullable();
                $t->string('cargado_por', 150)->nullable();
                $t->timestamps();
                $t->unique(['anio', 'mes', 'quincena', 'empleado_id'], 'propina_adic_emp_q_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::connection('rrhh')->dropIfExists('propina_adicional_empleado');
    }
};
