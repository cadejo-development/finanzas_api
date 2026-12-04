<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Vive en rrhh_db junto a las planillas
    protected $connection = 'rrhh';

    public function up(): void
    {
        Schema::connection('rrhh')->create('aprobaciones_horas_extras', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empleado_id');
            $table->unsignedInteger('anio');
            $table->unsignedTinyInteger('mes');       // 1-12
            $table->unsignedTinyInteger('quincena');  // 1 ó 2

            // Horas calculadas desde horarios_empleado (snapshot al momento de revisar)
            $table->decimal('horas_calculadas', 6, 2)->default(0);

            // Estado: pendiente (no revisado), aprobada (pagar), compensada (no pagar)
            $table->string('estado', 20)->default('pendiente');

            $table->text('notas')->nullable();
            $table->unsignedBigInteger('gestionado_por_id')->nullable();
            $table->string('aud_usuario', 150)->nullable();
            $table->timestamps();

            // Un registro por empleado por quincena
            $table->unique(['empleado_id', 'anio', 'mes', 'quincena'], 'uq_aprobacion_emp_periodo');
            $table->index(['anio', 'mes', 'quincena']);
        });
    }

    public function down(): void
    {
        Schema::connection('rrhh')->dropIfExists('aprobaciones_horas_extras');
    }
};
