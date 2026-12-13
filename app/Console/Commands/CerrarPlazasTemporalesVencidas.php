<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use App\Mail\RRHH\AccionPersonalNotificacion;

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

        $this->alertasOcupadas();
        return 0;
    }

    /**
     * Plaza temporal ocupada que vence (30 y 7 días antes, y al día siguiente de vencer):
     * avisa a RRHH para ampliar la plaza o cambiar a la persona de plaza.
     */
    private function alertasOcupadas(): void
    {
        $fechas = [
            now()->addDays(30)->toDateString() => 'vence en 30 días',
            now()->addDays(7)->toDateString()  => 'vence en 7 días',
            now()->subDay()->toDateString()    => 'venció ayer',
        ];
        $rows = DB::connection('pgsql')->table('plazas as p')
            ->join('empleados as e', function ($j) { $j->on('e.plaza_id', '=', 'p.id')->where('e.activo', true); })
            ->leftJoin('cargos as c', 'c.id', '=', 'p.cargo_id')
            ->leftJoin('departamentos as d', 'd.id', '=', 'p.departamento_id')
            ->leftJoin('sucursales as s', 's.id', '=', 'e.sucursal_id')
            ->where('p.activo', true)
            ->whereIn(DB::raw('CAST(p.fecha_fin AS DATE)'), array_keys($fechas))
            ->get(['p.id', 'p.codigo', 'p.fecha_fin', 'e.id as empleado_id', 'e.codigo as empleado_codigo',
                   'e.nombres', 'e.apellidos', 'c.nombre as cargo', 'd.nombre as departamento', 's.nombre as sucursal']);
        if ($rows->isEmpty()) return;

        $emails = DB::connection('pgsql')->table('user_roles as ur')
            ->join('roles as r', 'r.id', '=', 'ur.role_id')
            ->join('users as u', 'u.id', '=', 'ur.user_id')
            ->where('r.name', 'rrhh_admin')->whereNotNull('u.email')
            ->pluck('u.email')->unique()->all();
        $base = rtrim(config('app.frontend_rrhh_url', env('FRONTEND_RRHH_URL', '')), '/');

        foreach ($rows as $r) {
            $fin = substr((string) $r->fecha_fin, 0, 10);
            $cuando = $fechas[$fin] ?? 'vence';
            $contrato = DB::connection('rrhh')->table('contratos_empleado as ce')
                ->leftJoin('tipos_contrato as tc', 'tc.id', '=', 'ce.tipo_contrato_id')
                ->where('ce.empleado_id', $r->empleado_id)->whereNotIn('ce.estado', ['cancelado', 'borrador'])
                ->orderByDesc('ce.fecha_inicio')->orderByDesc('ce.id')->value('tc.nombre');
            $nombre = trim("{$r->nombres} {$r->apellidos}") . " ({$r->empleado_codigo})";
            $this->line("  [ALERTA] {$r->codigo} {$cuando} — ocupada por {$r->empleado_codigo}");
            if ($this->option('dry-run')) continue;

            $detalles = array_filter([
                'Alerta'       => "La plaza temporal {$r->codigo} {$cuando} ({$fin}) y sigue ocupada. Amplía la fecha de fin de la plaza o cambia a la persona a otra plaza.",
                'Contrato'     => $contrato ?: 'Sin contrato registrado en el portal',
                'Puesto'       => $r->cargo,
                'Departamento' => $r->departamento,
                'Sucursal'     => $r->sucursal,
            ]);
            try {
                foreach ($emails as $email) {
                    Mail::to($email)->send(new AccionPersonalNotificacion(
                        'Plaza temporal por vencer', $nombre, 'Recursos Humanos', $detalles,
                        $base ? "{$base}/admin/auditoria-plazas" : 'admin/auditoria-plazas'
                    ));
                }
                Log::channel('daily')->info('rrhh:cerrar-plazas-temporales alerta', ['plaza_id' => $r->id, 'cuando' => $cuando]);
            } catch (\Throwable $e) {
                Log::error('rrhh:cerrar-plazas-temporales alerta error', ['error' => $e->getMessage(), 'plaza_id' => $r->id]);
            }
        }
    }
}
