<?php
require __DIR__ . '/../vendor/autoload.php';
$app    = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$svc     = app(App\Services\RRHH\PlanillaSalariosService::class);
$planilla = App\Models\RRHH\Planilla::findOrFail(11);
$svc->recalcularTotalesPlanilla($planilla);
echo "Totales de planilla_id=11 recalculados.\n";
