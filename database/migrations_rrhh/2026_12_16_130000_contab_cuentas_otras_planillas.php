<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cuentas para las partidas de honorarios, propinas y aguinaldo (partidas de BRILO de dic-2026 revisadas por Contabilidad).
 */
return new class extends Migration
{
    private const ROWS = [
        ['gasto',   'costo_aguinaldo',           'Aguinaldos (costo de producción)',                   '41020104'],
        ['pagar',   'pagar_propinas_ae2',        'Propinas Aeropuerto 2 por pagar',                    '2109010107'],
        ['partida', 'sucursales_propinas_ae2',   'IDs de sucursal con cuenta de propinas Aeropuerto 2 (Aeropuerto 2, Malcriadas)', '5,16'],
        ['partida', 'subcecos_costo_produccion', 'Sub-centros de costo cuyo aguinaldo es costo de producción', 'CECO-01-02'],
    ];

    public function up(): void
    {
        if (!Schema::connection('rrhh')->hasTable('contab_cuentas')) return;
        $db = DB::connection('rrhh');
        $orden = (int) $db->table('contab_cuentas')->max('orden');
        $now = now();
        foreach (self::ROWS as [$g, $k, $n, $c]) {
            if ($db->table('contab_cuentas')->where('clave', $k)->exists()) continue;
            $db->table('contab_cuentas')->insert([
                'clave' => $k, 'grupo' => $g, 'nombre' => $n, 'cuenta' => $c, 'orden' => ++$orden,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::connection('rrhh')->table('contab_cuentas')->whereIn('clave', array_column(self::ROWS, 1))->delete();
    }
};
