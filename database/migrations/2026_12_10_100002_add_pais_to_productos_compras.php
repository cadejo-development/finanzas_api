<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::connection('compras')->table('productos', function (Blueprint $table) {
            // 'SV' = El Salvador (USD), 'GT' = Guatemala (GTQ)
            $table->char('pais', 2)->default('SV')->after('origen');
        });
    }

    public function down(): void
    {
        Schema::connection('compras')->table('productos', function (Blueprint $table) {
            $table->dropColumn('pais');
        });
    }
};
