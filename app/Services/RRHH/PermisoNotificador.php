<?php

namespace App\Services\RRHH;

use App\Mail\RRHH\NotificacionAlEmpleado;
use App\Models\RRHH\Permiso;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Aviso a RRHH cuando el jefe inmediato aprueba un permiso personal, sin goce o Día Cadejo.
 * Destinatarios: rrhh_admin con notificaciones RRHH activas (mismos que los demás avisos de RRHH).
 */
class PermisoNotificador
{
    private const SISTEMA_RRHH = 5;

    public static function aprobadoARrhh(Permiso $permiso, string $aprobadoPor): void
    {
        try {
            $permiso->loadMissing('tipoPermiso');
            $emp = DB::connection('pgsql')->table('empleados')->where('id', $permiso->empleado_id)
                ->first(['codigo', 'nombres', 'apellidos']);
            $nombre = $emp ? trim($emp->nombres . ' ' . $emp->apellidos) : 'Empleado #' . $permiso->empleado_id;

            $destinatarios = DB::connection('pgsql')->table('role_user as ru')
                ->join('roles as r', 'r.id', '=', 'ru.role_id')
                ->join('users as u', 'u.id', '=', 'ru.user_id')
                ->where('r.codigo', 'rrhh_admin')
                ->where('r.system_id', self::SISTEMA_RRHH)
                ->whereNotNull('u.email')
                ->where('u.recibe_notif_rrhh', true)
                ->whereNotIn('u.email', ['david@cervezacadejo.com', 'juanlopez@cervezacadejo.com'])
                ->select('u.name', 'u.email')->distinct()->get();
            if ($destinatarios->isEmpty()) return;

            $detalles = array_filter([
                'Código'       => $emp?->codigo,
                'Tipo'         => $permiso->tipoPermiso?->nombre,
                'Fecha'        => $permiso->fecha ? \Carbon\Carbon::parse($permiso->fecha)->format('d/m/Y') : null,
                'Días'         => $permiso->dias ? $permiso->dias . ' día(s)' : null,
                'Horas'        => $permiso->horas_solicitadas ? $permiso->horas_solicitadas . ' hora(s)' : null,
                'Motivo'       => $permiso->motivo,
                'Aprobado por' => $aprobadoPor,
            ], fn ($v) => $v !== null && $v !== '');

            $baseUrl = rtrim(config('app.frontend_rrhh_url', 'https://www.talentohumano.cervezacadejo.com'), '/');
            foreach ($destinatarios as $d) {
                $mailable = new NotificacionAlEmpleado(
                    tipo:               'Permiso Aprobado',
                    empleadoNombre:     $nombre,
                    mensaje:            'El jefe inmediato aprobó el siguiente permiso. Este es un correo informativo para RRHH.',
                    detalles:           $detalles,
                    linkUrl:            "{$baseUrl}/permisos",
                    destinatarioNombre: $d->name,
                );
                Mail::to($d->email)->send($mailable);
                DB::connection('pgsql')->table('email_logs')->insert([
                    'sistema'         => 'rrhh',
                    'tipo'            => 'permiso_aprobado_rrhh',
                    'destinatario'    => $d->email,
                    'asunto'          => $mailable->envelope()->subject,
                    'estado'          => 'enviado',
                    'enviado_por'     => $aprobadoPor,
                    'referencia_tipo' => 'empleado',
                    'created_at'      => now(),
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('RRHH: error avisando a RRHH permiso aprobado', ['permiso' => $permiso->id, 'error' => $e->getMessage()]);
        }
    }
}
