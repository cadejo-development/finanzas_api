<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        Schema::connection('pgsql')->table('horarios_empleado', function (Blueprint $table) {
            $table->boolean('cruza_dia')->default(false)->after('hora_fin');
        });
    }

    public function down(): void
    {
        Schema::connection('pgsql')->table('horarios_empleado', function (Blueprint $table) {
            $table->dropColumn('cruza_dia');
        });
    }
};
