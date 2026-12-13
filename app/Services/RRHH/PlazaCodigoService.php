<?php

namespace App\Services\RRHH;

use Illuminate\Support\Facades\DB;

/**
 * Códigos de plaza.
 *  Permanente: {PREFIJO}{NNN}-{AA}        ej. BODMOT002-26
 *  Temporal:   TEMP-{PREFIJO}{NNN}-{AA}   ej. TEMP-BODMOT001-26
 * El correlativo de temporales reinicia cada año, así se cuentan las plazas temporales dadas por año.
 */
class PlazaCodigoService
{
    private const SKIP = ['DE', 'DEL', 'LA', 'EL', 'Y', 'A', 'EN', 'POR', 'CON', 'LOS', 'LAS'];

    public function prefijo(?int $cargoId, ?int $dptoId): string
    {
        // Heredar el prefijo de las plazas permanentes del mismo puesto y departamento
        $codigos = DB::connection('pgsql')->table('plazas')
            ->where('cargo_id', $cargoId)
            ->when($dptoId, fn ($q) => $q->where('departamento_id', $dptoId))
            ->whereNotNull('codigo')->where('codigo', 'not like', 'TEMP-%')
            ->orderBy('id')->pluck('codigo');
        foreach ($codigos as $c) {
            if (preg_match('/^([A-Z0-9]+?)(\d{3})-\d{2}$/i', $c, $m)) return strtoupper($m[1]);
        }

        $dpto = $dptoId ? DB::connection('pgsql')->table('departamentos')->where('id', $dptoId)->value('codigo') : '';
        $dpto = substr(strtoupper(preg_replace('/[^A-Z0-9]/i', '', $dpto ?? '')), 0, 3);
        $cargo = $cargoId ? DB::connection('pgsql')->table('cargos')->where('id', $cargoId)->value('nombre') : 'PLZ';
        $pal = array_values(array_filter(explode(' ', strtoupper($cargo ?? 'PLZ')),
            fn ($p) => $p !== '' && !in_array($p, self::SKIP)));
        $abrev = count($pal) === 1 ? substr($pal[0], 0, 3) : substr(implode('', array_map(fn ($p) => $p[0], $pal)), 0, 3);
        return $dpto . $abrev;
    }

    /** Fija: {PREFIJO}{NNN}-{AA}; el correlativo sigue al mayor existente del prefijo. */
    public function permanente(?int $cargoId, ?int $dptoId, ?string $fecha = null): string
    {
        $aa = date('y', $fecha ? strtotime($fecha) : time());
        $pref = $this->prefijo($cargoId, $dptoId);
        $max = 0;
        $codigos = DB::connection('pgsql')->table('plazas')->where('codigo', 'like', $pref . '%')->pluck('codigo');
        foreach ($codigos as $c) {
            if (preg_match('/^' . preg_quote($pref, '/') . '(\d{3})-\d{2}$/', $c, $m)) $max = max($max, (int) $m[1]);
        }
        return $pref . str_pad($max + 1, 3, '0', STR_PAD_LEFT) . '-' . $aa;
    }

    public function temporal(?int $cargoId, ?int $dptoId, ?string $fecha = null): string
    {
        $aa = date('y', $fecha ? strtotime($fecha) : time());
        $pref = 'TEMP-' . $this->prefijo($cargoId, $dptoId);
        $max = 0;
        $codigos = DB::connection('pgsql')->table('plazas')
            ->where('codigo', 'like', $pref . '%-' . $aa)->pluck('codigo');
        foreach ($codigos as $c) {
            if (preg_match('/^' . preg_quote($pref, '/') . '(\d{3})-' . $aa . '$/', $c, $m)) $max = max($max, (int) $m[1]);
        }
        return $pref . str_pad($max + 1, 3, '0', STR_PAD_LEFT) . '-' . $aa;
    }
}
