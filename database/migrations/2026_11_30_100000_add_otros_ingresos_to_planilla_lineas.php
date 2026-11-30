<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'rrhh';

    public function up(): void
    {
        Schema::connection('rrhh')->table('planilla_lineas', function (Blueprint $table) {
            $table->decimal('otros_ingresos', 10, 2)->nullable()->after('comisiones');
        });
    }

    public function down(): void
    {
        Schema::connection('rrhh')->table('planilla_lineas', function (Blueprint $table) {
            $table->dropColumn('otros_ingresos');
        });
    }
};
