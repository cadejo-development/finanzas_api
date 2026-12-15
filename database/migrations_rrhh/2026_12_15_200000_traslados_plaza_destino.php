<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'rrhh';

    public function up(): void
    {
        if (!Schema::connection('rrhh')->hasColumn('traslados', 'plaza_destino_id')) {
            Schema::connection('rrhh')->table('traslados', function (Blueprint $t) {
                // Plaza vacante elegida en el destino (queda reservada mientras el traslado está pendiente o por aplicar)
                $t->unsignedBigInteger('plaza_destino_id')->nullable();
                $t->index('plaza_destino_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::connection('rrhh')->hasColumn('traslados', 'plaza_destino_id')) {
            Schema::connection('rrhh')->table('traslados', function (Blueprint $t) {
                $t->dropIndex(['plaza_destino_id']);
                $t->dropColumn('plaza_destino_id');
            });
        }
    }
};
