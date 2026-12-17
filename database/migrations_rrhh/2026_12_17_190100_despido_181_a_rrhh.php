<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Despido 181 (código 2779): se aprobó solo con el visto bueno de Gerencia de Operaciones (desde el correo),
 * antes de que el despido requiriera la aprobación final de RRHH. Se regresa a "Pendiente de RRHH"
 * conservando el visto bueno. Solo si sigue aprobado y aún no llegó su fecha efectiva.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::connection('rrhh')->hasColumn('desvinculaciones', 'ops_aprobado_en')) return;
        $d = DB::connection('rrhh')->table('desvinculaciones')->where('id', 181)->first();
        if (!$d || $d->tipo !== 'despido' || $d->estado !== 'aprobado') return;
        if (substr((string) $d->fecha_efectiva, 0, 10) < now('America/El_Salvador')->toDateString()) return;
        DB::connection('rrhh')->table('desvinculaciones')->where('id', 181)->update([
            'estado'              => 'pendiente_rrhh',
            'ops_aprobado_por_id' => $d->aprobado_por_id,
            'ops_aprobado_en'     => $d->aprobado_en,
            'aprobado_por_id'     => null,
            'aprobado_en'         => null,
            'updated_at'          => now(),
        ]);
    }

    public function down(): void {}
};
