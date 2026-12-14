<?php

namespace App\Console\Commands;

use App\Services\RRHH\AccesoUsuarioService;
use Illuminate\Console\Command;

/** php artisan rrhh:activar-accesos — crea los accesos de ingresos directos cuyo día de ingreso llegó. */
class ActivarAccesosProgramados extends Command
{
    protected $signature   = 'rrhh:activar-accesos';
    protected $description = 'Crea usuario y envía bienvenida a ingresos directos el día de su ingreso.';

    public function handle(AccesoUsuarioService $svc): int
    {
        $n = $svc->procesarProgramados();
        $this->info("Accesos creados: {$n}");
        return 0;
    }
}
