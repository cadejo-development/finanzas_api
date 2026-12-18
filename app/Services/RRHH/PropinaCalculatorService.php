<?php

namespace App\Services\RRHH;

use App\Models\RRHH\AusenciaInjustificada;
use App\Models\RRHH\DiaSuspension;
use App\Models\RRHH\Incapacidad;
use App\Models\RRHH\Permiso;
use App\Models\RRHH\PropinaAdicionalConfig;
use App\Models\RRHH\PropinaConfigSucursal;
use App\Models\RRHH\PropinaDetalle;
use App\Models\RRHH\PropinaPeriodo;
use App\Models\RRHH\PropinaPuntosCargo;
use App\Models\RRHH\PropinaPuntosEmpleado;
use App\Models\RRHH\PropinaSobrante;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class PropinaCalculatorService
{
    /**
     * Resuelve los puntos de propina de un empleado en una fecha dada.
     * Prioridad: override vigente > default del cargo.
     * Retorna null si el empleado/cargo no aplica propina.
     */
    public function resolverPuntos(int $empleadoId, int $cargoId, Carbon $fecha): ?array
    {
        $override = PropinaPuntosEmpleado::where('empleado_id', $empleadoId)
            ->where('fecha_desde', '<=', $fecha->toDateString())
            ->where(fn($q) => $q->whereNull('fecha_hasta')->orWhere('fecha_hasta', '>=', $fecha->toDateString()))
            ->orderByDesc('fecha_desde')
            ->first();

        if ($override) {
            // aplica_propina_override = false excluye explícitamente al empleado
            if ($override->aplica_propina_override === false) {
                return null;
            }
            // aplica_propina_override = true o null → usa los puntos del override
            return ['puntos' => (float) $override->puntos_propina, 'fuente' => 'override'];
        }

        $puntoCargo = PropinaPuntosCargo::where('cargo_id', $cargoId)->first();
        if ($puntoCargo && $puntoCargo->aplica_propina) {
            // Temporal en plaza TEMP- (excedente de la plantilla): 50% de los puntos del cargo.
            // Si el temporal cubre una plaza fija, lleva los puntos completos de esa plaza.
            $plazaCod = DB::connection('pgsql')->table('empleados as e')
                ->join('plazas as p', 'p.id', '=', 'e.plaza_id')
                ->where('e.id', $empleadoId)->value('p.codigo');
            if ($plazaCod && str_starts_with(strtoupper((string) $plazaCod), 'TEMP-')) {
                return ['puntos' => round((float) $puntoCargo->puntos_propina * 0.5, 2), 'fuente' => 'temporal'];
            }
            return ['puntos' => (float) $puntoCargo->puntos_propina, 'fuente' => 'cargo'];
        }

        // Cargo sin configuración o con aplica_propina=false → no participa
        return null;
    }

    /**
     * Calcula días no laborados de un empleado en el período de quincena.
     * La propina se gana trabajando: descuenta todos los permisos aprobados (con y sin goce),
     * todos los días de incapacidad (privada o ISSS, desde el primer día), ausencias injustificadas
     * (con su séptimo) y suspensiones disciplinarias. Esto es distinto del salario, donde
     * los permisos con goce y los 3 primeros días de incapacidad ISSS sí se pagan.
     * También descuenta los días de vacaciones (se pagan en salario, pero no se gana propina).
     */
    public function calcDiasNoLaborados(
        int $empleadoId,
        Carbon $desde,
        Carbon $hasta
    ): array {
        $total = 0.0;
        $detalle = [];

        // Permisos aprobados (con o sin goce): no trabajó, no gana propina
        $permisos = Permiso::with('tipoPermiso')
            ->where('empleado_id', $empleadoId)
            ->where('estado', 'aprobado')
            ->whereBetween('fecha', [$desde->toDateString(), $hasta->toDateString()])
            ->get();

        foreach ($permisos as $p) {
            $dias = (float) ($p->dias ?? ($p->horas_solicitadas ? $p->horas_solicitadas / 8 : 0));
            if ($dias > 0) {
                $sinGoce = $p->tipoPermiso && $p->tipoPermiso->categoria === 'sin_goce';
                $total += $dias;
                $detalle[] = ['tipo' => $sinGoce ? 'permiso_sin_goce' : 'permiso_con_goce', 'dias' => $dias, 'fecha' => $p->fecha?->toDateString()];
            }
        }

        // Incapacidades
        $incapacidades = Incapacidad::where('empleado_id', $empleadoId)
            ->where('fecha_inicio', '<=', $hasta->toDateString())
            ->where('fecha_fin', '>=', $desde->toDateString())
            ->get();

        foreach ($incapacidades as $inc) {
            $diasEnQ = $this->diasSolapados(
                Carbon::parse($inc->fecha_inicio),
                Carbon::parse($inc->fecha_fin),
                $desde, $hasta
            );
            if ($inc->tipo_institucion === 'privada') {
                if ($diasEnQ > 0) {
                    $total += $diasEnQ;
                    $detalle[] = ['tipo' => 'incapacidad_privada', 'dias' => $diasEnQ];
                }
            } elseif ($diasEnQ > 0) {
                // ISSS u otra: todos los días de la incapacidad dentro de la quincena
                $total += $diasEnQ;
                $detalle[] = ['tipo' => 'incapacidad_isss', 'dias' => $diasEnQ];
            }
        }

        // Vacaciones aprobadas: días dentro de la quincena
        $vacaciones = \App\Models\RRHH\Vacacion::where('empleado_id', $empleadoId)
            ->where('estado', 'aprobado')
            ->where('fecha_inicio', '<=', $hasta->toDateString())
            ->where('fecha_fin', '>=', $desde->toDateString())
            ->get();
        foreach ($vacaciones as $v) {
            $diasEnQ = $this->diasSolapados(Carbon::parse($v->fecha_inicio), Carbon::parse($v->fecha_fin), $desde, $hasta);
            if ($diasEnQ > 0) {
                $total += $diasEnQ;
                $detalle[] = ['tipo' => 'vacaciones', 'dias' => $diasEnQ];
            }
        }

        // Ausencias injustificadas
        $ausencias = AusenciaInjustificada::where('empleado_id', $empleadoId)
            ->whereBetween('fecha', [$desde->toDateString(), $hasta->toDateString()])
            ->get();

        foreach ($ausencias as $a) {
            $total += 1;
            $detalle[] = ['tipo' => 'ausencia_injustificada', 'dias' => 1, 'fecha' => $a->fecha instanceof Carbon ? $a->fecha->toDateString() : $a->fecha];
        }
        // Suspensiones disciplinarias
        $diasSusp = DiaSuspension::whereHas('amonestacion', fn($q) => $q
            ->where('empleado_id', $empleadoId)
            ->where('estado', 'aprobado')
            ->where('aplica_suspension', true)
            ->where('invalidada', false)
        )->whereBetween('fecha', [$desde->toDateString(), $hasta->toDateString()])->get(['fecha']);
        $suspensiones = $diasSusp->count();

        if ($suspensiones > 0) {
            $total += $suspensiones;
            $detalle[] = ['tipo' => 'suspension', 'dias' => $suspensiones];
        }

        // Pérdida de séptimo: 1 día por semana (lunes a domingo) con ausencia injustificada o suspensión,
        // igual que en la planilla
        foreach (\App\Services\RRHH\PlanillaSalariosService::semanasConAusencia($ausencias->concat($diasSusp)) as $lunes) {
            $total += 1;
            $detalle[] = ['tipo' => 'perdida_septimo', 'dias' => 1, 'fecha' => $lunes];
        }

        // Suspensión de propina (amonestación aprobada): solo afecta la propina, no el salario
        $susProp = \App\Models\RRHH\Amonestacion::where('empleado_id', $empleadoId)
            ->where('estado', 'aprobado')->where('aplica_suspension_propina', true)->where('invalidada', false)
            ->get(['dias_suspension_propina']);
        $diasSP = 0;
        foreach ($susProp as $am) {
            foreach ((array) ($am->dias_suspension_propina ?? []) as $d) {
                $fd = is_array($d) ? ($d['fecha'] ?? null) : $d;
                if ($fd && $fd >= $desde->toDateString() && $fd <= $hasta->toDateString()) $diasSP++;
            }
        }
        if ($diasSP > 0) {
            $total += $diasSP;
            $detalle[] = ['tipo' => 'suspension_propina', 'dias' => $diasSP];
        }

        return ['dias_no_laborados' => round($total, 2), 'detalle' => $detalle];
    }

    /**
     * Días solapados entre un rango [inicio, fin] y la quincena [desde, hasta].
     */
    private function diasSolapados(Carbon $inicio, Carbon $fin, Carbon $desde, Carbon $hasta): int
    {
        $solapado_inicio = $inicio->max($desde);
        $solapado_fin    = $fin->min($hasta);
        if ($solapado_fin < $solapado_inicio) return 0;
        return $solapado_inicio->diffInDays($solapado_fin) + 1;
    }

    /**
     * Calcula los días efectivos de un empleado en el período considerando
     * fecha de ingreso (si entró dentro de la quincena) y fecha de baja.
     * Retorna días máximos disponibles (antes de restar ausencias).
     */
    public function diasMaxDisponibles(int $empleadoId, Carbon $desde, Carbon $hasta): int
    {
        $emp = DB::connection('pgsql')
            ->table('empleados')
            ->where('id', $empleadoId)
            ->select('fecha_ingreso')
            ->first();

        $inicio = $desde->copy();
        $fin    = $hasta->copy();

        // Salida registrada (despido, renuncia, abandono): cuenta hasta su último día
        $salida = $this->fechaSalida($empleadoId);
        // (una baja anterior a un reingreso no cuenta)
        // (empleados no tiene fecha_baja: la salida viene de desvinculaciones)
        if ($salida && (empty($emp?->fecha_ingreso) || $salida >= substr((string) $emp->fecha_ingreso, 0, 10))) {
            $emp = (object) array_merge((array) $emp, ['fecha_baja' => $salida]);
        }

        if ($emp) {
            if ($emp->fecha_ingreso) {
                $fi = Carbon::parse($emp->fecha_ingreso);
                if ($fi->gt($hasta)) return 0; // No había ingresado
                if ($fi->gt($inicio)) $inicio = $fi;
            }
            if (!empty($emp->fecha_baja)) {
                $fb = Carbon::parse($emp->fecha_baja);
                if ($fb->lt($desde)) return 0; // Ya había salido
                if ($fb->lt($fin)) $fin = $fb;
            }
        }

        return max(0, $inicio->diffInDays($fin) + 1);
    }

    /**
     * Propina fija mensual vigente: primero la de la persona, si no la de su plaza. Null si no tiene.
     */
    public function resolverFija(int $empleadoId, Carbon $fecha): ?float
    {
        $f = $fecha->toDateString();
        $vig = fn ($q) => $q->where('activo', true)->where('fecha_desde', '<=', $f)
            ->where(fn ($w) => $w->whereNull('fecha_hasta')->orWhere('fecha_hasta', '>=', $f));
        $porPersona = \App\Models\RRHH\PropinaFija::where('empleado_id', $empleadoId)->where($vig)
            ->orderByDesc('fecha_desde')->value('monto_mensual');
        if ($porPersona !== null) return (float) $porPersona;
        $plazaId = DB::connection('pgsql')->table('empleados')->where('id', $empleadoId)->value('plaza_id');
        if (!$plazaId) return null;
        $porPlaza = \App\Models\RRHH\PropinaFija::where('plaza_id', $plazaId)->whereNull('empleado_id')->where($vig)
            ->orderByDesc('fecha_desde')->value('monto_mensual');
        return $porPlaza !== null ? (float) $porPlaza : null;
    }

    /**
     * Obtiene el sobrante pendiente acumulado de la sucursal (de períodos anteriores).
     */
    public function getSobrantePendiente(int $sucursalId): float
    {
        return (float) PropinaSobrante::where('sucursal_id', $sucursalId)
            ->whereIn('estado', ['pendiente', 'parcial'])
            ->sum('monto_pendiente');
    }

    /**
     * Resuelve la propina adicional configurada para cargo+sucursal.
     */
    public function resolverAdicional(int $cargoId, int $sucursalId): float
    {
        // Buscar config específica de cargo+sucursal, luego solo cargo
        $config = PropinaAdicionalConfig::where('activa', true)
            ->where('cargo_id', $cargoId)
            ->where('sucursal_id', $sucursalId)
            ->first()
            ?? PropinaAdicionalConfig::where('activa', true)
                ->where('cargo_id', $cargoId)
                ->whereNull('sucursal_id')
                ->first();

        return $config ? (float) $config->monto : 0.0;
    }

    /**
     * Genera o recalcula todos los detalles de un período.
     * Requiere que el período ya tenga venta_quincena y propina_total_recolectada.
     */
    public function calcularPeriodo(PropinaPeriodo $periodo): PropinaPeriodo
    {
        $config = PropinaConfigSucursal::where('sucursal_id', $periodo->sucursal_id)->first();
        $pctPropina  = $config ? (float) $config->pct_propina_sobre_venta      : 0.10;
        $pctDist     = $config ? (float) $config->pct_distribucion_empleados    : 0.65;
        $diasQ       = $periodo->dias_quincena;

        $desde = Carbon::parse($periodo->fecha_inicio);
        $hasta = Carbon::parse($periodo->fecha_fin);

        // Cargar empleados activos de la sucursal en el período
        $empleados = DB::connection('pgsql')
            ->table('empleados as e')
            ->join('cargos as c', 'c.id', '=', 'e.cargo_id')
            ->where('e.sucursal_id', $periodo->sucursal_id)
            ->where(fn($q) => $q
                ->whereNull('e.fecha_ingreso')
                ->orWhere('e.fecha_ingreso', '<=', $hasta->toDateString())
            )
            ->select('e.id as empleado_id', 'e.cargo_id', 'c.nombre as cargo_nombre',
                     'e.fecha_ingreso', 'e.activo')
            ->get()
            // Inactivos: solo si salieron dentro o después del período (su última propina)
            ->filter(function ($e) use ($desde) {
                if ($e->activo) return true;
                $salida = $this->fechaSalida((int) $e->empleado_id);
                return $salida !== null && $salida >= $desde->toDateString();
            })
            ->values();

        // Calcular puntos totales
        $puntosTotal = 0.0;
        $empDatos = [];
        $excluidos = [];

        foreach ($empleados as $emp) {
            $puntoRes = $this->resolverPuntos($emp->empleado_id, $emp->cargo_id, $desde);
            if ($puntoRes === null) { $excluidos[$emp->empleado_id] = 'Su cargo (' . $emp->cargo_nombre . ' #' . $emp->cargo_id . ') o un ajuste por persona no aplica propina'; continue; }

            $diasMax  = $this->diasMaxDisponibles($emp->empleado_id, $desde, $hasta);
            if ($diasMax <= 0) { $excluidos[$emp->empleado_id] = 'Sin días en el período (ingreso o salida)'; continue; }

            $puntosTotal += $puntoRes['puntos'];
            $empDatos[] = [
                'empleado_id' => $emp->empleado_id,
                'cargo_id'    => $emp->cargo_id,
                'puntos'      => $puntoRes['puntos'],
                'fuente'      => $puntoRes['fuente'],
                'dias_max'    => $diasMax,
                // Propina adicional fija mensual (persona > plaza): va ENCIMA de los puntos
                'fija_mensual'=> $this->resolverFija((int) $emp->empleado_id, $desde),
            ];
        }

        // ── Modo híbrido ─────────────────────────────────────────────────────
        // La venta se carga como TOTAL VENTA del reporte (con IVA): la propina se calcula sobre la venta sin IVA,
        // bajada al escalón (p. ej. de $1,000). Lo que queda arriba del escalón va al fondo de la sucursal.
        $ventaSinIva   = round((float) $periodo->venta_quincena / 1.13, 2);
        $escalon       = $config ? (float) ($config->escalon_venta ?? 0) : 0.0;
        $ventaEscalon  = $escalon > 0 ? floor($ventaSinIva / $escalon) * $escalon : $ventaSinIva;
        $bolsaCompleta = round($ventaSinIva * $pctPropina * $pctDist, 2);
        // Sucursal con propina fija (Aeropuerto 1, Malcriadas): monto MENSUAL POR PERSONA, sin depender de la venta
        // ni de los puntos. Cada quincena le toca la mitad, proporcional a sus días laborados.
        $fijoMensual   = $config ? (float) ($config->monto_fijo_mensual ?? 0) : 0.0;
        $fijoQuincena  = round($fijoMensual / 2, 2);

        // Días laborados de cada persona, puntos efectivos (proporcionales a días) y fijas
        $puntosEfectivos = 0.0;
        $totalFijas      = 0.0;
        foreach ($empDatos as $i => $emp) {
            $aus      = $this->calcDiasNoLaborados($emp['empleado_id'], $desde, $hasta);
            $diasNoLab = min($aus['dias_no_laborados'], $emp['dias_max']);
            $diasLab   = max(0, $emp['dias_max'] - $diasNoLab);
            $fraccion  = $diasQ > 0 ? min($diasLab, $diasQ) / $diasQ : 0.0;
            $empDatos[$i] += ['aus' => $aus, 'dias_no_lab' => $diasNoLab, 'dias_lab' => $diasLab, 'fraccion' => $fraccion];
            $puntosEfectivos += $emp['puntos'] * $fraccion;
        }

        $puntosTabla = ($config && $config->puntos_tabla !== null) ? (float) $config->puntos_tabla : null;
        if ($fijoMensual > 0) {
            $propinaTabla = round($fijoQuincena * count($empDatos), 2);
            $valorPunto   = 0.0;
            $divisor      = 0.0;
        } else {
            $propinaTabla = round($ventaEscalon * $pctPropina * $pctDist, 2);
            $bolsaPuntos  = $propinaTabla;
            // Divisor = el mayor entre la tabla y los puntos efectivos: con vacantes no se infla el punto
            // (lo no repartido va al fondo); con temporales de más, la bolsa alcanza para todos.
            $divisor      = max($puntosTabla ?? 0.0, $puntosEfectivos);
            $valorPunto   = $divisor > 0 ? round($bolsaPuntos / $divisor, 4) : 0.0;
        }

        // Piso: si el punto cae bajo el % del promedio de las últimas quincenas, el fondo lo completa
        $sobrantePendiente = $this->getSobrantePendiente($periodo->sucursal_id);
        $valorPiso = 0.0;
        $complemento = 0.0;
        if ($fijoMensual <= 0 && $valorPunto > 0 && $puntosEfectivos > 0) {
            $n = $config ? (int) ($config->quincenas_piso ?? 6) : 6;
            $prom = (float) PropinaPeriodo::where('sucursal_id', $periodo->sucursal_id)
                ->where('fecha_inicio', '<', $periodo->fecha_inicio)
                ->whereIn('estado', ['aprobado', 'integrado'])
                ->where('valor_punto_propina', '>', 0)
                ->orderByDesc('fecha_inicio')->limit(max(1, $n))
                ->pluck('valor_punto_propina')->avg();
            $valorPiso = round($prom * ($config ? (float) ($config->pct_piso ?? 0.8) : 0.8), 4);
            if ($valorPiso > $valorPunto && $sobrantePendiente > 0) {
                $complemento = round(min(($valorPiso - $valorPunto) * $puntosEfectivos, $sobrantePendiente), 2);
            }
        }
        $complementoPorPunto = $puntosEfectivos > 0 ? $complemento / $puntosEfectivos : 0.0;

        // Calcular y upsert detalles por empleado
        $totalRepartido  = 0.0;
        $pagadoDeBolsa   = 0.0;
        $complementoReal = 0.0;

        // Propina adicional cargada por persona para esta quincena (tiene prioridad sobre la de cargo/sucursal)
        $adicionalPersona = DB::connection('rrhh')->table('propina_adicional_empleado')
            ->where('anio', $periodo->anio)->where('mes', $periodo->mes)->where('quincena', $periodo->quincena)
            ->pluck('monto', 'empleado_id');

        foreach ($empDatos as $emp) {
            $diasLab = $emp['dias_lab'];
            $sobranteAplic = 0.0;
            if ($fijoMensual > 0) {
                $propinaDiaria = $diasQ > 0 ? round($fijoQuincena / $diasQ, 4) : 0.0;
                $propinaQ      = $diasQ > 0 ? round($fijoQuincena * $emp['fraccion'], 2) : 0.0;
            } else {
                $propinaDiaria = $diasQ > 0 ? round($valorPunto * $emp['puntos'] / $diasQ, 4) : 0.0;
                $propinaQ      = round($valorPunto * $emp['puntos'] * $emp['fraccion'], 2);
                $sobranteAplic = round($complementoPorPunto * $emp['puntos'] * $emp['fraccion'], 2);
            }
            $pagadoDeBolsa   += $propinaQ;
            $complementoReal += $sobranteAplic;
            // Adicional: la cargada para esta quincena > la fija mensual de la persona/plaza (mitad por quincena,
            // completa como en el Excel) > la configurada por cargo/sucursal
            if (isset($adicionalPersona[$emp['empleado_id']])) {
                $adicional = (float) $adicionalPersona[$emp['empleado_id']];
            } elseif ($emp['fija_mensual'] !== null) {
                $adicional = round((float) $emp['fija_mensual'] / 2, 2);
                $totalFijas += $adicional;
            } else {
                $adicional = $this->resolverAdicional($emp['cargo_id'], $periodo->sucursal_id);
            }
            $total          = round($propinaQ + $sobranteAplic + $adicional, 2);

            $totalRepartido += $total;

            PropinaDetalle::updateOrCreate(
                ['periodo_id' => $periodo->id, 'empleado_id' => $emp['empleado_id']],
                [
                    'puntos_propina'    => $emp['puntos'],
                    'fuente_puntos'     => $emp['fuente'],
                    'dias_quincena'     => $diasQ,
                    'dias_no_laborados' => $emp['dias_no_lab'],
                    'dias_laborados'    => $diasLab,
                    'detalle_ausencias' => $emp['aus']['detalle'],
                    'propina_diaria'    => $propinaDiaria,
                    'propina_quincena'  => $propinaQ,
                    'sobrante_aplicado' => $sobranteAplic,
                    'propina_adicional' => $adicional,
                    'total_propina'     => $total,
                    'incluido'          => true,
                ]
            );
        }

        // Líneas de cálculos anteriores de personas que ya no entran: quedan fuera del pago, con el motivo
        $ids = array_column($empDatos, 'empleado_id');
        PropinaDetalle::where('periodo_id', $periodo->id)->whereNotIn('empleado_id', $ids ?: [0])->get()
            ->each(fn ($d) => $d->update([
                'incluido' => false,
                'notas'    => 'Fuera del cálculo: ' . ($excluidos[$d->empleado_id] ?? 'ya no pertenece a la sucursal en este período'),
            ]));

        // Totales del período
        $recolectada = (float) $periodo->propina_total_recolectada;
        $retencion   = round($recolectada - $totalRepartido, 2);
        $excedente   = round($totalRepartido - $propinaTabla, 2);
        // Al fondo: la bolsa completa (sin escalón) menos lo pagado por puntos.
        // Incluye lo de arriba del escalón, vacantes (tabla > puntos efectivos) y días no laborados.
        $sobrGen     = $fijoMensual > 0 ? 0.0 : max(0.0, round($bolsaCompleta - $pagadoDeBolsa, 2));

        $periodo->update([
            'propina_tabla'           => $propinaTabla,
            'puntos_totales'          => round($fijoMensual > 0 ? $puntosTotal : $divisor, 2),
            'valor_punto_propina'     => $valorPunto,
            'propina_repartida'       => round($totalRepartido, 2),
            'retencion_monto'         => max(0, $retencion),
            'retencion_pct'           => $recolectada > 0 ? round(max(0, $retencion) / $recolectada, 4) : 0,
            'excedente_vs_tabla'      => $excedente,
            'sobrante_generado'       => $sobrGen,
            'sobrante_aplicado_monto' => round($complementoReal, 2),
            'venta_sin_iva'           => $ventaSinIva,
            'venta_escalon'           => $ventaEscalon,
            'puntos_tabla'            => $puntosTabla,
            'puntos_efectivos'        => round($puntosEfectivos, 4),
            'valor_punto_piso'        => $valorPiso,
            'total_fijas'             => round($totalFijas, 2),
            'estado'                  => 'calculado',
        ]);

        return $periodo->fresh();
    }

    /**
     * Aprueba el período: el sobrante generado entra al fondo de la sucursal y lo usado
     * para completar el piso se descuenta del fondo (del sobrante más antiguo al más nuevo).
     */
    public function aprobarPeriodo(PropinaPeriodo $periodo, int $userId): PropinaPeriodo
    {
        DB::connection('rrhh')->transaction(function () use ($periodo, $userId) {
            // Descontar del fondo lo aplicado al piso
            $porUsar = round((float) $periodo->sobrante_aplicado_monto, 2);
            if ($porUsar > 0) {
                $fondo = PropinaSobrante::where('sucursal_id', $periodo->sucursal_id)
                    ->whereIn('estado', ['pendiente', 'parcial'])->where('monto_pendiente', '>', 0)
                    ->orderBy('id')->lockForUpdate()->get();
                foreach ($fondo as $s) {
                    if ($porUsar <= 0) break;
                    $usar = min($porUsar, (float) $s->monto_pendiente);
                    $pend = round((float) $s->monto_pendiente - $usar, 2);
                    $s->update([
                        'monto_distribuido'       => round((float) $s->monto_distribuido + $usar, 2),
                        'monto_pendiente'         => $pend,
                        'estado'                  => $pend > 0 ? 'parcial' : 'distribuido',
                        'periodo_distribucion_id' => $periodo->id,
                    ]);
                    $porUsar = round($porUsar - $usar, 2);
                }
            }

            // El sobrante generado entra al fondo de la sucursal
            if ($periodo->sobrante_generado > 0) {
                PropinaSobrante::create([
                    'sucursal_id'       => $periodo->sucursal_id,
                    'periodo_origen_id' => $periodo->id,
                    'monto_original'    => $periodo->sobrante_generado,
                    'monto_distribuido' => 0,
                    'monto_pendiente'   => $periodo->sobrante_generado,
                    'estado'            => 'pendiente',
                ]);
            }

            $periodo->update([
                'estado'      => 'aprobado',
                'aprobado_por' => $userId,
                'aprobado_en'  => now(),
            ]);
        });

        return $periodo->fresh();
    }

    /**
     * Integra las propinas aprobadas a una planilla existente.
     * Agrega el monto de propina en planilla_lineas de cada empleado.
     */
    public function integrarAPlanilla(PropinaPeriodo $periodo, int $planillaId): int
    {
        $detalles = $periodo->detalles()->where('incluido', true)->get();
        $integrados = 0;

        DB::connection('rrhh')->transaction(function () use ($detalles, $planillaId, $periodo, &$integrados) {
            foreach ($detalles as $det) {
                $linea = DB::connection('rrhh')
                    ->table('planilla_lineas')
                    ->where('planilla_id', $planillaId)
                    ->where('empleado_id', $det->empleado_id)
                    ->first();

                if ($linea) {
                    DB::connection('rrhh')->table('planilla_lineas')
                        ->where('id', $linea->id)
                        ->update([
                            'propina'            => (float) $det->total_propina,
                            'propina_detalle_id' => $det->id,
                            'updated_at'         => now(),
                        ]);
                    $integrados++;
                }
            }

            $periodo->update([
                'estado'     => 'integrado',
                'planilla_id' => $planillaId,
            ]);
        });

        return $integrados;
    }

    /** Fecha efectiva de la baja vigente del empleado (despido, renuncia, abandono), o null. */
    private function fechaSalida(int $empleadoId): ?string
    {
        static $cache = [];
        if (array_key_exists($empleadoId, $cache)) return $cache[$empleadoId];
        $f = DB::connection('rrhh')->table('desvinculaciones')
            ->where('empleado_id', (string) $empleadoId)
            ->where(function ($q) {
                $q->whereNull('estado')->orWhereNotIn('estado', ['pendiente_gerencia_ops', 'pendiente_rrhh', 'retractada', 'rechazado']);
            })
            ->max('fecha_efectiva');
        return $cache[$empleadoId] = $f ? substr((string) $f, 0, 10) : null;
    }
}
