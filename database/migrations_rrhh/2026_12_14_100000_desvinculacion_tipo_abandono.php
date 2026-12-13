<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Abandono laboral como tipo propio de desvinculación (no es renuncia ni despido).
 * - El motivo ABANDONO pasa a tipo 'abandono' y los registros existentes con ese motivo también.
 * - Cierra periodos de prueba que siguen "en_prueba" de personas que ya salieron.
 */
return new class extends Migration
{
    public function up(): void
    {
        $db = DB::connection('rrhh');
        if (!Schema::connection('rrhh')->hasTable('motivos_desvinculacion')) return;

        $motivoId = $db->table('motivos_desvinculacion')->where('codigo', 'ABANDONO')->value('id');
        if ($motivoId) {
            $db->table('motivos_desvinculacion')->where('id', $motivoId)
                ->update(['tipo' => 'abandono', 'nombre' => 'Abandono Laboral', 'updated_at' => now()]);
            $db->table('desvinculaciones')->where('motivo_id', $motivoId)
                ->update(['tipo' => 'abandono', 'updated_at' => now()]);
        }

        if (Schema::connection('rrhh')->hasTable('periodos_prueba')) {
            $salidas = $db->table('desvinculaciones')
                ->where('fecha_efectiva', '<=', now()->toDateString())
                ->where(fn ($q) => $q->whereNull('estado')
                    ->orWhereNotIn('estado', ['pendiente_gerencia_ops', 'retractada', 'rechazado']))
                ->orderBy('fecha_efectiva')
                ->get(['empleado_id', 'tipo']);
            foreach ($salidas as $s) {
                $db->table('periodos_prueba')
                    ->where('empleado_id', $s->empleado_id)->where('estado', 'en_prueba')
                    ->update([
                        'estado'      => $s->tipo === 'renuncia' ? 'renuncia' : 'desvinculado',
                        'comentarios' => $s->tipo === 'abandono' ? 'Abandono laboral' : ucfirst($s->tipo),
                        'aud_usuario' => 'migracion:tipo-abandono',
                        'updated_at'  => now(),
                    ]);
            }
        }
    }

    public function down(): void
    {
        $db = DB::connection('rrhh');
        $motivoId = $db->table('motivos_desvinculacion')->where('codigo', 'ABANDONO')->value('id');
        if ($motivoId) {
            $db->table('motivos_desvinculacion')->where('id', $motivoId)->update(['tipo' => 'despido', 'nombre' => 'Abandono de Puesto']);
            $db->table('desvinculaciones')->where('motivo_id', $motivoId)->update(['tipo' => 'despido']);
        }
    }
};
