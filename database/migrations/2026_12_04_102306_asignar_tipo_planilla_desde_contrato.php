<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Asigna empleado_tipo_planilla a empleados existentes que no lo tienen,
 * usando el tipo de contrato activo como referencia:
 *   SERV-PROF / INDEF-SP / TEMP-SP  → honorarios    (id=2)
 *   INDEFINIDO / INDEF-SAL / TEMP-SAL → salarios    (id=1)
 */
return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        $mapa = [
            'SERV-PROF'  => 2,
            'INDEFINIDO' => 1,
            'INDEF-SAL'  => 1,
            'INDEF-SP'   => 2,
            'TEMP-SAL'   => 1,
            'TEMP-SP'    => 2,
        ];

        // Empleados activos que aún no tienen tipo de planilla asignado
        $sinPlanilla = DB::connection('pgsql')
            ->table('empleados as e')
            ->leftJoin('empleado_tipo_planilla as etp', 'etp.empleado_id', '=', 'e.id')
            ->whereNull('etp.id')
            ->where('e.activo', true)
            ->pluck('e.id')
            ->all();

        if (empty($sinPlanilla)) {
            return;
        }

        // Contrato más reciente de cada empleado (estado activo o firmado)
        $contratos = DB::connection('rrhh')
            ->table('contratos_empleado as ce')
            ->join('tipos_contrato as tc', 'tc.id', '=', 'ce.tipo_contrato_id')
            ->whereIn('ce.empleado_id', $sinPlanilla)
            ->whereIn('ce.estado', ['activo', 'firmado'])
            ->orderByDesc('ce.fecha_inicio')
            ->select('ce.empleado_id', 'tc.codigo', 'ce.fecha_inicio')
            ->get()
            ->unique('empleado_id'); // queda el más reciente por empleado

        $ahora = now();
        $insertados = 0;

        foreach ($contratos as $c) {
            $planillaId = $mapa[$c->codigo] ?? null;
            if (!$planillaId) continue;

            DB::connection('pgsql')->table('empleado_tipo_planilla')->insertOrIgnore([
                'empleado_id'      => $c->empleado_id,
                'tipo_planilla_id' => $planillaId,
                'fecha_inicio'     => $c->fecha_inicio,
                'fecha_fin'        => null,
                'created_at'       => $ahora,
                'updated_at'       => $ahora,
            ]);
            $insertados++;
        }

        echo "  → Planilla asignada a {$insertados} empleados desde contrato.\n";
    }

    public function down(): void
    {
        // No revertir — podría eliminar asignaciones manuales posteriores
    }
};
