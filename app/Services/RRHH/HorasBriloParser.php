<?php

namespace App\Services\RRHH;

use Illuminate\Http\UploadedFile;

/**
 * Lee las horas extras diurnas y nocturnas por código desde el Excel de planilla de BRILO
 * (salarios u honorarios: columnas "Código", "Hrs. Ext. Diurnas", "Horas Nocturnas")
 * o desde una plantilla simple con "Código", "Horas extras", "Horas nocturnas".
 */
class HorasBriloParser
{
    /** @return array{0: array<string, array{ext: float, noct: float}>, 1: ?string} [filas por código, error] */
    public static function leer(UploadedFile $archivo): array
    {
        try {
            $path   = $archivo->getRealPath();
            $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($path);
            if ($reader instanceof \PhpOffice\PhpSpreadsheet\Reader\Csv) {
                $primera = (string) fgets(fopen($path, 'r'));
                $reader->setDelimiter(substr_count($primera, ';') > substr_count($primera, ',') ? ';' : ',');
            }
            $reader->setReadDataOnly(true);
            $rows = $reader->load($path)->getSheet(0)->toArray(null, true, false, false);
        } catch (\Throwable $e) {
            return [[], 'No se pudo leer el archivo: ' . $e->getMessage()];
        }

        $norm = function ($s) {
            $s = strtr(mb_strtolower((string) $s), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']);
            return trim(preg_replace('/[^a-z]+/', ' ', $s));
        };
        $colCod = $colExt = $colNoct = null; $enc = null;
        foreach (array_slice($rows, 0, 10, true) as $idx => $r) {
            $colCod = $colExt = $colNoct = null;
            foreach ($r as $c => $v) {
                $h = $norm($v);
                if ($colCod === null && in_array($h, ['codigo', 'cod', 'codigo empleado'], true)) $colCod = $c;
                // La primera coincidencia es la de HORAS (en BRILO las columnas de montos vienen después)
                if ($colExt === null && in_array($h, ['hrs ext diurnas', 'horas extras', 'horas extras diurnas', 'hrs extras', 'extras'], true)) $colExt = $c;
                if ($colNoct === null && in_array($h, ['horas nocturnas', 'hrs nocturnas', 'nocturnas', 'nocturnidades'], true)) $colNoct = $c;
            }
            if ($colCod !== null && ($colExt !== null || $colNoct !== null)) { $enc = $idx; break; }
        }
        if ($enc === null) {
            return [[], 'No encontré las columnas "Código", "Hrs. Ext. Diurnas" y "Horas Nocturnas".'];
        }

        $num = fn ($v) => round((float) str_replace([',', ' '], ['', ''], (string) $v), 2);
        $out = [];
        foreach (array_slice($rows, $enc + 1) as $r) {
            $cod = ltrim(preg_replace('/\.0+$/', '', trim((string) ($r[$colCod] ?? ''))), '0');
            if ($cod === '' || !ctype_digit($cod)) continue; // totales, filas en blanco
            $out[$cod] = [
                'ext'  => $colExt !== null ? $num($r[$colExt] ?? 0) : 0.0,
                'noct' => $colNoct !== null ? $num($r[$colNoct] ?? 0) : 0.0,
            ];
        }
        if (!$out) return [[], 'El archivo no tiene filas con código.'];
        return [$out, null];
    }
}
