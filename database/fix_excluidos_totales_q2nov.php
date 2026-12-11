<?php
/**
 * Corrige otros_descuentos / total_descuentos_empleado / salario_neto
 * para los 4 empleados EXCLUIDOS de planilla_id=11 (Q2 Nov 2026) cuyos
 * movimientos de orden_descuento se anularon vía script directo de DB.
 *
 * Solo toca los campos derivados de otros_descuentos; AFP/ISSS/ISR no se
 * modifican porque el empleado está excluido del recalc general.
 *
 * Uso: php database/fix_excluidos_totales_q2nov.php [--apply]
 */
require __DIR__ . '/../vendor/autoload.php';
$app    = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use Illuminate\Support\Facades\DB;

$apply   = in_array('--apply', $argv);
$codigos = ['2181', '1810', '2563', '2631'];

echo "\n=== FIX EXCLUIDOS TOTALES Q2 NOV 2026 (planilla_id=11) ===\n";
echo "Modo: " . ($apply ? "⚡ APLICANDO" : "👁 SOLO LECTURA") . "\n\n";

// Lineas (estado='excluido' — no filtrar por activo)
$lineas = DB::connection('rrhh')
    ->table('planilla_lineas as pl')
    ->join('empleados as e', 'e.id', '=', 'pl.empleado_id')
    ->where('pl.planilla_id', 11)
    ->whereIn('e.codigo', $codigos)
    ->select('pl.*', 'e.codigo')
    ->get()
    ->keyBy('codigo');

foreach ($codigos as $cod) {
    $l = $lineas->get($cod);
    if (!$l) {
        echo "  $cod — NO ENCONTRADO\n";
        continue;
    }

    echo "  $cod (linea_id={$l->id}, estado={$l->estado})\n";

    // Movimientos activos de orden_descuento (montos negativos → ABS igual que ajustarLineaTrasMov)
    $otrosDesc = (float) DB::connection('rrhh')
        ->table('planilla_movimientos')
        ->where('planilla_id', 11)
        ->where('empleado_id', $l->empleado_id)
        ->where('tipo', 'orden_descuento')
        ->where('estado', 'activo')
        ->selectRaw('COALESCE(SUM(ABS(monto)), 0) as total')
        ->value('total');

    $afp   = (float) $l->afp_empleado;
    $isss  = (float) $l->isss_empleado;
    $renta = (float) $l->renta;

    $newTotalDesc = round($afp + $isss + $renta + $otrosDesc, 2);

    // Total gravado = todo lo que genera ingreso (igual que ajustarLineaTrasMov)
    $totalGravado = round(
        (float) $l->salario_proporcional +
        (float) ($l->bonificaciones ?? 0) +
        (float) ($l->monto_horas_extras ?? 0) +
        (float) ($l->monto_nocturnidades ?? 0) +
        (float) ($l->salario_asueto ?? 0) +
        (float) ($l->vacaciones ?? 0) +
        (float) ($l->comisiones ?? 0),
        2
    );
    $otrosIngresos = (float) ($l->otros_ingresos ?? 0);
    $newNeto = round($totalGravado + $otrosIngresos - $newTotalDesc, 2);

    echo "    otros_desc:   {$l->otros_descuentos} → $otrosDesc\n";
    echo "    total_desc:   {$l->total_descuentos_empleado} → $newTotalDesc\n";
    echo "    salario_neto: {$l->salario_neto} → $newNeto\n";

    if ($apply) {
        DB::connection('rrhh')
            ->table('planilla_lineas')
            ->where('id', $l->id)
            ->update([
                'otros_descuentos'          => $otrosDesc,
                'total_descuentos_empleado' => $newTotalDesc,
                'salario_neto'              => $newNeto,
                'updated_at'                => now(),
            ]);
        echo "    ✓ actualizado\n";
    }
    echo "\n";
}

if (!$apply) {
    echo "⚠️  Pasa --apply para aplicar los cambios.\n";
} else {
    echo "✅ Hecho.\n";
}
