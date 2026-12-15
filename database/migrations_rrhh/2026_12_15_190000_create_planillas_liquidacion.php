<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Planilla de liquidación por quincena: finiquitos de despidos, renuncias y abandonos. */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('rrhh');
        if (!$s->hasTable('planillas_liquidacion')) {
            $s->create('planillas_liquidacion', function (Blueprint $t) {
                $t->id();
                $t->smallInteger('anio');
                $t->smallInteger('mes');
                $t->smallInteger('quincena');
                $t->string('estado', 20)->default('borrador'); // borrador | aprobada
                $t->date('fecha_pago')->nullable();
                $t->decimal('total_ingresos', 12, 2)->default(0);
                $t->decimal('total_descuentos', 12, 2)->default(0);
                $t->decimal('total_patronal', 12, 2)->default(0);
                $t->decimal('total_liquido', 12, 2)->default(0);
                $t->integer('aprobada_por_id')->nullable();
                $t->timestamp('aprobada_en')->nullable();
                $t->timestamps();
                $t->unique(['anio', 'mes', 'quincena']);
            });
        }
        if (!$s->hasTable('planilla_liquidacion_lineas')) {
            $s->create('planilla_liquidacion_lineas', function (Blueprint $t) {
                $t->id();
                $t->foreignId('planilla_liquidacion_id')->constrained('planillas_liquidacion')->cascadeOnDelete();
                $t->integer('desvinculacion_id')->unique();
                $t->integer('empleado_id')->index();
                $t->string('tipo', 20);
                $t->date('fecha_retiro');
                $t->boolean('registrada')->default(false); // false = propuesta automática, aún no revisada por RRHH
                $t->decimal('indemnizacion', 12, 2)->default(0);
                $t->decimal('vacacion', 12, 2)->default(0);
                $t->decimal('aguinaldo', 12, 2)->default(0);
                $t->decimal('propinas', 12, 2)->default(0);
                $t->decimal('otros', 12, 2)->default(0);
                $t->decimal('total_ingresos', 12, 2)->default(0);
                $t->decimal('isss_empleado', 12, 2)->default(0);
                $t->decimal('afp_empleado', 12, 2)->default(0);
                $t->decimal('renta', 12, 2)->default(0);
                $t->decimal('total_descuentos', 12, 2)->default(0);
                $t->decimal('isss_patronal', 12, 2)->default(0);
                $t->decimal('afp_patronal', 12, 2)->default(0);
                $t->decimal('insaforp_patronal', 12, 2)->default(0);
                $t->decimal('liquido', 12, 2)->default(0);
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::connection('rrhh')->dropIfExists('planilla_liquidacion_lineas');
        Schema::connection('rrhh')->dropIfExists('planillas_liquidacion');
    }
};
