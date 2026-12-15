<?php

namespace App\Console\Commands;

use App\Services\RRHH\PlazaHistorialService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * php artisan rrhh:inactivar-desvinculados
 *
 * Revisa todas las desvinculaciones (despidos y renuncias) cuya fecha_efectiva
 * sea hoy o anterior y cuyo empleado aún esté activo en la tabla "empleados"
 * (tabla core / pgsql), los marca como activo = false, limpia plaza_id y
 * libera la plaza (estado → 'vacante') si ningún otro activo la ocupa.
 *
 * Pensado para ejecutarse cada mañana (06:00) vía el scheduler de Laravel.
 */
class InactivarEmpleadosDesvinculados extends Command
{
    protected $signature = 'rrhh:inactivar-desvinculados
                            {--dry-run : Muestra los empleados que serían inactivados sin hacer nada}';

    protected $description = 'Inactiva empleados cuya fecha efectiva de desvinculación ya llegó.';

    /** Regla: ningún empleado inactivo puede mantener una plaza ocupada. */
    private function barridoInactivosConPlaza(): void
    {
        $ids = DB::connection('pgsql')->table('empleados')
            ->where('activo', false)->whereNotNull('plaza_id')->pluck('id');
        foreach ($ids as $id) {
            $fecha = DB::connection('rrhh')->table('desvinculaciones')
                ->where('empleado_id', (string) $id)->orderByDesc('fecha_efectiva')->value('fecha_efectiva');
            app(PlazaHistorialService::class)->liberarEmpleado((int) $id, Carbon::parse($fecha ?: now()), 'baja');
            $this->line("  Plaza liberada de empleado inactivo #{$id}");
        }
    }

    /** Regla: ningún empleado dado de baja puede mantener su usuario del portal activo. */
    private function barridoUsuariosDeBajas(bool $dryRun): void
    {
        $svc = app(\App\Services\RRHH\AccesoUsuarioService::class);
        $ids = $svc->pendientesDeDesactivar();
        if (empty($ids)) return;
        $this->line('Usuarios de bajas aún activos: ' . count($ids));
        if ($dryRun) return;
        foreach ($ids as $id) {
            if ($svc->desactivarPorBaja($id, 'sistema:inactivar-desvinculados')) $this->line("  Usuario desactivado (empleado #{$id})");
        }
    }

    public function handle(): int
    {
        $hoy    = now('America/El_Salvador')->toDateString();
        $dryRun = $this->option('dry-run');

        $this->barridoUsuariosDeBajas($dryRun);

        // Primero: IDs de empleados que aún están activos (conexión core pgsql)
        // Se convierten a string porque empleado_id en desvinculaciones es text
        $activosIds = DB::connection('pgsql')
            ->table('empleados')
            ->where('activo', true)
            ->pluck('id')
            ->map(fn($id) => (string) $id)
            ->all();

        if (empty($activosIds)) {
            $this->info('No hay empleados activos en el sistema.');
            return 0;
        }

        // Desvinculaciones cuya fecha efectiva ya llegó, el empleado aún está activo
        // y la desvinculación fue aprobada explícitamente.
        // Solo se toma la desvinculación más reciente por empleado para evitar que un
        // registro antiguo aprobado inactive a alguien cuyo despido actual fue rechazado.
        $subquery = DB::connection('rrhh')
            ->table('desvinculaciones')
            ->selectRaw('MAX(id) as max_id')
            ->whereIn('empleado_id', $activosIds)
            ->where('estado', 'aprobado')
            ->groupBy('empleado_id');

        $pendientes = DB::connection('rrhh')
            ->table('desvinculaciones as dv')
            ->select('dv.id', 'dv.empleado_id', 'dv.tipo', 'dv.fecha_efectiva',
                     'dv.empleado_nombre')
            ->joinSub($subquery, 'latest', 'dv.id', '=', 'latest.max_id')
            ->where('dv.fecha_efectiva', '<', $hoy) // fecha_efectiva = último día laborado: se inactiva al día siguiente
            ->get();

        if (!$dryRun) $this->barridoInactivosConPlaza();

        if ($pendientes->isEmpty()) {
            if (!$dryRun) app(\App\Services\RRHH\BeneficiariosService::class)->bajaPorTitularesInactivos('sistema:inactivar-desvinculados');
            $this->info('No hay empleados pendientes de inactivar.');
            return 0;
        }

        $this->line("Empleados a inactivar: {$pendientes->count()}");

        foreach ($pendientes as $dv) {
            $label = $dv->empleado_nombre ?? "ID #{$dv->empleado_id}";
            $this->line("  → {$label} ({$dv->tipo}) — fecha efectiva: {$dv->fecha_efectiva}");

            if (!$dryRun) {
                $update = [
                    'activo'      => false,
                    'plaza_id'    => null,
                    'aud_usuario' => 'sistema:inactivar-desvinculados',
                    'updated_at'  => now(),
                ];

                // Obtener plaza actual antes de inactivar (desde core)
                $empleado = DB::connection('pgsql')
                    ->table('empleados')
                    ->where('id', $dv->empleado_id)
                    ->select('plaza_id')
                    ->first();

                // Inactivar en ambas bases
                DB::connection('pgsql')->table('empleados')->where('id', $dv->empleado_id)->update($update);
                DB::connection('rrhh')->table('empleados')->where('id', $dv->empleado_id)->update($update);

                // Desactivar su usuario del portal y cerrar sus sesiones
                app(\App\Services\RRHH\AccesoUsuarioService::class)->desactivarPorBaja((int) $dv->empleado_id, 'sistema:inactivar-desvinculados');

                // Liberar la plaza si ningún otro activo la ocupa
                if ($empleado?->plaza_id) {
                    $otrosActivos = DB::connection('pgsql')
                        ->table('empleados')
                        ->where('plaza_id', $empleado->plaza_id)
                        ->where('activo', true)
                        ->count();

                    if ($otrosActivos === 0) {
                        DB::connection('pgsql')
                            ->table('plazas')
                            ->where('id', $empleado->plaza_id)
                            ->update(['estado' => 'vacante', 'updated_at' => now()]);

                        // Cerrar el registro activo del historial de la plaza
                        $motivo = in_array($dv->tipo, ['despido', 'abandono']) ? $dv->tipo : 'renuncia';
                        app(PlazaHistorialService::class)->liberar(
                            $empleado->plaza_id,
                            Carbon::parse($dv->fecha_efectiva),
                            $motivo,
                        );

                        $this->line("    Plaza liberada (id={$empleado->plaza_id}) → vacante + historial cerrado");
                    }
                }

                // Cerrar el periodo de prueba que siga abierto (ya no debe evaluarse)
                DB::connection('rrhh')->table('periodos_prueba')
                    ->where('empleado_id', $dv->empleado_id)->where('estado', 'en_prueba')
                    ->update([
                        'estado'      => $dv->tipo === 'renuncia' ? 'renuncia' : 'desvinculado',
                        'comentarios' => $dv->tipo === 'abandono' ? 'Abandono laboral' : ucfirst($dv->tipo),
                        'aud_usuario' => 'sistema:inactivar-desvinculados',
                        'updated_at'  => now(),
                    ]);

                Log::channel('daily')->info('rrhh:inactivar-desvinculados', [
                    'empleado_id'    => $dv->empleado_id,
                    'empleado_nombre'=> $label,
                    'tipo'           => $dv->tipo,
                    'fecha_efectiva' => $dv->fecha_efectiva,
                    'plaza_liberada' => $empleado?->plaza_id,
                ]);
            }
        }

        if (!$dryRun) {
            $bajas = app(\App\Services\RRHH\BeneficiariosService::class)->bajaPorTitularesInactivos('sistema:inactivar-desvinculados');
            if ($bajas) $this->line("Beneficiarios dados de baja por baja del titular: {$bajas}");
        }

        if ($dryRun) {
            $this->warn('Modo --dry-run: no se realizó ningún cambio.');
        } else {
            $this->info("Se inactivaron {$pendientes->count()} empleado(s).");
        }

        return 0;
    }
}
