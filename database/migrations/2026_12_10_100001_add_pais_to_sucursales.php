<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::connection('pgsql')->table('sucursales', function (Blueprint $table) {
            $table->char('pais', 2)->default('SV')->after('nombre');
        });

        // Marcar la sucursal de Guatemala
        DB::connection('pgsql')
            ->table('sucursales')
            ->whereRaw("upper(nombre) LIKE '%GUATEMALA%'")
            ->update(['pais' => 'GT']);
    }

    public function down(): void
    {
        Schema::connection('pgsql')->table('sucursales', function (Blueprint $table) {
            $table->dropColumn('pais');
        });
    }
};
