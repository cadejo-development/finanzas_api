<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\RRHH\CambiosSalarialesController;
use Illuminate\Console\Command;

class AplicarCambiosSalariales extends Command
{
    protected $signature   = 'rrhh:aplicar-cambios-salariales';
    protected $description = 'Aplica al salario las nivelaciones y aumentos aprobados por Finanzas cuya fecha efectiva ya llegó';

    public function handle(): int
    {
        $n = app(CambiosSalarialesController::class)->aplicarProgramados();
        $this->info("Cambios salariales aplicados: {$n}");
        return 0;
    }
}
