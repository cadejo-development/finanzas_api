<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::connection('compras')->table('brilo_snapshot_recetas', function (Blueprint $table) {
            $table->jsonb('precios_sucursales')->default('[]')->after('sucursales');
        });
    }

    public function down(): void
    {
        Schema::connection('compras')->table('brilo_snapshot_recetas', function (Blueprint $table) {
            $table->dropColumn('precios_sucursales');
        });
    }
};
