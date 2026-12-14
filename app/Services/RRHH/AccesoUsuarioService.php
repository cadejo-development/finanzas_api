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
                $q->whereNull('estado')->orWhereNotIn('estado', ['pendiente_gerencia_ops', 'retractada', 'rechazado']);
            })
            ->pluck('empleado_id')->map(fn ($id) => (int) $id)->all();

        $noShow = DB::connection('rrhh')->table('ingresos_personal')
            ->whereIn('empleado_id', $candidatos)->where('confirmacion', 'no_show')
            ->pluck('empleado_id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_unique(array_merge($conBaja, $noShow)));
    }
}
