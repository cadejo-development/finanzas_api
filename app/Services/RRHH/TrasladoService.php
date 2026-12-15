<?php

namespace App\Services\RRHH;

use App\Mail\RRHH\AccionPersonalNotificacion;
use App\Models\RRHH\Traslado;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

/**
 * Traslados y cambios de plaza.
 * Regla: solo se puede mover a alguien si existe una plaza vacante en el destino.
 * - Misma sucursal: basta la plaza disponible (se aprueba de una vez).
 * - Otra sucursal: además la jefatura de la sucursal destino debe aceptarlo.
 * La plaza elegida queda reservada mientras el traslado está pendiente o aprobado sin aplicar.
 */
class TrasladoService
{
    public static function tienePlazaDestino(): bool
    {
        static $tiene = null;
        return $tiene ??= Schema::connection('rrhh')->hasColumn('traslados', 'plaza_destino_id');
    }

    /** Plazas reservadas por traslados pendientes o aprobados que aún no se aplican. */
    public static function plazasReservadas(?int $exceptoTrasladoId = null): array
    {
        if (!self::tienePlazaDestino()) return [];
        return Traslado::whereIn('estado', ['pendiente', 'aprobado'])
            ->whereNull('aplicado_at')
            ->whereNotNull('plaza_destino_id')
            ->when($exceptoTrasladoId, fn ($q) => $q->where('id', '!=', $exceptoTrasladoId))
            ->pluck('plaza_destino_id')->map(fn ($v) => (int) $v)->all();
    }

    /**
     * Devuelve la plaza si está activa, vacante, en la sucursal indicada y no reservada por otro traslado.
     * @return object|null {plaza_id, plaza_codigo, cargo_id, cargo_nombre, departamento_id, departamento_nombre, sucursal_id}
     */
    public static function plazaDisponible(int $plazaId, int $sucursalId, ?int $exceptoTrasladoId = null): ?object
    {
        if (in_array($plazaId, self::plazasReservadas($exceptoTrasladoId), true)) return null;
        return DB::connection('pgsql')->table('plazas as p')
            ->join('cargos as c', 'c.id', '=', 'p.cargo_id')
            ->join('departamentos as d', 'd.id', '=', 'p.departamento_id')
            ->leftJoin('empleados as e', fn ($j) => $j->on('e.plaza_id', '=', 'p.id')->where('e.activo', true))
            ->where('p.id', $plazaId)
            ->where('d.sucursal_id', $sucursalId)
            ->where('p.activo', true)
            ->where(fn ($q) => $q->whereNull('p.fecha_fin')->orWhere('p.fecha_fin', '>=', now()->toDateString()))
            ->whereNull('e.id')
            ->select('p.id as plaza_id', 'p.codigo as plaza_codigo', 'c.id as cargo_id', 'c.nombre as cargo_nombre',
                     'd.id as departamento_id', 'd.nombre as departamento_nombre', 'd.sucursal_id')
            ->first();
    }

    /**
     * Aplica los traslados aprobados cuya fecha efectiva ya llegó.
     * Se llama desde el proceso diario y al abrir la pantalla de traslados (el proceso programado
     * no siempre corre en el servidor). Si después hay otro traslado del mismo empleado, este
     * quedó reemplazado: se marca como aplicado sin tocar al empleado.
     */
    public static function aplicarVencidos(): int
    {
        $n = 0;
        $vencidos = Traslado::where('estado', 'aprobado')->whereNull('aplicado_at')
            ->whereDate('fecha_efectiva', '<=', now('America/El_Salvador')->toDateString())
            ->orderBy('fecha_efectiva')->orderBy('id')->get();
        foreach ($vencidos as $t) {
            try {
                $posterior = Traslado::where('empleado_id', $t->empleado_id)->where('id', '!=', $t->id)
                    ->whereIn('estado', ['aprobado', 'completado'])
                    ->where(fn ($q) => $q->whereDate('fecha_efectiva', '>', $t->fecha_efectiva->toDateString())
                        ->orWhere(fn ($w) => $w->whereDate('fecha_efectiva', $t->fecha_efectiva->toDateString())->where('id', '>', $t->id)))
                    ->exists();
                if ($posterior) {
                    $t->update(['aplicado_at' => now()]);
                    continue;
                }
                self::aplicar($t);
                $n++;
            } catch (\Throwable $e) {
                Log::warning('Traslado: no se pudo aplicar', ['id' => $t->id, 'error' => $e->getMessage()]);
            }
        }
        return $n;
    }

    /** Aplica el traslado al empleado: cargo, sucursal, departamento y plazas. */
    public static function aplicar(Traslado $traslado): void
    {
        $pgsql   = DB::connection('pgsql');
        $updates = ['updated_at' => now()];
        $empleado = $pgsql->table('empleados')->where('id', $traslado->empleado_id)->first();
        if (!$empleado) {
            $traslado->update(['aplicado_at' => now()]);
            return;
        }
        // ¿Ya está en la sucursal destino con un departamento de esa sucursal? (movido a mano antes)
        $deptActualEnDestino = $empleado->departamento_id && $pgsql->table('departamentos')
            ->where('id', $empleado->departamento_id)->where('sucursal_id', $traslado->sucursal_destino_id)->exists();

        $esCambioDePlaza = $traslado->sucursal_origen_id &&
            (int) $traslado->sucursal_origen_id === (int) $traslado->sucursal_destino_id;
        $motivo = $esCambioDePlaza ? 'cambio_de_plaza' : 'traslado';

        // Plaza elegida al registrar el traslado (si sigue libre)
        $plazaElegida = null;
        if (self::tienePlazaDestino() && $traslado->plaza_destino_id) {
            $plazaElegida = self::plazaDisponible((int) $traslado->plaza_destino_id, (int) $traslado->sucursal_destino_id, (int) $traslado->id);
            if (!$plazaElegida) {
                Log::warning('Traslado: la plaza elegida ya no está libre; se busca otra del mismo puesto', ['traslado' => $traslado->id]);
            }
        }

        // ── Cargo, sucursal y departamento ─────────────────────────────────
        if ($traslado->cargo_destino_id) {
            $updates['cargo_id'] = $traslado->cargo_destino_id;
        }
        if ($plazaElegida) {
            $updates['departamento_id'] = $plazaElegida->departamento_id;
        }
        if (!$esCambioDePlaza) {
            $updates['sucursal_id'] = $traslado->sucursal_destino_id;
            if (!$plazaElegida && !$deptActualEnDestino) {
                if ($traslado->departamento_destino_id) {
                    $updates['departamento_id'] = $traslado->departamento_destino_id;
                } else {
                    $deptDestino = $pgsql->table('departamentos')
                        ->where('sucursal_id', $traslado->sucursal_destino_id)->where('activo', true)->pluck('id');
                    $updates['departamento_id'] = $deptDestino->count() === 1 ? $deptDestino->first() : null;
                }
            }
        }

        // ── Plazas ──────────────────────────────────────────────────────────
        $plazaOrigenId = $empleado->plaza_id ?? null;
        $cargoFinal = (int) ($traslado->cargo_destino_id ?: $empleado->cargo_id);

        // Si su plaza actual ya es del puesto y la sucursal destino, se queda en ella
        $plazaActualSirve = $plazaOrigenId && $pgsql->table('plazas as p')
            ->join('departamentos as d', 'd.id', '=', 'p.departamento_id')
            ->join('cargos as c', 'c.id', '=', 'p.cargo_id')
            ->where('p.id', $plazaOrigenId)->where('d.sucursal_id', $traslado->sucursal_destino_id)
            ->where('c.nombre', $pgsql->table('cargos')->where('id', $cargoFinal)->value('nombre'))
            ->exists();

        // Plaza destino: la elegida, o una vacante del mismo puesto en el destino
        $plazaDestinoId = $plazaElegida?->plaza_id;
        if ($plazaActualSirve && !$plazaElegida) {
            $plazaDestinoId = $plazaOrigenId;
        }
        if (!$plazaDestinoId && $cargoFinal) {
            $cargoNombre = $pgsql->table('cargos')->where('id', $cargoFinal)->value('nombre');
            if ($cargoNombre) {
                $q = $pgsql->table('plazas as p')
                    ->join('departamentos as d', 'd.id', '=', 'p.departamento_id')
                    ->join('cargos as cg', 'cg.id', '=', 'p.cargo_id')
                    ->leftJoin('empleados as e', fn ($j) => $j->on('e.plaza_id', '=', 'p.id')->where('e.activo', true))
                    ->where('cg.nombre', $cargoNombre)->where('p.activo', true)->whereNull('e.id')
                    ->whereNotIn('p.id', self::plazasReservadas((int) $traslado->id));
                if ($traslado->departamento_destino_id) {
                    $q->where('p.departamento_id', $traslado->departamento_destino_id);
                } else {
                    $q->where('d.sucursal_id', $traslado->sucursal_destino_id);
                }
                $plazaDestinoId = $q->orderBy('p.id')->value('p.id');
            }
        }

        $cambiaDePlaza = $plazaDestinoId && (int) $plazaDestinoId !== (int) $plazaOrigenId;
        if ($plazaOrigenId && !$plazaActualSirve && ($cambiaDePlaza || !$esCambioDePlaza)) {
            $pgsql->table('plaza_historial')
                ->where('plaza_id', $plazaOrigenId)->where('empleado_id', $traslado->empleado_id)->whereNull('fecha_fin')
                ->update(['fecha_fin' => $traslado->fecha_efectiva, 'motivo_salida' => $motivo, 'updated_at' => now()]);
            $pgsql->table('plazas')->where('id', $plazaOrigenId)->update(['estado' => 'vacante', 'updated_at' => now()]);
            $updates['plaza_id'] = null;
        }
        if ($cambiaDePlaza) {
            $updates['plaza_id'] = $plazaDestinoId;
            $pgsql->table('plazas')->where('id', $plazaDestinoId)->update(['estado' => 'ocupada', 'updated_at' => now()]);
            $pgsql->table('plaza_historial')->insert([
                'plaza_id'       => $plazaDestinoId,
                'empleado_id'    => $traslado->empleado_id,
                'motivo_entrada' => $motivo,
                'fecha_inicio'   => $traslado->fecha_efectiva,
                'aud_usuario'    => $traslado->aud_usuario ?? 'sistema',
                'created_at'     => now(),
                'updated_at'     => now(),
            ]);
        }

        $pgsql->table('empleados')->where('id', $traslado->empleado_id)->update($updates);
        $traslado->update(['aplicado_at' => now()]);
    }

    /** Avisa a la jefatura de la unidad destino que tiene un traslado por aceptar. */
    public static function notificarJefaturaDestino(Traslado $traslado, string $empleadoNombre, array $detalles): void
    {
        try {
            $pg = DB::connection('pgsql');
            $deptId = $traslado->departamento_destino_id;
            $jefeIds = $deptId
                ? $pg->table('departamentos')->where('id', $deptId)->whereNotNull('jefe_empleado_id')->pluck('jefe_empleado_id')
                : $pg->table('departamentos')->where('sucursal_id', $traslado->sucursal_destino_id)->where('activo', true)
                    ->whereNotNull('jefe_empleado_id')->whereNull('parent_id')->pluck('jefe_empleado_id');
            if ($jefeIds->isEmpty()) {
                $jefeIds = $pg->table('departamentos')->where('sucursal_id', $traslado->sucursal_destino_id)->where('activo', true)
                    ->whereNotNull('jefe_empleado_id')->pluck('jefe_empleado_id');
            }
            $jefes = $pg->table('empleados as e')->join('users as u', 'u.id', '=', 'e.user_id')
                ->whereIn('e.id', $jefeIds->unique()->all())->where('e.activo', true)->whereNotNull('u.email')
                ->get(['e.nombres', 'e.apellidos', 'u.email']);
            $base = rtrim(config('app.frontend_rrhh_url', 'https://www.talentohumano.cervezacadejo.com'), '/');
            foreach ($jefes->unique('email') as $j) {
                Mail::to($j->email)->send(new AccionPersonalNotificacion(
                    tipo:             'Traslado por aceptar en tu unidad',
                    empleadoNombre:   $empleadoNombre,
                    supervisorNombre: trim($j->nombres . ' ' . $j->apellidos),
                    detalles:         $detalles,
                    linkUrl:          "{$base}/traslados",
                ));
            }
        } catch (\Throwable $e) {
            Log::warning('Traslado: no se pudo avisar a la jefatura destino', ['id' => $traslado->id, 'error' => $e->getMessage()]);
        }
    }
}
