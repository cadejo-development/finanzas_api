<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Corrección puntual de datos (no cambia fórmulas): salarios 1Q diciembre 2026.
 * Descuentos que BRILO aplicó en su planilla definitiva y que el portal no tenía.
 * Solo agrega movimientos de esta planilla (no crea ni cambia órdenes de descuento).
 * La línea se recalcula después con el propio portal (reactivar movimiento).
 */
return new class extends Migration
{
    private const CONCEPTO = 'según BRILO definitiva 1Q Dic';

    private const DESC = [ // código => [acreedor_id, nombre, monto]
        '2563' => [21, 'Otros Descuentos', 33.72],
        '1486' => [13, 'Banco América Central', 54.00],
        '1372' => [21, 'Otros Descuentos', 9.75],
        '2555' => [21, 'Otros Descuentos', 9.75],
    ];

    public function up(): void
    {
        if (!Schema::connection('rrhh')->hasTable('planilla_movimientos')) return;
        $rr = DB::connection('rrhh');
        $pl = $rr->table('planillas')->where('anio', 2026)->where('mes', 12)->where('quincena', 1)
            ->where('estado', 'borrador')->where('id', 12)->first(['id']);
        if (!$pl) return;

        $ids = DB::connection('pgsql')->table('empleados')->whereIn('codigo', array_keys(self::DESC))->pluck('id', 'codigo');
        foreach (self::DESC as $cod => [$acr, $nom, $monto]) {
            $eid = $ids[$cod] ?? null;
            if (!$eid) continue;
            $concepto = "{$nom} — Descuento " . self::CONCEPTO;
            $ya = $rr->table('planilla_movimientos')->where('planilla_id', $pl->id)->where('empleado_id', $eid)
                ->where('concepto', $concepto)->exists();
            if ($ya) continue;
            $rr->table('planilla_movimientos')->insert([
                'planilla_id'   => $pl->id,
                'empleado_id'   => $eid,
                'tipo'          => 'orden_descuento',
                'concepto'      => $concepto,
                'dias'          => 0,
                'monto'         => -$monto,
                'referencia_id' => $acr,
                'estado'        => 'activo',
                'created_at'    => now(),
                'updated_at'    => now(),
            ]);
        }
    }

    public function down(): void {}
};
