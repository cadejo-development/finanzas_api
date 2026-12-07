<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'compras';

    public function up(): void
    {
        // ── 1. Mediciones Diarias ────────────────────────────────────────────
        Schema::connection('compras')->create('brew_mediciones_diarias', function (Blueprint $table) {
            $table->id();
            $table->date('fecha')->unique();
            $table->decimal('agua', 10, 3)->nullable()->comment('Lectura acumulada m³');
            $table->decimal('diesel', 10, 3)->nullable()->comment('Lectura tanque gal');
            $table->boolean('diesel_recarga')->default(false)->comment('El aumento fue por recarga autorizada');
            $table->decimal('glicol_inicial', 7, 2)->nullable()->comment('%');
            $table->decimal('glicol_final', 7, 2)->nullable()->comment('%');
            $table->decimal('cuarto_frio', 7, 2)->nullable()->comment('°C');
            $table->decimal('co2_ini_t1', 10, 3)->nullable()->comment('lb');
            $table->decimal('co2_ini_t2', 10, 3)->nullable()->comment('lb');
            $table->decimal('co2_fin_t1', 10, 3)->nullable()->comment('lb');
            $table->decimal('co2_fin_t2', 10, 3)->nullable()->comment('lb');
            $table->boolean('co2_t1_recarga')->default(false);
            $table->boolean('co2_t2_recarga')->default(false);
            $table->decimal('ph_antes', 5, 2)->nullable()->comment('pH antes del filtro');
            $table->decimal('ph_despues', 5, 2)->nullable()->comment('pH después del filtro');
            $table->decimal('cloro_antes', 7, 3)->nullable()->comment('ppm antes del filtro');
            $table->decimal('cloro_despues', 7, 3)->nullable()->comment('ppm después del filtro');
            $table->string('registrado_por', 150)->nullable();
            $table->timestamps();
        });

        // ── 2. Tasting Botella ───────────────────────────────────────────────
        Schema::connection('compras')->create('brew_tasting_botella', function (Blueprint $table) {
            $table->id();
            $table->foreignId('brew_lote_id')->constrained('brew_lotes')->cascadeOnDelete();
            $table->string('hito', 10)->comment('15d | 1m | 3m | 6m');
            $table->string('pasteurizacion', 50)->nullable();
            $table->string('almacenamiento', 50)->nullable();
            $table->date('fecha_cata');
            $table->string('catador', 150)->nullable();
            // Sensación en boca
            $table->unsignedTinyInteger('cuerpo')->nullable()->comment('1–5');
            $table->unsignedTinyInteger('co2')->nullable()->comment('1–5');
            $table->unsignedTinyInteger('textura')->nullable()->comment('1–5');
            // Apariencia
            $table->string('claridad', 50)->nullable();
            $table->string('espuma', 10)->nullable()->comment('Baja | Media | Alta');
            // Aroma
            $table->unsignedTinyInteger('aroma_lupulo')->nullable()->comment('1–5');
            $table->unsignedTinyInteger('aroma_ferm')->nullable()->comment('1–5');
            // Sabor
            $table->unsignedTinyInteger('dulce')->nullable()->comment('1–5');
            $table->unsignedTinyInteger('acido')->nullable()->comment('1–5');
            $table->unsignedTinyInteger('amargo')->nullable()->comment('1–5');
            $table->unsignedTinyInteger('frescura')->nullable()->comment('1–5');
            $table->unsignedTinyInteger('sabor_ferm')->nullable()->comment('1–5');
            // Resultado
            $table->string('venta', 5)->nullable()->comment('Sí | No');
            $table->unsignedTinyInteger('nota_general')->nullable()->comment('1–10');
            $table->timestamps();

            $table->unique(['brew_lote_id', 'hito'], 'tasting_lote_hito_unique');
        });

        Schema::connection('compras')->create('brew_tasting_off_flavors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('brew_tasting_botella_id')
                ->constrained('brew_tasting_botella')
                ->cascadeOnDelete();
            $table->string('origen', 100)->nullable();
            $table->string('off_flavor', 150)->nullable();
        });

        // ── 3. Auditorías RTCA BPM ──────────────────────────────────────────
        Schema::connection('compras')->create('brew_auditorias', function (Blueprint $table) {
            $table->id();
            $table->string('ubicacion', 100)->comment('Zona Rosa | Plan de La Laguna');
            $table->date('fecha');
            $table->string('auditor', 150)->nullable();
            $table->string('responsable', 150)->nullable();
            $table->timestamps();
        });

        Schema::connection('compras')->create('brew_auditoria_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('brew_auditoria_id')->constrained('brew_auditorias')->cascadeOnDelete();
            $table->string('criterion_key', 25)->comment('ej. 1.1.1-a');
            $table->unsignedTinyInteger('choice_index')->nullable();
            $table->decimal('points', 4, 1)->nullable();
            $table->unique(['brew_auditoria_id', 'criterion_key'], 'auditoria_criterion_unique');
        });

        Schema::connection('compras')->create('brew_auditoria_findings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('brew_auditoria_id')->constrained('brew_auditorias')->cascadeOnDelete();
            $table->string('criterion_key', 25);
            $table->text('corrective')->nullable();
            $table->string('owner_area', 100)->nullable();
            $table->string('owner_person', 100)->nullable();
            $table->date('due_date')->nullable();
            $table->string('status', 30)->default('Programada')->comment('Programada | Cerrado');
            $table->date('closed_at')->nullable();
            $table->unique(['brew_auditoria_id', 'criterion_key'], 'auditoria_finding_unique');
            $table->timestamps();
        });

        Schema::connection('compras')->create('brew_auditoria_seguimientos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('brew_auditoria_id')->constrained('brew_auditorias')->cascadeOnDelete();
            $table->string('criterion_key', 25);
            $table->date('fecha_inspeccion');
            $table->string('resultado', 20)->comment('Cumple | No cumple');
            $table->date('nueva_fecha')->nullable();
            $table->text('notas')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection('compras')->dropIfExists('brew_auditoria_seguimientos');
        Schema::connection('compras')->dropIfExists('brew_auditoria_findings');
        Schema::connection('compras')->dropIfExists('brew_auditoria_scores');
        Schema::connection('compras')->dropIfExists('brew_auditorias');
        Schema::connection('compras')->dropIfExists('brew_tasting_off_flavors');
        Schema::connection('compras')->dropIfExists('brew_tasting_botella');
        Schema::connection('compras')->dropIfExists('brew_mediciones_diarias');
    }
};
