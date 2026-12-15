<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Plazas cuyo puesto escrito solo difiere del catálogo en mayúsculas, tildes o espacios:
 * se iguala al nombre del catálogo. Las diferencias de fondo (Runner/Mesero, etc.) no se tocan.
 */
return new class extends Migration
{
    public function up(): void
    {
        $n = fn($s) => mb_strtolower(preg_replace('/\s+/u', ' ', trim(strtr((string) $s,
            ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','Á'=>'a','É'=>'e','Í'=>'i','Ó'=>'o','Ú'=>'u','ñ'=>'n','Ñ'=>'n']))), 'UTF-8');
        $db = DB::connection('pgsql');
        $rows = $db->table('plazas as p')->join('cargos as c', 'c.id', '=', 'p.cargo_id')
            ->whereNotNull('p.puesto')->whereColumn('p.puesto', '<>', 'c.nombre')
            ->get(['p.id', 'p.puesto', 'c.nombre']);
        foreach ($rows as $r) {
            if ($n($r->puesto) === $n($r->nombre)) {
                $db->table('plazas')->where('id', $r->id)->update(['puesto' => $r->nombre, 'updated_at' => now()]);
            }
        }
    }

    public function down(): void {}
};
