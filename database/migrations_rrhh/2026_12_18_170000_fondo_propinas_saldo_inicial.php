<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Saldo inicial del fondo de propinas por sucursal (hoja SOBRANTE del Excel de propinas):
 * sobrante acumulado hasta octubre + diferencia de la 1Q de noviembre.
 * La 2Q de noviembre la calcula el portal y su sobrante entra al fondo al aprobarse.
 * Se registra con origen en el período 1Q Nov 2026 de cada sucursal; no se duplica.
 */
return new class extends Migration
{
    public function up(): void
    {
        $saldos = [
            '%AEROPUERTO 2%' => 177.25,
            '%MANSI%'        => 519.62,
            '%MONTA%'        => 3921.34,
            '%LIBERTAD%'     => 656.70,
            '%OPICO%'        => 140.74,
            '%VENECIA%'      => 2279.38,
            '%SANTA ELENA%'  => 555.96,
            '%ZONA ROSA%'    => 2905.54,
        ];

        foreach ($saldos as $patron => $monto) {
            try {
                $ids = DB::connection('pgsql')->table('sucursales')->where('nombre', 'ilike', $patron)->pluck('id');
                if ($ids->count() !== 1) { Log::warning('Fondo propinas: sucursal ambigua o inexistente', ['patron' => $patron]); continue; }
                $sucId = $ids->first();

                $periodoId = DB::connection('rrhh')->table('propina_periodos')
                    ->where('sucursal_id', $sucId)->where('anio', 2026)->where('mes', 11)->where('quincena', 1)->value('id');
                if (! $periodoId) { Log::warning('Fondo propinas: sin período 1Q Nov', ['sucursal' => $sucId]); continue; }

                $existe = DB::connection('rrhh')->table('propina_sobrantes')
                    ->where('sucursal_id', $sucId)->where('periodo_origen_id', $periodoId)->exists();
                if ($existe) continue;

                DB::connection('rrhh')->table('propina_sobrantes')->insert([
                    'sucursal_id'       => $sucId,
                    'periodo_origen_id' => $periodoId,
                    'monto_original'    => $monto,
                    'monto_distribuido' => 0,
                    'monto_pendiente'   => $monto,
                    'estado'            => 'pendiente',
                    'created_at'        => now(),
                    'updated_at'        => now(),
                ]);
            } catch (\Throwable $e) {
                Log::error('Fondo propinas: error cargando saldo inicial', ['patron' => $patron, 'error' => $e->getMessage()]);
            }
        }
    }

    public function down(): void {}
};
