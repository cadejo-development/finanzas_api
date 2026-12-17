<?php

namespace App\Services\RRHH;

use App\Mail\RRHH\AccionPersonalNotificacion;
use App\Models\RRHH\Desvinculacion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Avisos al resolver (aprobar/rechazar) un despido que requería el visto bueno
 * de Gerencia de Operaciones. Se usa desde el portal y desde el enlace del correo.
 *  - Aprobado  → RRHH (para hacer el proceso de desvinculación) y el jefe que lo ingresó.
 *  - Rechazado → el jefe que lo ingresó.
 * Al colaborador no se le avisa aquí: eso lo hace RRHH al procesar la desvinculación.
 */
class DespidoNotificador
{
    private const RRHH_SYSTEM_ID = 5;

    /**
     * Gerencia de Operaciones dio el visto bueno: el despido pasa a RRHH, que da la aprobación final.
     * Correo a RRHH con botones Aprobar / Rechazar (nunca al colaborador).
     */
    public static function solicitarRrhh(Desvinculacion $d, string $vistoBuenoPor): void
    {
        try {
            $d->loadMissing('motivo');
            $base   = rtrim(config('app.frontend_rrhh_url', 'https://www.talentohumano.cervezacadejo.com'), '/');
            $link   = "{$base}/desvinculaciones/despidos?ver={$d->id}";
            $detalles = [
                'Tipo'                 => 'Despido',
                'Cargo'                => $d->cargo_nombre ?? '—',
                'Sucursal'             => $d->sucursal_nombre ?? '—',
                'Último día a laborar' => optional($d->fecha_efectiva)->format('d/m/Y') ?? '—',
                'Fecha efectiva'       => $d->fecha_efectiva ? $d->fecha_efectiva->copy()->addDay()->format('d/m/Y') : '—',
                'Causal'               => $d->motivo?->nombre ?? '—',
                'Visto bueno de Gerencia de Operaciones' => $vistoBuenoPor,
            ];
            $aprobar  = \Illuminate\Support\Facades\URL::temporarySignedRoute('rrhh.email.aprobar',  now()->addDays(7), ['tipo' => 'despido', 'id' => $d->id]);
            $rechazar = \Illuminate\Support\Facades\URL::temporarySignedRoute('rrhh.email.rechazar', now()->addDays(7), ['tipo' => 'despido', 'id' => $d->id]);
            $dest = DB::connection('pgsql')->table('role_user as ru')
                ->join('roles as r', 'r.id', '=', 'ru.role_id')
                ->join('users as u', 'u.id', '=', 'ru.user_id')
                ->where('r.codigo', 'rrhh_admin')->where('r.system_id', self::RRHH_SYSTEM_ID)
                ->whereNotNull('u.email')->where('u.recibe_notif_rrhh', true)
                ->whereNotIn('u.email', ['david@cervezacadejo.com', 'juanlopez@cervezacadejo.com'])
                ->select('u.name', 'u.email')->distinct()->get();
            foreach ($dest as $u) {
                Mail::to($u->email)->send(new \App\Mail\RRHH\SolicitudAprobacion(
                    'Despido', $d->empleado_nombre ?: "Empleado #{$d->empleado_id}", $u->name, $detalles, $link, $aprobar, $rechazar,
                ));
            }
        } catch (\Throwable $e) {
            Log::warning('RRHH: Error enviando despido a RRHH', ['id' => $d->id, 'error' => $e->getMessage()]);
        }
    }

    public static function resolucion(Desvinculacion $d, bool $aprobado, ?string $motivo, string $resueltoPor, string $aprobador = 'Gerencia de Operaciones'): void
    {
        try {
            $d->loadMissing('motivo');
            $base    = rtrim(config('app.frontend_rrhh_url', 'https://www.talentohumano.cervezacadejo.com'), '/');
            $link    = "{$base}/desvinculaciones/despidos?ver={$d->id}";
            $empNom  = $d->empleado_nombre ?: "Empleado #{$d->empleado_id}";
            $detalles = [
                'Cargo'          => $d->cargo_nombre ?? '—',
                'Sucursal'       => $d->sucursal_nombre ?? '—',
                'Último día a laborar' => optional($d->fecha_efectiva)->format('d/m/Y') ?? '—',
                'Fecha efectiva' => $d->fecha_efectiva ? $d->fecha_efectiva->copy()->addDay()->format('d/m/Y') : '—',
                'Causal'         => $d->motivo?->nombre ?? '—',
                ($aprobado ? 'Autorizado por' : 'Rechazado por') => $resueltoPor,
            ];
            if (!$aprobado && $motivo) $detalles['Motivo del rechazo'] = $motivo;

            $pg = DB::connection('pgsql');
            $destinos = collect();

            if ($aprobado) {
                $destinos = $pg->table('role_user as ru')
                    ->join('roles as r', 'r.id', '=', 'ru.role_id')
                    ->join('users as u', 'u.id', '=', 'ru.user_id')
                    ->where('r.codigo', 'rrhh_admin')->where('r.system_id', self::RRHH_SYSTEM_ID)
                    ->whereNotNull('u.email')->where('u.recibe_notif_rrhh', true)
                    ->whereNotIn('u.email', ['david@cervezacadejo.com', 'juanlopez@cervezacadejo.com'])
                    ->get(['u.name', 'u.email'])
                    ->map(fn ($u) => ['nombre' => $u->name, 'email' => $u->email, 'tipo' => "Despido autorizado por {$aprobador} — procede la desvinculación"]);
            }

            $jefe = $d->procesado_por_id ? $pg->table('empleados')->where('id', $d->procesado_por_id)->first() : null;
            $jefeEmail = $jefe?->user_id ? $pg->table('users')->where('id', $jefe->user_id)->value('email') : null;
            if ($jefeEmail) {
                $destinos->push([
                    'nombre' => trim($jefe->nombres . ' ' . $jefe->apellidos),
                    'email'  => $jefeEmail,
                    'tipo'   => $aprobado ? 'Despido autorizado — pasa a RRHH' : "Despido rechazado por {$aprobador}",
                ]);
            }

            foreach ($destinos->unique('email') as $dest) {
                Mail::to($dest['email'])->send(new AccionPersonalNotificacion(
                    tipo:             $dest['tipo'],
                    empleadoNombre:   $empNom,
                    supervisorNombre: $dest['nombre'],
                    detalles:         $detalles,
                    linkUrl:          $link,
                ));
            }
        } catch (\Throwable $e) {
            Log::warning('RRHH: Error notificando resolución de despido', ['id' => $d->id, 'error' => $e->getMessage()]);
        }
    }
}
