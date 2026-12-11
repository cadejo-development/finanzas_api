<?php
/**
 * Recalcula planilla_lineas de Q2 Noviembre 2026 (planilla_id=11)
 * usando los servicios del servidor con precarga en batch.
 *
 * Uso: php database/recalc_q2nov_manual.php [--apply]
 */
require __DIR__ . '/../vendor/autoload.php';
$app    = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use Illuminate\Support\Facades\DB;

$apply = in_array('--apply', $argv);
$calc  = app(\App\Services\RRHH\PlanillaCalculatorService::class);
$svc   = app(\App\Services\RRHH\PlanillaSalariosService::class);

echo "\n=== RECALC Q2 NOV 2026 (planilla_id=11) ===\n";
echo "Modo: " . ($apply ? "⚡ APLICANDO" : "👁 SOLO LECTURA") . "\n\n";

// Empleados con diffs conocidos (ISR acumulado, otros_desc, vacaciones)
// Excluye empleados IPSFA/sinPension que el script no puede calcular correctamente
$SOLO_CODIGOS = [
    // ISR acumulado mensual (causa principal)
    '1035','1401','1635','1703','1708',
    '1824','2187','2213','2277','2280',
    '2347','2353','2416','2563','2689','2701',
    // otros_descuentos sobrantes
    '1810','2181','2631',
    // asueto sobrante (el movimiento 56918 se anula antes de correr este script)
    '2337',
    // ISSS/AFP diff menor
    '2695','2700',
];

// ── Precarga en batch ────────────────────────────────────────────────────────

// 1. Líneas activas (solo los empleados objetivo)
$lineas = DB::connection('rrhh')
    ->table('planilla_lineas as pl')
    ->join('empleados as e', 'e.id', '=', 'pl.empleado_id')
    ->where('pl.planilla_id', 11)->where('pl.estado', 'activo')
    ->whereIn('e.codigo', $SOLO_CODIGOS)
    ->select('pl.*', 'e.codigo')
    ->get()->keyBy('empleado_id');

$empIds = $lineas->keys()->toArray();

// 2. Datos de empleados desde core (salario_base, es_pensionado)
$empCore = DB::connection('pgsql')
    ->table('empleados')->whereIn('id', $empIds)
    ->select('id', 'salario_base', 'es_pensionado')
    ->get()->keyBy('id');

// 3. Datos de Q1 por empleado (ISSS + renta acumulada)
$q1DataMap = DB::connection('rrhh')
    ->table('planilla_lineas as pl')
    ->join('planillas as p', 'p.id', '=', 'pl.planilla_id')
    ->whereIn('pl.empleado_id', $empIds)
    ->where('p.anio', 2026)->where('p.mes', 11)->where('p.quincena', 1)
    ->where('p.tipo_planilla', 'salarios')->where('pl.estado', 'activo')
    ->selectRaw("pl.empleado_id, pl.isss_empleado, pl.renta,
        (pl.salario_proporcional
         + COALESCE(pl.bonificaciones,0)
         + COALESCE(pl.monto_horas_extras,0)
         + COALESCE(pl.monto_nocturnidades,0)
         + COALESCE(pl.salario_asueto,0)
         + COALESCE(pl.vacaciones,0)
         + COALESCE(pl.comisiones,0)
         + COALESCE(pl.otros_ingresos,0)
         - pl.afp_empleado - pl.isss_empleado) AS base_renta_q1")
    ->get()->keyBy('empleado_id');
$isssQ1Map = $q1DataMap; // alias para compatibilidad

// 4. Movimientos activos de la planilla
$todosMovs = DB::connection('rrhh')
    ->table('planilla_movimientos')
    ->where('planilla_id', 11)->where('estado', 'activo')
    ->whereIn('empleado_id', $empIds)
    ->get()->groupBy('empleado_id');

// 5. Bonificaciones del período
$fechaIn  = '2026-11-16';
$fechaFin = '2026-11-30';
$bonifMap = $svc->getBonificacionesMap($empIds, \Carbon\Carbon::parse($fechaIn), \Carbon\Carbon::parse($fechaFin));

// ── Recalcular por empleado ──────────────────────────────────────────────────
$cambiados = 0;

foreach ($lineas as $eid => $linea) {
    $emp = $empCore[$eid] ?? null;
    if (!$emp) continue;

    $salBase         = (float)$emp->salario_base;
    $esPensionado    = (bool)$emp->es_pensionado;
    $q1dat           = $q1DataMap[$eid] ?? null;
    $isssQ1          = (float)($q1dat->isss_empleado ?? 0.0);
    $baseRentaQ1     = $q1dat !== null ? (float)($q1dat->base_renta_q1 ?? 0.0) : null;
    $rentaQ1Paid     = $q1dat !== null ? (float)($q1dat->renta ?? 0.0) : null;
    $movs            = $todosMovs[$eid] ?? collect();

    $otrosDesc = 0.0; $montoExtras = 0.0; $horasExtras = 0.0;
    $montoNoct = 0.0; $horasNoct   = 0.0; $salAsueto   = 0.0;
    $diasAsueto = 0.0; $montoVacac = 0.0; $comisiones  = 0.0;
    $otrosIngresos = 0.0;

    foreach ($movs as $m) {
        switch ($m->tipo) {
            case 'orden_descuento': $otrosDesc    += abs((float)$m->monto); break;
            case 'horas_extras':    $horasExtras  += (float)$m->dias; $montoExtras += (float)$m->monto; break;
            case 'nocturnidad':     $horasNoct    += (float)$m->dias; $montoNoct   += (float)$m->monto; break;
            case 'asueto':
            case 'asueto_manual':
                if ((float)$m->dias > 0)  $diasAsueto += (float)$m->dias;
                if ((float)$m->monto > 0) $salAsueto  += (float)$m->monto;
                break;
            case 'pago_vacaciones': $montoVacac    += (float)$m->monto; break;
            case 'comision':        $comisiones    += (float)$m->monto; break;
            case 'otro_ingreso':    $otrosIngresos += (float)$m->monto; break;
        }
    }

    // Override de noct siempre gana
    if ($linea->horas_nocturnas_override !== null) {
        $horasNoct = (float)$linea->horas_nocturnas_override;
        $montoNoct = $horasNoct > 0 ? $svc->montoNocturnidades($salBase, $horasNoct) : 0.0;
    }

    // Bonificaciones del sistema
    $systemBonif = array_sum(array_column($bonifMap[$eid] ?? [], 'monto'));
    $totalBonif  = round($systemBonif, 2);

    $salProp      = (float)$linea->salario_proporcional;
    $totalGravado = round($salProp + $totalBonif + $salAsueto + $montoExtras + $montoNoct + $montoVacac + $comisiones, 2);

    $afpEmp    = $calc->calcularAFPEmpleado($totalGravado);
    $isssEmp   = $esPensionado ? 0.0 : $calc->calcularISSSEmpleado($totalGravado, $isssQ1);
    $baseRenta = round($totalGravado - $afpEmp - $isssEmp, 2);
    $renta     = ($baseRentaQ1 !== null && $rentaQ1Paid !== null)
        ? $calc->calcularRentaQ2($baseRenta, $baseRentaQ1, $rentaQ1Paid)
        : $calc->calcularRenta($baseRenta);

    $afpPat   = $calc->calcularAFPPatronal($totalGravado);
    $isssPat  = $esPensionado ? 0.0 : $calc->calcularISSSPatronal($totalGravado);
    $incaf    = $calc->calcularINCAF($totalGravado);
    $totalPat = round($afpPat + $isssPat + $incaf, 2);

    $totalDesc = round($afpEmp + $isssEmp + $renta + $otrosDesc, 2);
    $salNeto   = round($totalGravado + $otrosIngresos - $totalDesc, 2);
    $costoTotal = round($totalGravado + $otrosIngresos + $totalPat, 2);

    // Detectar diferencias
    $diffs = [];
    if (abs((float)$linea->isss_empleado - $isssEmp) > 0.004)   $diffs[] = "ISSS: {$linea->isss_empleado}→{$isssEmp}";
    if (abs((float)$linea->otros_descuentos - $otrosDesc) > 0.004) $diffs[] = "otros_desc: {$linea->otros_descuentos}→{$otrosDesc}";
    if (abs((float)$linea->salario_neto - $salNeto) > 0.004)    $diffs[] = "neto: {$linea->salario_neto}→{$salNeto}";

    if (empty($diffs)) continue;

    $cambiados++;
    echo "  " . str_pad($linea->codigo, 4) . "  " . implode('  ', $diffs) . "\n";

    if (!$apply) continue;

    DB::connection('rrhh')->table('planilla_lineas')
        ->where('planilla_id', 11)->where('empleado_id', $eid)->where('estado', 'activo')
        ->update([
            'afp_empleado'               => $afpEmp,
            'isss_empleado'              => $isssEmp,
            'renta'                      => $renta,
            'otros_descuentos'           => round($otrosDesc, 2),
            'total_descuentos_empleado'  => $totalDesc,
            'salario_neto'               => $salNeto,
            'afp_patronal'               => $afpPat,
            'isss_patronal'              => $isssPat,
            'insaforp_patronal'          => $incaf,
            'total_patronal'             => $totalPat,
            'costo_total'                => $costoTotal,
            'monto_horas_extras'         => round($montoExtras, 2),
            'horas_extras'               => round($horasExtras, 2),
            'monto_nocturnidades'        => round($montoNoct, 2),
            'horas_nocturnas'            => round($horasNoct, 2),
            'dias_asueto'                => round($diasAsueto, 2),
            'salario_asueto'             => round($salAsueto, 2),
            'vacaciones'                 => round($montoVacac, 2),
            'otros_ingresos'             => round($otrosIngresos, 2),
            'updated_at'                 => now(),
        ]);
    echo "    ✓ aplicado\n";
}

echo "\n" . str_repeat('═', 55) . "\n";
echo ($apply ? "✅ {$cambiados} líneas actualizadas." : "⚠️  {$cambiados} cambios pendientes. Pasa --apply para ejecutar.") . "\n";
