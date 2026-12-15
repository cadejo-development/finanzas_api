<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** RRHH 15/12/2026: en Contabilidad mandan los puestos nuevos del catálogo (Cuentas por Cobrar / por Pagar). */
return new class extends Migration
{
    public function up(): void
    {
        $db = DB::connection('pgsql');
        foreach (['CONACG001-26', 'CONAIN002-25'] as $cod) {
            $p = $db->table('plazas as p')->join('cargos as c', 'c.id', '=', 'p.cargo_id')
                ->where('p.codigo', $cod)->first(['p.id', 'c.nombre']);
            if ($p) $db->table('plazas')->where('id', $p->id)->update(['puesto' => $p->nombre, 'updated_at' => now()]);
        }
    }

    public function down(): void {}
};
