<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Sucursales con propina fija mensual (ej. Aeropuerto 1 y Malcriadas: $200 al mes para toda la sucursal).
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::connection('rrhh')->hasColumn('propina_config_sucursal', 'monto_fijo_mensual')) return;
        Schema::connection('rrhh')->table('propina_config_sucursal', function (Blueprint $table) {
            $table->decimal('monto_fijo_mensual', 10, 2)->nullable()->after('pct_distribucion_empleados');
        });
    }

    public function down(): void
    {
        Schema::connection('rrhh')->table('propina_config_sucursal', function (Blueprint $table) {
            $table->dropColumn('monto_fijo_mensual');
        });
    }
};
