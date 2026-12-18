<?php

namespace App\Services\RRHH;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Mantiene alineadas las unidades del organigrama (departamentos) con el catálogo de sucursales.
 * Una unidad de restaurante sin sucursal no aparece en traslados, plazas, planilla ni propinas.
 */
class SucursalUnidadService
{
    /** Una unidad cuyo nombre empieza con RESTAURANTE debe tener su sucursal. */
    public static function requiereSucursal(?string $nombre): bool
    {
        return (bool) preg_match('/^\s*RESTAURANTE\b/iu', (string) $nombre);
    }

    /**
     * Crea una sucursal con el nombre de la unidad (o devuelve la que ya existe con ese nombre).
     * Copia el tipo de sucursal de una unidad hermana que ya tenga sucursal.
     */
    public static function crearParaUnidad(string $nombre, string $codigoUnidad, ?int $parentId, ?string $usuario = null): int
    {
        $db = DB::connection('pgsql');
        $nombre = mb_strtoupper(trim($nombre));

        $existente = $db->table('sucursales')->whereRaw('UPPER(TRIM(nombre)) = ?', [$nombre])->value('id');
        if ($existente) return (int) $existente;

        // Sucursal de referencia: la de una unidad hermana, o cualquier restaurante
        $refId = $parentId
            ? $db->table('departamentos')->where('parent_id', $parentId)->whereNotNull('sucursal_id')->value('sucursal_id')
            : null;
        $ref = $db->table('sucursales')->where('id', $refId ?: 0)->first()
            ?? $db->table('sucursales')->where('nombre', 'ilike', 'RESTAURANTE%')->orderBy('id')->first();

        // Código único: SUC-<parte final del código de la unidad>
        $base = 'SUC-' . strtoupper(preg_replace('/^[A-Z]+_/', '', strtoupper($codigoUnidad)));
        $codigo = $base;
        for ($i = 2; $db->table('sucursales')->where('codigo', $codigo)->exists(); $i++) $codigo = $base . $i;

        $fila = ['codigo' => $codigo, 'nombre' => $nombre, 'created_at' => now(), 'updated_at' => now()];
        foreach (['pais', 'tipo', 'tipo_sucursal_id'] as $c) {
            if ($ref && Schema::connection('pgsql')->hasColumn('sucursales', $c)) $fila[$c] = $ref->$c;
        }
        if (Schema::connection('pgsql')->hasColumn('sucursales', 'activa')) $fila['activa'] = true;
        if ($usuario && Schema::connection('pgsql')->hasColumn('sucursales', 'aud_usuario')) $fila['aud_usuario'] = $usuario;

        $id = (int) $db->table('sucursales')->insertGetId($fila);
        Log::info("Sucursal {$codigo} «{$nombre}» creada para la unidad {$codigoUnidad}");
        return $id;
    }

    /**
     * Pone la sucursal de la unidad a sus colaboradores activos que tengan otra.
     * Devuelve los códigos de colaborador que cambiaron.
     */
    public static function sincronizarColaboradores(int $departamentoId, ?int $soloEmpleadoId = null): array
    {
        $db = DB::connection('pgsql');
        $dep = $db->table('departamentos')->where('id', $departamentoId)->first(['nombre', 'sucursal_id']);
        // Solo restaurantes: en áreas corporativas la sucursal de la persona no depende de la unidad
        if (! $dep || ! $dep->sucursal_id || ! self::requiereSucursal($dep->nombre)) return [];
        $sucursalId = $dep->sucursal_id;

        $q = $db->table('empleados')
            ->where('departamento_id', $departamentoId)
            ->where('activo', true)
            ->where(fn ($w) => $w->whereNull('sucursal_id')->orWhere('sucursal_id', '!=', $sucursalId));
        if ($soloEmpleadoId) $q->where('id', $soloEmpleadoId);

        $codigos = $q->pluck('codigo')->all();
        if ($codigos) {
            (clone $q)->update(['sucursal_id' => $sucursalId, 'updated_at' => now()]);
            Log::info("Unidad {$departamentoId}: sucursal {$sucursalId} aplicada a " . implode(',', $codigos));
        }
        return $codigos;
    }
}
