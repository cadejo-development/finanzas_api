<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'rrhh';

    public function up(): void
    {
        Schema::connection('rrhh')->table('planilla_sp_lineas', function (Blueprint $table) {
            // Salario mensual del empleado (snapshot para recalcular extras)
            $table->decimal('salario_base', 10, 2)->nullable()->after('dias_trabajados');

            // Horas extras por tipo (editables manualmente)
            $table->decimal('hrs_ext_diurnas', 7, 2)->default(0)->after('salario_base');
            $table->decimal('hrs_nocturnas',   7, 2)->default(0)->after('hrs_ext_diurnas');
            $table->decimal('hrs_feriadas',    7, 2)->default(0)->after('hrs_nocturnas');

            // Montos calculados por tipo (salario_base/30/8 × factor)
            // Ext diurnas: ×2  |  Nocturnas: ×0.25  |  Feriadas: ×1
            $table->decimal('monto_hrs_ext', 10, 2)->default(0)->after('hrs_feriadas');
            $table->decimal('monto_hrs_noc', 10, 2)->default(0)->after('monto_hrs_ext');
            $table->decimal('monto_hrs_fer', 10, 2)->default(0)->after('monto_hrs_noc');

            // Total ingresos = monto_honorario + monto_hrs_ext + monto_hrs_noc + monto_hrs_fer
            $table->decimal('total_ingresos', 10, 2)->default(0)->after('monto_hrs_fer');
        });

        // Backfill: total_ingresos = monto_honorario para líneas existentes
        \Illuminate\Support\Facades\DB::connection('rrhh')
            ->table('planilla_sp_lineas')
            ->update(['total_ingresos' => \Illuminate\Support\Facades\DB::raw('monto_honorario')]);
    }

    public function down(): void
    {
        Schema::connection('rrhh')->table('planilla_sp_lineas', function (Blueprint $table) {
            $table->dropColumn([
                'salario_base',
                'hrs_ext_diurnas', 'hrs_nocturnas', 'hrs_feriadas',
                'monto_hrs_ext', 'monto_hrs_noc', 'monto_hrs_fer',
                'total_ingresos',
            ]);
        });
    }
};
