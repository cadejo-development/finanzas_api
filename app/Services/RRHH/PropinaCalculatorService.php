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

        foreach ($empleados as $emp) {
            $puntoRes = $this->resolverPuntos($emp->empleado_id, $emp->cargo_id, $desde);
            if ($puntoRes === null) continue; // Cargo/empleado no aplica propina

            $diasMax  = $this->diasMaxDisponibles($emp->empleado_id, $desde, $hasta);
            if ($diasMax <= 0) continue; // No estuvo en el período

            $puntosTotal += $puntoRes['puntos'];
            $empDatos[] = [
                'empleado_id' => $emp->empleado_id,
                'cargo_id'    => $emp->cargo_id,
                'puntos'      => $puntoRes['puntos'],
                'fuente'      => $puntoRes['fuente'],
                'dias_max'    => $diasMax,
            ];
        }

        // Calcular propina tabla y valor punto
        // La venta se carga como TOTAL VENTA del reporte (con IVA): la propina se calcula sobre la venta sin IVA
        $ventaSinIva   = round((float) $periodo->venta_quincena / 1.13, 2);
        // Sucursal con propina fija (Aeropuerto 1, Malcriadas): monto MENSUAL POR PERSONA, sin depender de la venta
        // ni de los puntos. Cada quincena le toca la mitad, proporcional a sus días laborados.
        $fijoMensual   = $config ? (float) ($config->monto_fijo_mensual ?? 0) : 0.0;
        $fijoQuincena  = round($fijoMensual / 2, 2);
        $propinaTabla  = $fijoMensual > 0
            ? round($fijoQuincena * count($empDatos), 2)
            : round($ventaSinIva * $pctPropina * $pctDist, 2);
        $valorPunto    = ($fijoMensual <= 0 && $puntosTotal > 0) ? round($propinaTabla / $puntosTotal, 4) : 0.0;

        // Sobrante pendiente de períodos anteriores
        $sobrantePendiente = $this->getSobrantePendiente($periodo->sucursal_id);

        // Calcular y upsert detalles por empleado
        $totalRepartido = 0.0;

        // Propina adicional cargada por persona para esta quincena (tiene prioridad sobre la de cargo/sucursal)
        $adicionalPersona = DB::connection('rrhh')->table('propina_adicional_empleado')
            ->where('anio', $periodo->anio)->where('mes', $periodo->mes)->where('quincena', $periodo->quincena)
            ->pluck('monto', 'empleado_id');

        foreach ($empDatos as $emp) {
            $ausencias = $this->calcDiasNoLaborados($emp['empleado_id'], $desde, $hasta);
            $diasNoLab = min($ausencias['dias_no_laborados'], $emp['dias_max']);
            $diasLab   = max(0, $emp['dias_max'] - $diasNoLab);

            $propinaDiaria  = $diasQ > 0
                ? ($fijoMensual > 0 ? round($fijoQuincena / $diasQ, 4) : round($valorPunto * $emp['puntos'] / $diasQ, 4))
                : 0.0;
            $propinaQ       = ($fijoMensual > 0 && $diasQ > 0)
                ? round($fijoQuincena * min($diasLab, $diasQ) / $diasQ, 2)
                : round($propinaDiaria * $diasLab, 2);
            $adicional      = isset($adicionalPersona[$emp['empleado_id']])
                ? (float) $adicionalPersona[$emp['empleado_id']]
                : $this->resolverAdicional($emp['cargo_id'], $periodo->sucursal_id);
            $total          = round($propinaQ + $adicional, 2);

            $totalRepartido += $total;

            PropinaDetalle::updateOrCreate(
                ['periodo_id' => $periodo->id, 'empleado_id' => $emp['empleado_id']],
                [
                    'puntos_propina'    => $emp['puntos'],
                    'fuente_puntos'     => $emp['fuente'],
                    'dias_quincena'     => $diasQ,
                    'dias_no_laborados' => $diasNoLab,
                    'dias_laborados'    => $diasLab,
                    'detalle_ausencias' => $ausencias['detalle'],
                    'propina_diaria'    => $propinaDiaria,
                    'propina_quincena'  => $propinaQ,
                    'sobrante_aplicado' => 0,
                    'propina_adicional' => $adicional,
                    'total_propina'     => $total,
                    'incluido'          => true,
                ]
            );
        }

        // Totales del período
        $recolectada    = (float) $periodo->propina_total_recolectada;
        $retencion      = round($recolectada - $totalRepartido, 2);
        $excedente      = round($totalRepartido - $propinaTabla, 2);
        $sobrGen        = max(0.0, round($recolectada - $propinaTabla - $retencion, 2));

        $periodo->update([
            'propina_tabla'           => $propinaTabla,
            'puntos_totales'          => round($puntosTotal, 2),
            'valor_punto_propina'     => $valorPunto,
            'propina_repartida'       => round($totalRepartido, 2),
            'retencion_monto'         => max(0, $retencion),
            'retencion_pct'           => $recolectada > 0 ? round(max(0, $retencion) / $recolectada, 4) : 0,
            'excedente_vs_tabla'      => $excedente,
            'sobrante_generado'       => $sobrGen,
            'sobrante_aplicado_monto' => 0,
            'estado'                  => 'calculado',
        ]);

        return $periodo->fresh();
    }

    /**
     * Aprueba el período y registra el sobrante generado (queda para la empresa).
     */
    public function aprobarPeriodo(PropinaPeriodo $periodo, int $userId): PropinaPeriodo
    {
        DB::connection('rrhh')->transaction(function () use ($periodo, $userId) {
            // Registrar sobrante si hay
            if ($periodo->sobrante_generado > 0) {
                PropinaSobrante::create([
                    'sucursal_id'       => $periodo->sucursal_id,
                    'periodo_origen_id' => $periodo->id,
                    'monto_original'    => $periodo->sobrante_generado,
                    'monto_distribuido' => 0,
                    // El sobrante queda para la empresa: no se reparte en períodos siguientes
                    'monto_pendiente'   => 0,
                    'estado'            => 'empresa',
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
