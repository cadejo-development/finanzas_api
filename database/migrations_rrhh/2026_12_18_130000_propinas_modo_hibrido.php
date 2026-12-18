<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Propinas en modo híbrido:
 *  - Config por sucursal: puntos de tabla, escalón de venta y piso del valor del punto.
 *  - Propinas fijas por plaza o por persona (monto mensual, se restan de la bolsa).
 *  - Totales nuevos del período y el sobrante histórico pasa a ser el fondo de cada sucursal.
 */
return new class extends Migration
{
    public function up(): void
    {
        $rr = Schema::connection('rrhh');

        $rr->table('propina_config_sucursal', function (Blueprint $t) use ($rr) {
            if (!$rr->hasColumn('propina_config_sucursal', 'puntos_tabla'))   $t->decimal('puntos_tabla', 8, 2)->nullable();
            if (!$rr->hasColumn('propina_config_sucursal', 'escalon_venta'))  $t->decimal('escalon_venta', 10, 2)->default(1000);
            if (!$rr->hasColumn('propina_config_sucursal', 'pct_piso'))       $t->decimal('pct_piso', 5, 4)->default(0.80);
            if (!$rr->hasColumn('propina_config_sucursal', 'quincenas_piso')) $t->integer('quincenas_piso')->default(6);
        });

        $rr->table('propina_periodos', function (Blueprint $t) use ($rr) {
            foreach (['venta_sin_iva', 'venta_escalon', 'puntos_tabla', 'puntos_efectivos', 'valor_punto_piso', 'total_fijas'] as $c) {
                if (!$rr->hasColumn('propina_periodos', $c)) $t->decimal($c, 12, 4)->nullable();
            }
        });

        if (!$rr->hasTable('propina_fijas')) {
            $rr->create('propina_fijas', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('plaza_id')->nullable();
                $t->unsignedBigInteger('empleado_id')->nullable();
                $t->decimal('monto_mensual', 10, 2);
                $t->date('fecha_desde');
                $t->date('fecha_hasta')->nullable();
                $t->boolean('activo')->default(true);
                $t->string('motivo', 300)->nullable();
                $t->unsignedBigInteger('registrado_por')->nullable();
                $t->timestamps();
                $t->index('plaza_id');
                $t->index('empleado_id');
            });
        }

        // Puntos de tabla (Excel 2Q Nov 2026). Santa Rosa está cerrada.
        $tabla = ['%MANSI%' => 58, '%MONTA%' => 48.5, '%LIBERTAD%' => 25.25, '%AEROPUERTO 2%' => 24.25,
                  '%ZONA ROSA%' => 14.5, '%OPICO%' => 13.5, '%SANTA ELENA%' => 13.5, '%VENECIA%' => 12.5];
        foreach ($tabla as $patron => $puntos) {
            $ids = DB::connection('pgsql')->table('sucursales')->where('nombre', 'ilike', $patron)->pluck('id');
            if ($ids->count() === 1) {
                DB::connection('rrhh')->table('propina_config_sucursal')
                    ->where('sucursal_id', $ids->first())->whereNull('puntos_tabla')
                    ->update(['puntos_tabla' => $puntos, 'updated_at' => now()]);
            }
        }

        // El sobrante que ya traemos pasa a ser el fondo disponible de su sucursal
        DB::connection('rrhh')->table('propina_sobrantes')->where('estado', 'empresa')
            ->update([
                'estado'          => 'pendiente',
                'monto_pendiente' => DB::raw('monto_original - COALESCE(monto_distribuido, 0)'),
                'updated_at'      => now(),
            ]);
    }

    public function down(): void {}
};
