<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Catálogo de centros y sub-centros de costo tal como existen en BRILO.
// Se carga desde la exportación de BRILO (y luego desde la extracción automática).
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::connection('rrhh')->hasTable('contab_centros_costo')) return;
        Schema::connection('rrhh')->create('contab_centros_costo', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 50)->unique();
            $table->string('nombre', 200);
            $table->string('padre_codigo', 50)->nullable(); // sub-centro: código del centro al que pertenece
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection('rrhh')->dropIfExists('contab_centros_costo');
    }
};
