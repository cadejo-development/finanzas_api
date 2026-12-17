<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * BRILO: la partida de la planilla de liquidación va con tipo "L" (Liquidación);
 * las demás planillas con el tipo de partida general ("P" Planilla).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::connection('rrhh')->hasTable('contab_cuentas')) return;
        $rr = DB::connection('rrhh');
        if (!$rr->table('contab_cuentas')->where('clave', 'tipo_partida_liquidacion')->exists()) {
            $orden = (int) $rr->table('contab_cuentas')->where('clave', 'tipo_partida')->value('orden');
            $rr->table('contab_cuentas')->insert([
                'clave' => 'tipo_partida_liquidacion', 'grupo' => 'partida',
                'nombre' => 'Código tipo de partida en BRILO (planilla de liquidación)',
                'cuenta' => 'L', 'orden' => $orden + 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $rr->table('contab_cuentas')->where('clave', 'tipo_partida')
            ->update(['nombre' => 'Código tipo de partida en BRILO (salarios, honorarios, aguinaldo y propinas)', 'updated_at' => now()]);
    }

    public function down(): void {}
};
