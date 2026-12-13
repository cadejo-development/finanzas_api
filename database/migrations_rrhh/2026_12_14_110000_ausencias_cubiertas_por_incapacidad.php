<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * La incapacidad prevalece sobre la falta: marca como cubiertas las ausencias injustificadas
 * registradas en días que tienen incapacidad (antes solo se marcaban las ISSS de ≤ 3 días).
 */
return new class extends Migration
{
    public function up(): void
    {
        $db = DB::connection('rrhh');
        $aus = $db->table('ausencias_injustificadas')->whereNull('cubierta_por_incapacidad_id')
            ->where('fecha', '>=', '2026-10-01')->get(['id', 'empleado_id', 'fecha']);
        foreach ($aus as $a) {
            $incId = $db->table('incapacidades')->where('empleado_id', $a->empleado_id)
                ->where('fecha_inicio', '<=', $a->fecha)->where('fecha_fin', '>=', $a->fecha)->value('id');
            if ($incId) {
                $db->table('ausencias_injustificadas')->where('id', $a->id)
                    ->update(['cubierta_por_incapacidad_id' => $incId, 'aud_usuario' => 'migracion:incapacidad-prevalece']);
            }
        }
    }

    public function down(): void {}
};
