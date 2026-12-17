<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Despidos: el visto bueno de Gerencia de Operaciones ya no aprueba el despido; pasa a RRHH,
 * que da la aprobación final. Se guarda quién y cuándo dio el visto bueno.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::connection('rrhh')->hasTable('desvinculaciones')
            && !Schema::connection('rrhh')->hasColumn('desvinculaciones', 'ops_aprobado_por_id')) {
            Schema::connection('rrhh')->table('desvinculaciones', function (Blueprint $t) {
                $t->unsignedBigInteger('ops_aprobado_por_id')->nullable();
                $t->timestamp('ops_aprobado_en')->nullable();
            });
        }
    }

    public function down(): void {}
};
