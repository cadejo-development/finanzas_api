<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ajuste manual de RRHH sobre el tipo de planilla (p. ej. contrato por días que se queda en Honorarios,
 * o alguien con Salarios y Honorarios a la vez). El paso automático a Salarios al terminar los 30 días
 * de prueba no modifica los registros marcados como manuales.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::connection('pgsql')->hasColumn('empleado_tipo_planilla', 'manual')) {
            Schema::connection('pgsql')->table('empleado_tipo_planilla', function (Blueprint $table) {
                $table->boolean('manual')->default(false)->after('fecha_fin');
            });
        }
    }

    public function down(): void
    {
        if (Schema::connection('pgsql')->hasColumn('empleado_tipo_planilla', 'manual')) {
            Schema::connection('pgsql')->table('empleado_tipo_planilla', function (Blueprint $table) {
                $table->dropColumn('manual');
            });
        }
    }
};
