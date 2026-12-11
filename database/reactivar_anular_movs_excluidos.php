<?php
/**
 * Simula el flujo reactivar→anular que hace el portal para 3 empleados
 * excluidos de Q2 Nov 2026 cuyos movimientos fueron anulados vía script.
 * Llama a ajustarLineaTrasMov (private) via Reflection para garantizar
 * que la lógica es idéntica a la del endpoint del portal.
 *
 * Uso: php database/reactivar_anular_movs_excluidos.php [--apply]
 */
require __DIR__ . '/../vendor/autoload.php';
$app    = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Http\Controllers\Api\RRHH\PlanillasController;
use App\Models\RRHH\PlanillaMovimiento;
use App\Models\RRHH\Planilla;
use App\Services\RRHH\PlanillaSalariosService;

$apply = in_array('--apply', $argv);

echo "\n=== REACTIVAR→ANULAR MOVS EXCLUIDOS Q2 NOV 2026 ===\n";
echo "Modo: " . ($apply ? "⚡ APLICANDO" : "👁 SOLO LECTURA") . "\n\n";

// Movimientos anulados vía script directo (mismo que hizo el usuario manualmente para 2181)
// id → descripción
$movs = [
    55960 => '1810 Diego Bolaños — Otros Desc $41.25',
    56075 => '2563 Kevin Granados — Otros Desc $38.75',
    56064 => '2631 Nelson Serrano — Otros Desc $32.50',
];

$planillaId = 11;
$planilla   = Planilla::findOrFail($planillaId);

$controller = app(PlanillasController::class);
$svc        = app(PlanillaSalariosService::class);

$ref = new ReflectionMethod(PlanillasController::class, 'ajustarLineaTrasMov');
$ref->setAccessible(true);

foreach ($movs as $movId => $desc) {
    $mov = PlanillaMovimiento::findOrFail($movId);
    $eid = $mov->empleado_id;

    echo "  id=$movId — $desc (empleado_id=$eid)\n";

    if ($apply) {
        // 1. Reactivar
        $mov->update(['estado' => 'activo']);
        $ref->invoke($controller, $planillaId, $eid);
        echo "    ✓ reactivado y recalculado\n";

        // 2. Re-anular
        $mov->update(['estado' => 'anulado']);
        $ref->invoke($controller, $planillaId, $eid);
        echo "    ✓ anulado y recalculado\n";
    } else {
        echo "    (dry-run) reactivaría → recalcularía → anularía → recalcularía\n";
    }
    echo "\n";
}

if ($apply) {
    $svc->recalcularTotalesPlanilla($planilla->fresh());
    echo "✅ Totales de planilla recalculados.\n";
} else {
    echo "⚠️  Pasa --apply para ejecutar.\n";
}
