<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Correlativo de los archivos de transferencias del BAC (.PRN): un número por planilla
 * (tipo + quincena). Continúa la numeración de BRILO (último usado: 961, 2Q nov 2026). Cada quincena usa un bloque de 3: salarios, propinas, honorarios (1Q dic: 962, 963, 964).
 */
return new class extends Migration
{
    protected $connection = 'rrhh';

    public function up(): void
    {
        if (Schema::connection('rrhh')->hasTable('remesas_banco')) return;
        Schema::connection('rrhh')->create('remesas_banco', function (Blueprint $t) {
            $t->id();
            $t->integer('numero')->unique();
            $t->string('tipo', 20);
            $t->smallInteger('anio');
            $t->smallInteger('mes');
            $t->smallInteger('quincena');
            $t->date('fecha_pago')->nullable();
            $t->decimal('total', 14, 2)->default(0);
            $t->integer('registros')->default(0);
            $t->string('generado_por', 150)->nullable();
            $t->timestamps();
            $t->unique(['tipo', 'anio', 'mes', 'quincena']);
        });
    }

    public function down(): void
    {
        Schema::connection('rrhh')->dropIfExists('remesas_banco');
    }
};
