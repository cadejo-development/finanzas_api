<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Un solo nombre por restaurante en todo el portal (decisión RRHH 15/12/2026):
 *   Casa Guirola / Mansión / Mansión Guirola  -> RESTAURANTE MANSIÓN  (sucursal 11, SUC-GU)
 *   Huizúcar / Montaña / Cadejo Montaña       -> RESTAURANTE MONTAÑA  (sucursal 9,  SUC-HZ)
 * Los ids y códigos no cambian (BRILO y compras se enlazan por id/código).
 */
return new class extends Migration
{
    public function up(): void
    {
        $db = DB::connection('pgsql');
        $mapa = [
            11 => ['nombre' => 'RESTAURANTE MANSIÓN', 'unidades' => ['Mansión (Casa Guirola)', 'Casa Guirola', 'Mansión', 'Mansion', 'Mansión Guirola']],
            9  => ['nombre' => 'RESTAURANTE MONTAÑA', 'unidades' => ['Montaña (Huizúcar)', 'Huizúcar', 'Huizucar', 'Montaña', 'Cadejo Montaña']],
        ];
        foreach ($mapa as $sucId => $m) {
            $db->table('sucursales')->where('id', $sucId)->update(['nombre' => $m['nombre'], 'updated_at' => now()]);
            // Texto de ubicación en las plazas
            $db->table('plazas')->whereIn('sucursal_unidad', $m['unidades'])
                ->update(['sucursal_unidad' => $m['nombre'], 'updated_at' => now()]);
            // Plazas del departamento del restaurante sin ubicación escrita
            $db->table('plazas')
                ->whereIn('departamento_id', $db->table('departamentos')->where('nombre', $m['nombre'])->pluck('id'))
                ->where(fn ($q) => $q->whereNull('sucursal_unidad')->orWhere('sucursal_unidad', ''))
                ->update(['sucursal_unidad' => $m['nombre'], 'updated_at' => now()]);
            // Copia en la base RRHH, si existe
            try {
                DB::connection('rrhh')->table('sucursales')->where('id', $sucId)->update(['nombre' => $m['nombre']]);
            } catch (\Throwable) {}
        }
    }

    public function down(): void
    {
        DB::connection('pgsql')->table('sucursales')->where('id', 11)->update(['nombre' => 'RESTAURANTE CASA GUIROLA']);
        DB::connection('pgsql')->table('sucursales')->where('id', 9)->update(['nombre' => 'RESTAURANTE HUIZUCAR']);
    }
};
