<?php

namespace App\Console\Commands;

use App\Services\RRHH\TrasladoService;
use Illuminate\Console\Command;

class AplicarTrasladosPendientes extends Command
{
    protected $signature   = 'rrhh:aplicar-traslados';
    protected $description = 'Aplica al empleado los traslados aprobados cuya fecha_efectiva ya llegó';

    public function handle(): int
    {
        $n = TrasladoService::aplicarVencidos();
        $this->info("Traslados aplicados: {$n}");
        return 0;
    }
}
