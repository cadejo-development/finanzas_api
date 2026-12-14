<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Nivelaciones y aumentos: jefe solicita → gerente del área aprueba → Gerente Financiero aplica.
 * Al aplicarse se modifica el salario del colaborador y queda constancia (aplicado_en / aplicado_por).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('rrhh')->table('cambios_salariales', function (Blueprint $table) {
            if (!Schema::connection('rrhh')->hasColumn('cambios_salariales', 'gerente_aprobador_id')) {
                $table->unsignedBigInteger('gerente_aprobador_id')->nullable()->after('solicitado_por_id');
            }
            if (!Schema::connection('rrhh')->hasColumn('cambios_salariales', 'gerente_resuelto_en')) {
                $table->timestamp('gerente_resuelto_en')->nullable();
            }
            if (!Schema::connection('rrhh')->hasColumn('cambios_salariales', 'aprobado_finanzas_en')) {
                $table->timestamp('aprobado_finanzas_en')->nullable();
            }
            if (!Schema::connection('rrhh')->hasColumn('cambios_salariales', 'aplicado_en')) {
                $table->timestamp('aplicado_en')->nullable();
            }
            if (!Schema::connection('rrhh')->hasColumn('cambios_salariales', 'aplicado_por')) {
                $table->string('aplicado_por', 150)->nullable();
            }
        });

        // Los aprobados antes de este flujo no se aplican de forma retroactiva:
        // se marcan como ya atendidos para que el proceso diario no los toque.
        DB::connection('rrhh')->table('cambios_salariales')
            ->where('estado', 'aprobado')
            ->whereNull('aplicado_en')
            ->update([
                'aplicado_en'  => DB::raw('updated_at'),
                'aplicado_por' => 'previo-al-flujo',
            ]);
    }

    public function down(): void
    {
        Schema::connection('rrhh')->table('cambios_salariales', function (Blueprint $table) {
            foreach (['gerente_aprobador_id', 'gerente_resuelto_en', 'aprobado_finanzas_en', 'aplicado_en', 'aplicado_por'] as $c) {
                if (Schema::connection('rrhh')->hasColumn('cambios_salariales', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
    }
};
