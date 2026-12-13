<?php

use App\Http\Controllers\Api\RRHH\PlanillasController;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Una sola vez: pagos de vacaciones activos de planillas cerradas que no quedaron en el histórico
 * (movimientos agregados a mano sin fecha, p. ej. Q2 nov-2026). Se usa el aniversario del año.
 */
return new class extends Migration
{
    protected $connection = 'rrhh';

    public function up(): void
    {
        $rr = DB::connection('rrhh');
        $movs = $rr->table('planilla_movimientos as m')
            ->join('planillas as p', 'p.id', '=', 'm.planilla_id')
            ->where('p.estado', 'cerrada')->where('m.tipo', 'pago_vacaciones')->where('m.estado', 'activo')
            ->get(['m.id', 'm.planilla_id', 'm.empleado_id', 'm.fecha_inicio', 'm.monto', 'p.anio', 'p.fecha_fin']);

        foreach ($movs as $m) {
            $fecha = $m->fecha_inicio ?: PlanillasController::aniversarioEnAnio((int) $m->empleado_id, (int) $m->anio, $m->fecha_fin);
            if (!$m->fecha_inicio) {
                $rr->table('planilla_movimientos')->where('id', $m->id)->update(['fecha_inicio' => $fecha, 'fecha_fin' => $fecha]);
            }
            $existe = $rr->table('historico_pago_vacaciones')->where('empleado_id', $m->empleado_id)->where('fecha_aniversario', $fecha)->exists();
            if ($existe) continue;
            $salBase = $rr->table('planilla_lineas')->where('planilla_id', $m->planilla_id)->where('empleado_id', $m->empleado_id)->value('salario_base') ?? 0;
            $rr->table('historico_pago_vacaciones')->insert([
                'empleado_id' => $m->empleado_id, 'planilla_id' => $m->planilla_id, 'fecha_aniversario' => $fecha,
                'salario_base' => $salBase, 'monto' => $m->monto, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void {}
};
