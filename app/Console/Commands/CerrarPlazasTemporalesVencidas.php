<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * php artisan rrhh:cerrar-plazas-temporales
 *
 * La plaza temporal es el tiempo (presupuesto) que se puede contratar en ella,
 * independiente del contrato de la persona: si alguien sale antes, la plaza sigue
 * disponible hasta su fecha de fin. Al pasar la fecha de fin, si está vacante, se inactiva.
 * Si todavía está ocupada se deja (la auditoría la marca como vencida) y se cierra
 * cuando quede vacante.
 */
class CerrarPlazasTemporalesVencidas extends Command
{
    protected $signature = 'rrhh:cerrar-plazas-temporales {--dry-run}';
    protected $description = 'Inactiva plazas temporales vacantes cuya fecha de fin ya pasó.';

    public function handle(): int
    {
        $hoy = now()->toDateString();
        $plazas = DB::connection('pgsql')->table('plazas as p')
            ->leftJoin('empleados as e', function ($j) { $j->on('e.plaza_id', '=', 'p.id')->where('e.activo', true); })
            ->where('p.activo', true)
            ->whereNotNull('p.fecha_fin')->where('p.fecha_fin', '<', $hoy)
            ->whereNull('e.id')
            ->pluck('p.codigo', 'p.id');

        foreach ($plazas as $id => $codigo) {
            $this->line("  → {$codigo}");
            if ($this->option('dry-run')) continue;
            DB::connection('pgsql')->table('plazas')->where('id', $id)->update([
                'activo' => false, 'estado' => 'vacante',
                'aud_usuario' => 'sistema:cerrar-plazas-temporales', 'updated_at' => now(),
            ]);
            Log::channel('daily')->info('rrhh:cerrar-plazas-temporales', ['plaza_id' => $id, 'codigo' => $codigo]);
        }
        $this->info("Plazas temporales cerradas: {$plazas->count()}");
        return 0;
    }
}
