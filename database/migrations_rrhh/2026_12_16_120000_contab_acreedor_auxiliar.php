<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'rrhh';

    public function up(): void
    {
        // Código de auxiliar de BRILO por acreedor (cada banco/acreedor dentro de 21090403)
        if (Schema::connection('rrhh')->hasTable('contab_cuenta_acreedor')
            && !Schema::connection('rrhh')->hasColumn('contab_cuenta_acreedor', 'auxiliar')) {
            Schema::connection('rrhh')->table('contab_cuenta_acreedor', function (Blueprint $t) {
                $t->string('auxiliar', 50)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::connection('rrhh')->hasColumn('contab_cuenta_acreedor', 'auxiliar')) {
            Schema::connection('rrhh')->table('contab_cuenta_acreedor', function (Blueprint $t) {
                $t->dropColumn('auxiliar');
            });
        }
    }
};
