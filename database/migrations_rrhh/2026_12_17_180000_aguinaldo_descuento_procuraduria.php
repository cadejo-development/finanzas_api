<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Aguinaldo: la Procuraduría (PGR) sí descuenta del aguinaldo.
 * Descuento = % del aguinaldo bruto a quien tenga orden de PGR activa (30% por defecto, configurable).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::connection('rrhh')->hasTable('planilla_aguinaldo_lineas')
            && !Schema::connection('rrhh')->hasColumn('planilla_aguinaldo_lineas', 'descuento_procuraduria')) {
            Schema::connection('rrhh')->table('planilla_aguinaldo_lineas', function (Blueprint $t) {
                $t->decimal('descuento_procuraduria', 10, 2)->default(0);
            });
        }
        if (Schema::connection('rrhh')->hasTable('planilla_config')
            && !DB::connection('rrhh')->table('planilla_config')->where('clave', 'aguinaldo_pct_procuraduria')->exists()) {
            DB::connection('rrhh')->table('planilla_config')->insert([
                'clave'       => 'aguinaldo_pct_procuraduria',
                'valor'       => '30',
                'descripcion' => '% del aguinaldo que se descuenta a quien tiene orden activa de Procuraduría (PGR).',
                'created_at'  => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void {}
};
