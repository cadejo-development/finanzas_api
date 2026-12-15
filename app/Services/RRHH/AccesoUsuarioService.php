<?php

namespace App\Services\RRHH;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Acceso al portal de los colaboradores.
 * Regla: una baja (despido, renuncia, abandono, no show) desactiva el usuario y cierra
 * todas sus sesiones abiertas, salvo que la misma cuenta esté ligada a otro registro
 * de empleado activo (p. ej. un reingreso con nuevo código).
 */
class AccesoUsuarioService
{
    /** Desactiva el usuario del empleado dado de baja. Devuelve true si lo desactivó. */
    public function desactivarPorBaja(int $empleadoId, string $aud): bool
    {
        $pg = DB::connection('pgsql');
        $userId = $pg->table('empleados')->where('id', $empleadoId)->value('user_id');
        if (!$userId) return false;

        $otroActivo = $pg->table('empleados')
            ->where('user_id', $userId)->where('id', '!=', $empleadoId)->where('activo', true)->exists();
        if ($otroActivo) return false;

        $cambio = $pg->table('users')->where('id', $userId)->where('activo', true)
            ->update(['activo' => false, 'aud_usuario' => $aud, 'updated_at' => now()]);

        // Cerrar sesiones abiertas (tokens de Sanctum)
        $pg->table('personal_access_tokens')
            ->where('tokenable_type', \App\Models\User::class)
            ->where('tokenable_id', $userId)
            ->delete();

        if ($cambio) {
            Log::info('RRHH: usuario desactivado por baja', ['empleado_id' => $empleadoId, 'user_id' => $userId, 'por' => $aud]);
        }
        return $cambio > 0;
    }

    /**
     * Usuarios que siguen activos aunque su empleado ya fue dado de baja
     * (desvinculación vigente o no show). Devuelve los ids de empleado.
     */
    public function pendientesDeDesactivar(): array
    {
        $pg  = DB::connection('pgsql');
        $hoy = now()->toDateString();

        $candidatos = $pg->table('empleados as e')
            ->join('users as u', 'u.id', '=', 'e.user_id')
            ->where('e.activo', false)
            ->where('u.activo', true)
            ->whereNotExists(function ($q) {
                $q->from('empleados as e2')->whereColumn('e2.user_id', 'e.user_id')
                  ->whereColumn('e2.id', '!=', 'e.id')->where('e2.activo', true);
            })
            ->pluck('e.id')->map(fn ($id) => (int) $id)->all();
        if (empty($candidatos)) return [];

        $conBaja = DB::connection('rrhh')->table('desvinculaciones')
            ->whereIn('empleado_id', array_map('strval', $candidatos))
            ->where('fecha_efectiva', '<=', $hoy)
            ->where(function ($q) {
                $q->whereNull('estado')->orWhereNotIn('estado', ['pendiente_gerencia_ops', 'pendiente_rrhh', 'retractada', 'rechazado']);
            })
            ->pluck('empleado_id')->map(fn ($id) => (int) $id)->all();

        $noShow = DB::connection('rrhh')->table('ingresos_personal')
            ->whereIn('empleado_id', $candidatos)->where('confirmacion', 'no_show')
            ->pluck('empleado_id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_unique(array_merge($conBaja, $noShow)));
    }

    // ─────────────────────────── Altas ───────────────────────────

    /**
     * Programa el acceso de un nuevo colaborador:
     *  - con período de prueba / temporal: cuando RRHH confirme que se presentó;
     *  - directo a planilla: el día de ingreso (si ya es hoy o pasó, de inmediato).
     * Devuelve 'creado' | 'al_presentarse' | 'dia_ingreso'.
     */
    public function programarAlta(int $empleadoId, bool $esperaPresentacion, string $fechaIngreso, string $aud): string
    {
        $rrhh = DB::connection('rrhh');
        $rrhh->table('accesos_pendientes')->where('empleado_id', $empleadoId)->where('estado', 'pendiente')
            ->update(['estado' => 'cancelado', 'procesado_en' => now(), 'updated_at' => now()]);

        if (!$esperaPresentacion && $fechaIngreso <= now()->toDateString()) {
            $this->crearAcceso($empleadoId, $aud);
            return 'creado';
        }
        $rrhh->table('accesos_pendientes')->insert([
            'empleado_id' => $empleadoId,
            'condicion'   => $esperaPresentacion ? 'se_presento' : 'fecha',
            'fecha'       => $esperaPresentacion ? null : $fechaIngreso,
            'estado'      => 'pendiente',
            'aud_usuario' => $aud,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);
        return $esperaPresentacion ? 'al_presentarse' : 'dia_ingreso';
    }

    /** Se confirmó que se presentó: crear el acceso programado (si lo hay). */
    public function alPresentarse(int $empleadoId, string $aud): bool
    {
        $pend = DB::connection('rrhh')->table('accesos_pendientes')
            ->where('empleado_id', $empleadoId)->where('estado', 'pendiente')->where('condicion', 'se_presento')->first();
        if (!$pend) return false;
        $this->crearAcceso($empleadoId, $aud);
        DB::connection('rrhh')->table('accesos_pendientes')->where('id', $pend->id)
            ->update(['estado' => 'creado', 'procesado_en' => now(), 'updated_at' => now()]);
        return true;
    }

    /** No se presentó / baja antes del ingreso: no se crea el acceso. */
    public function cancelarAlta(int $empleadoId): void
    {
        DB::connection('rrhh')->table('accesos_pendientes')->where('empleado_id', $empleadoId)->where('estado', 'pendiente')
            ->update(['estado' => 'cancelado', 'procesado_en' => now(), 'updated_at' => now()]);
    }

    /** Diario: accesos de ingresos directos cuya fecha ya llegó. Devuelve cuántos creó. */
    public function procesarProgramados(): int
    {
        $pend = DB::connection('rrhh')->table('accesos_pendientes')
            ->where('estado', 'pendiente')->where('condicion', 'fecha')
            ->where('fecha', '<=', now()->toDateString())->get();
        $n = 0;
        foreach ($pend as $p) {
            $activo = DB::connection('pgsql')->table('empleados')->where('id', $p->empleado_id)->value('activo');
            if (!$activo) { $this->cancelarAlta((int) $p->empleado_id); continue; }
            try {
                $this->crearAcceso((int) $p->empleado_id, 'sistema:accesos-programados');
                DB::connection('rrhh')->table('accesos_pendientes')->where('id', $p->id)
                    ->update(['estado' => 'creado', 'procesado_en' => now(), 'updated_at' => now()]);
                $n++;
            } catch (\Throwable $e) {
                Log::warning('Acceso programado no creado', ['empleado_id' => $p->empleado_id, 'error' => $e->getMessage()]);
            }
        }
        return $n;
    }

    /**
     * Crea (o reactiva, en reingresos) el usuario del portal y envía la bienvenida.
     * Devuelve true si envió bienvenida.
     */
    public function crearAcceso(int $empleadoId, string $aud): bool
    {
        $pg  = DB::connection('pgsql');
        $emp = $pg->table('empleados')->where('id', $empleadoId)->first();
        $email = strtolower(trim((string) ($emp->email ?? '')));
        if (!$emp || $email === '') return false;

        $nombre   = trim("{$emp->nombres} {$emp->apellidos}");
        $password = env('DEFAULT_EMPLOYEE_PASSWORD', 'C@dejo2026');
        $ahora    = now();
        $bienvenida = false;

        $user = $pg->table('users')->whereRaw('LOWER(email) = ?', [$email])->first();
        if ($user) {
            if (!$user->activo) {
                $pg->table('users')->where('id', $user->id)->update([
                    'activo' => true, 'password' => \Illuminate\Support\Facades\Hash::make($password),
                    'force_password_change' => true, 'aud_usuario' => $aud . ':reingreso', 'updated_at' => $ahora,
                ]);
                $bienvenida = true;
            }
            $userId = $user->id;
        } else {
            $userId = $pg->table('users')->insertGetId([
                'name' => $nombre, 'email' => $email,
                'password' => \Illuminate\Support\Facades\Hash::make($password),
                'activo' => true, 'force_password_change' => true,
                'sucursal_id' => $emp->sucursal_id, 'aud_usuario' => $aud,
                'created_at' => $ahora, 'updated_at' => $ahora,
            ]);
            $bienvenida = true;
        }
        $pg->table('role_user')->insertOrIgnore(['user_id' => $userId, 'role_id' => 24, 'created_at' => $ahora, 'updated_at' => $ahora]);
        $pg->table('empleados')->where('id', $empleadoId)->update(['user_id' => $userId, 'updated_at' => $ahora]);

        if ($bienvenida) {
            try {
                \Illuminate\Support\Facades\Mail::to($email)->send(new \App\Mail\RRHH\BienvenidaEmpleadoMail(
                    nombreEmpleado:   $nombre,
                    emailEmpleado:    $email,
                    passwordTemporal: $password,
                    portalUrl:        rtrim(config('app.frontend_rrhh_url', 'https://portal.cervezacadejo.com'), '/'),
                ));
            } catch (\Throwable $e) {
                Log::warning("Bienvenida no enviada (empleado #{$empleadoId}): " . $e->getMessage());
            }
        }
        return $bienvenida;
    }
}
