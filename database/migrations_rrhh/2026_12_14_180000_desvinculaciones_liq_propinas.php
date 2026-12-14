<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Propinas pendientes de pago que se incluyen en la liquidación (van en el cheque del finiquito). */
return new class extends Migration
{
    protected $connection = 'rrhh';

    public function up(): void
    {
        if (!Schema::connection('rrhh')->hasColumn('desvinculaciones', 'liq_propinas')) {
            Schema::connection('rrhh')->table('desvinculaciones', function (Blueprint $t) {
                $t->decimal('liq_propinas', 12, 2)->default(0)->after('liq_aguinaldo');
            });
        }
    }

    public function down(): void
    {
        Schema::connection('rrhh')->table('desvinculaciones', fn (Blueprint $t) => $t->dropColumn('liq_propinas'));
    }
};
