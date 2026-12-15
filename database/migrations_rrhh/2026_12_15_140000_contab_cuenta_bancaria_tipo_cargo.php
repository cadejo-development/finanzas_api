<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Mantenimiento de cuentas: cuenta bancaria de pago de planilla y tipos de cargo de BRILO.
 * La cuenta bancaria se llena desde la pantalla de Configuración contable (no va en el código).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::connection('rrhh')->hasTable('contab_cuentas')) return;
        $db = DB::connection('rrhh');
        $orden = (int) $db->table('contab_cuentas')->max('orden');
        $rows = [
            ['cuenta_bancaria',          'Cuenta bancaria de pago de planilla', null],
            ['tipo_cargo_transferencia', 'Tipo de cargo: pago por transferencia o carga al banco (una línea igual a la del banco)', 'NCP'],
            ['tipo_cargo_cheque',        'Tipo de cargo: pago con cheque (uno por persona)', 'CHE'],
        ];
        $now = now();
        foreach ($rows as [$k, $n, $c]) {
            if ($db->table('contab_cuentas')->where('clave', $k)->exists()) continue;
            $db->table('contab_cuentas')->insert([
                'clave' => $k, 'grupo' => 'partida', 'nombre' => $n, 'cuenta' => $c, 'orden' => ++$orden,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::connection('rrhh')->table('contab_cuentas')
            ->whereIn('clave', ['cuenta_bancaria', 'tipo_cargo_transferencia', 'tipo_cargo_cheque'])->delete();
    }
};
