<?php

namespace App\Services\RRHH;

use App\Models\RRHH\PlazaHistorial;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Servicio centralizado para gestionar el historial de ocupación de plazas.
 *
 * Todos los flujos que mueven empleados (bajas, traslados, ascensos,
 * cambios de puesto) deben usar este servicio en lugar de manipular
 * plaza_historial directamente.
 *
 * Motivos de entrada válidos:
 *   ingreso | traslado | ascenso | cambio_cargo | reingreso
 *
 * Motivos de salida válidos:
 *   renuncia | despido | traslado | ascenso | cambio_cargo | fallecimiento | fin_contrato
 */
class PlazaHistorialService
{
    // ── Primitivas ─────────────────────────────────────────────────────────────

    /**
     * Registra que un empleado comienza a ocupar una plaza.
     * Llamar siempre que se asigne plaza_id a un empleado.
     */
    public function ocupar(
        int $plazaId,
        int $empleadoId,
        Carbon $fechaInicio,
        string $motivoEntrada = 'ingreso',
        ?string $notas = null
    ): PlazaHistorial {
        return PlazaHistorial::create([
            'plaza_id'       => $plazaId,
            'empleado_id'    => $empleadoId,
            'motivo_entrada' => $motivoEntrada,
            'fecha_inicio'   => $fechaInicio->toDateString(),
            'fecha_fin'      => null,
            'motivo_salida'  => null,
            'notas'          => $notas,
            'aud_usuario'    => self::usuario(),
        ]);
    }

    public static function usuario(): string
    {
        return Auth::user()?->name ?? 'sistema';
    }

    /**
     * Regla: un empleado inactivo no puede mantener una plaza ocupada.
     * Quita la plaza al empleado, cierra su historial con la fecha efectiva y
     * deja la plaza vacante si nadie más activo la ocupa.
     */
    public function liberarEmpleado(int $empleadoId, Carbon $fechaEfectiva, string $motivo, ?string $notas = null): ?int
    {
        $plazaId = \Illuminate\Support\Facades\DB::connection('pgsql')->table('empleados')->where('id', $empleadoId)->value('plaza_id');
        if (!$plazaId) return null;

        $upd = ['plaza_id' => null, 'updated_at' => now()];
        \Illuminate\Support\Facades\DB::connection('pgsql')->table('empleados')->where('id', $empleadoId)->update($upd);
        try { \Illuminate\Support\Facades\DB::connection('rrhh')->table('empleados')->where('id', $empleadoId)->update($upd); } catch (\Throwable) {}

        $abierto = PlazaHistorial::where('plaza_id', $plazaId)->where('empleado_id', $empleadoId)->whereNull('fecha_fin')->latest('fecha_inicio')->first();
        if ($abierto) {
            $this->liberar((int) $plazaId, $fechaEfectiva, $motivo, $notas);
        }

        $otros = \Illuminate\Support\Facades\DB::connection('pgsql')->table('empleados')->where('plaza_id', $plazaId)->where('activo', true)->count();
        if ($otros === 0) {
            \Illuminate\Support\Facades\DB::connection('pgsql')->table('plazas')->where('id', $plazaId)
                ->update(['estado' => 'vacante', 'updated_at' => now()]);
        }
        return (int) $plazaId;
    }

    /** Bitácora de cambios de la plaza (campo, antes, después, fecha efectiva, usuario). */
    public function registrarCambio(int $plazaId, string $campo, $antes, $despues, ?Carbon $fecha = null, ?string $notas = null): void
    {
        if ((string) $antes === (string) $despues) return;
        try {
            \Illuminate\Support\Facades\DB::connection('pgsql')->table('plaza_cambios')->insert([
                'plaza_id' => $plazaId, 'campo' => $campo,
                'antes' => $antes === null ? null : (string) $antes, 'despues' => $despues === null ? null : (string) $despues,
                'fecha_efectiva' => ($fecha ?? now())->toDateString(), 'usuario' => self::usuario(), 'notas' => $notas,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (\Throwable) {}
    }

    /**
     * Cierra el registro activo de la plaza (fecha_fin = null).
     * Llamar cuando el empleado deja la plaza por cualquier motivo.
     * Retorna null si la plaza no tenía registro activo.
     */
    public function liberar(
        int $plazaId,
        Carbon $fechaFin,
        string $motivoSalida,
        ?string $notas = null
    ): ?PlazaHistorial {
        $registro = PlazaHistorial::where('plaza_id', $plazaId)
            ->whereNull('fecha_fin')
            ->latest('fecha_inicio')
            ->first();

        if (!$registro) {
            return null;
        }

        $upd = [
            'fecha_fin'     => $fechaFin->toDateString(),
            'motivo_salida' => $motivoSalida,
            'notas'         => $notas ?? $registro->notas,
        ];
        // Quién abrió se conserva en aud_usuario; quién cerró va aparte
        if (\Illuminate\Support\Facades\Schema::connection('pgsql')->hasColumn('plaza_historial', 'cerrado_por')) {
            $upd['cerrado_por'] = self::usuario();
            $upd['cerrado_en']  = now();
        } else {
            $upd['aud_usuario'] = self::usuario();
        }
        $registro->update($upd);

        return $registro->fresh();
    }

    // ── Operaciones compuestas ─────────────────────────────────────────────────

    /**
     * Baja por renuncia: libera la plaza con motivo 'renuncia'.
     */
    public function registrarRenuncia(
        int $plazaId,
        Carbon $fechaEfectiva,
        ?string $notas = null
    ): ?PlazaHistorial {
        return $this->liberar($plazaId, $fechaEfectiva, 'renuncia', $notas);
    }

    /**
     * Baja por despido: libera la plaza con motivo 'despido'.
     */
    public function registrarDespido(
        int $plazaId,
        Carbon $fechaEfectiva,
        ?string $notas = null
    ): ?PlazaHistorial {
        return $this->liberar($plazaId, $fechaEfectiva, 'despido', $notas);
    }

    /**
     * Traslado: cierra la plaza origen y abre la plaza destino.
     * Retorna ['salida' => PlazaHistorial, 'entrada' => PlazaHistorial].
     */
    public function trasladar(
        int $plazaOrigen,
        int $plazaDestino,
        int $empleadoId,
        Carbon $fecha,
        ?string $notas = null
    ): array {
        return $this->moverEmpleado($plazaOrigen, $plazaDestino, $empleadoId, $fecha, 'traslado', $notas);
    }

    /**
     * Ascenso / cambio de cargo: cierra la plaza origen y abre la plaza destino.
     * Retorna ['salida' => PlazaHistorial, 'entrada' => PlazaHistorial].
     */
    public function ascender(
        int $plazaOrigen,
        int $plazaDestino,
        int $empleadoId,
        Carbon $fecha,
        ?string $notas = null
    ): array {
        return $this->moverEmpleado($plazaOrigen, $plazaDestino, $empleadoId, $fecha, 'ascenso', $notas);
    }

    /**
     * Cambio de cargo (mismo nivel): cierra la plaza origen y abre la plaza destino.
     * Retorna ['salida' => PlazaHistorial, 'entrada' => PlazaHistorial].
     */
    public function cambiarCargo(
        int $plazaOrigen,
        int $plazaDestino,
        int $empleadoId,
        Carbon $fecha,
        ?string $notas = null
    ): array {
        return $this->moverEmpleado($plazaOrigen, $plazaDestino, $empleadoId, $fecha, 'cambio_cargo', $notas);
    }

    // ── Privado ────────────────────────────────────────────────────────────────

    private function moverEmpleado(
        int $plazaOrigen,
        int $plazaDestino,
        int $empleadoId,
        Carbon $fecha,
        string $motivo,
        ?string $notas
    ): array {
        $salida  = $this->liberar($plazaOrigen, $fecha, $motivo, $notas);
        $entrada = $this->ocupar($plazaDestino, $empleadoId, $fecha, $motivo, $notas);

        return ['salida' => $salida, 'entrada' => $entrada];
    }
}
