<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Aguinaldo: líneas agregadas a mano (p. ej. alguien de honorarios) y monto indicado a mano
 * (para aumentar el aguinaldo calculado).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::connection('rrhh')->hasTable('planilla_aguinaldo_lineas')) return;
        Schema::connection('rrhh')->table('planilla_aguinaldo_lineas', function (Blueprint $t) {
            if (!Schema::connection('rrhh')->hasColumn('planilla_aguinaldo_lineas', 'manual')) {
                $t->boolean('manual')->default(false);
            }
            if (!Schema::connection('rrhh')->hasColumn('planilla_aguinaldo_lineas', 'monto_manual')) {
                $t->decimal('monto_manual', 10, 2)->nullable();
            }
        });

        // tramo 'manual' para las personas agregadas a mano (el enum original no lo incluye)
        if (DB::connection('rrhh')->getDriverName() === 'pgsql') {
            DB::connection('rrhh')->statement('ALTER TABLE planilla_aguinaldo_lineas DROP CONSTRAINT IF EXISTS planilla_aguinaldo_lineas_tramo_check');
            DB::connection('rrhh')->statement("ALTER TABLE planilla_aguinaldo_lineas ADD CONSTRAINT planilla_aguinaldo_lineas_tramo_check CHECK (tramo IN ('proporcional','15dias','19dias','21dias','manual'))");
        }
    }

    public function down(): void
    {
        Schema::connection('rrhh')->table('planilla_aguinaldo_lineas', function (Blueprint $t) {
            $t->dropColumn(['manual', 'monto_manual']);
        });
    }
};
