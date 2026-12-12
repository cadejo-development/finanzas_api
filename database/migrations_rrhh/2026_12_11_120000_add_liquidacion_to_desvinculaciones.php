<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): string { return 'rrhh'; }

    public function up(): void
    {
        if (Schema::connection('rrhh')->hasColumn('desvinculaciones', 'liq_total')) return;

        Schema::connection('rrhh')->table('desvinculaciones', function (Blueprint $table) {
            $table->boolean('liq_aplica_indemnizacion')->default(false);
            $table->decimal('liq_indemnizacion', 10, 2)->default(0);
            $table->decimal('liq_vacacion', 10, 2)->default(0);
            $table->decimal('liq_aguinaldo', 10, 2)->default(0);
            $table->decimal('liq_otros', 10, 2)->default(0);
            $table->decimal('liq_total', 10, 2)->default(0);
            $table->json('liq_detalle')->nullable();
            $table->text('liq_notas')->nullable();
            $table->integer('liq_registrada_por_id')->nullable();
            $table->timestamp('liq_registrada_en')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection('rrhh')->table('desvinculaciones', function (Blueprint $table) {
            $table->dropColumn([
                'liq_aplica_indemnizacion', 'liq_indemnizacion', 'liq_vacacion', 'liq_aguinaldo',
                'liq_otros', 'liq_total', 'liq_detalle', 'liq_notas', 'liq_registrada_por_id', 'liq_registrada_en',
            ]);
        });
    }
};
