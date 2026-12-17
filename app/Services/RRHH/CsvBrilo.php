<?php

namespace App\Services\RRHH;

/**
 * CSV para los importadores de BRILO: separado por comas, SIN comillas, CRLF y ANSI (Windows-1252).
 * Como no lleva comillas, en los textos se quitan comillas, comas y saltos de línea para no correr columnas.
 */
class CsvBrilo
{
    public static function armar(array $filas): string
    {
        $lineas = [];
        foreach ($filas as $f) {
            $lineas[] = implode(',', array_map(fn ($v) => self::campo($v), $f));
        }
        return mb_convert_encoding(implode("\r\n", $lineas) . "\r\n", 'Windows-1252', 'UTF-8');
    }

    private static function campo($v): string
    {
        $s = str_replace(['"', ',', ';', "\r", "\n", "\t"], ['', ' ', ' ', ' ', ' ', ' '], (string) $v);
        return trim(preg_replace('/ {2,}/', ' ', $s));
    }
}
