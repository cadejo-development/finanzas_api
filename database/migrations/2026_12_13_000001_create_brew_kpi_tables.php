<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'compras';

    public function up(): void
    {
        // Catálogo de estilos con parámetros esperados
        Schema::connection('compras')->create('brew_kpi_catalog', function (Blueprint $table) {
            $table->id();
            $table->string('code', 10)->unique()->comment('Código corto: HP, MB, NA…');
            $table->string('name', 100)->unique()->comment('Nombre del estilo');
            $table->decimal('og_expected', 5, 2)->nullable()->comment('Gravedad original esperada °Bx');
            $table->decimal('fg_expected', 5, 2)->nullable()->comment('Gravedad final esperada °Bx');
            $table->decimal('ph_expected', 4, 2)->nullable()->comment('pH esperado');
            $table->timestamps();
        });

        // Registros KPI por lote
        Schema::connection('compras')->create('brew_kpi_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('brew_lote_id')->nullable()->constrained('brew_lotes')->nullOnDelete();
            $table->string('lot_code', 50)->comment('Código del lote ej. C26C1SU1.2');
            $table->unsignedSmallInteger('year');
            $table->string('exit_month', 20)->nullable()->comment('Mes de salida: enero, febrero…');
            $table->string('style', 100)->comment('Nombre del estilo normalizado');
            $table->string('yeast', 50)->nullable()->comment('Cepa de levadura');
            // Mediciones reales
            $table->decimal('og', 5, 2)->nullable()->comment('Gravedad original real °Bx');
            $table->decimal('og_expected', 5, 2)->nullable();
            $table->decimal('fg', 5, 2)->nullable()->comment('Gravedad final real °Bx');
            $table->decimal('fg_expected', 5, 2)->nullable();
            $table->decimal('ph', 4, 2)->nullable();
            $table->decimal('ph_expected', 4, 2)->nullable();
            $table->decimal('tasting', 4, 1)->nullable()->comment('Nota de tasting 1-10');
            $table->decimal('attenuation', 6, 2)->nullable()->comment('% atenuación');
            $table->decimal('abv', 4, 2)->nullable()->comment('% alcohol estimado');
            // Puntajes calculados
            $table->decimal('score_og', 4, 2)->nullable()->comment('Puntaje OG 0-2');
            $table->decimal('score_fg', 4, 2)->nullable()->comment('Puntaje FG 0-3');
            $table->decimal('score_ph', 4, 2)->nullable()->comment('Puntaje pH 0-2');
            $table->decimal('score_tasting', 4, 2)->nullable()->comment('Puntaje tasting 0-3');
            $table->decimal('total', 4, 2)->nullable()->comment('Puntaje total 0-10');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection('compras')->dropIfExists('brew_kpi_records');
        Schema::connection('compras')->dropIfExists('brew_kpi_catalog');
    }
};
