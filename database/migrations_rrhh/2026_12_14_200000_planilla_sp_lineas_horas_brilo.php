<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Marca las líneas de honorarios cuyas horas extras/nocturnas vienen del reporte de BRILO (el recálculo las conserva). */
return new class extends Migration
{
    protected $connection = 'rrhh';

    public function up(): void
    {
        if (!Schema::connection('rrhh')->hasColumn('planilla_sp_lineas', 'horas_brilo')) {
            Schema::connection('rrhh')->table('planilla_sp_lineas', function (Blueprint $t) {
                $t->boolean('horas_brilo')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::connection('rrhh')->hasColumn('planilla_sp_lineas', 'horas_brilo')) {
            Schema::connection('rrhh')->table('planilla_sp_lineas', fn (Blueprint $t) => $t->dropColumn('horas_brilo'));
        }
    }
};
