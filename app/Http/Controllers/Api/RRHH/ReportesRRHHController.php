<?php

namespace App\Http\Controllers\Api\RRHH;

use App\Models\RRHH\AusenciaInjustificada;
use App\Models\RRHH\ContratoEmpleado;
use App\Models\RRHH\Incapacidad;
use App\Models\RRHH\Permiso;
use App\Models\RRHH\TipoContrato;
use App\Models\RRHH\Vacacion;
use App\Services\RRHH\PlanillaCalculatorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

/**
 * Reporte quincenal de días trabajados / no trabajados / propinas.
 *
 * Días NO trabajados para la quincena seleccionada (descuentos):
 *   - Permisos sin goce (categoria = sin_goce)
 *   - Incapacidades privadas
 *   - Incapacidades ISSS con más de 3 días (los primeros 3 no descuentan)
 *   - Ausencias injustificadas
 *   - Vacaciones
 *   - Suspensiones (amonestaciones con días de suspensión)
 *
 * Días propinas = TODOS los días no trabajados de la quincena ANTERIOR
 * (sin importar el tipo, incluyendo permisos con goce, ISSS, etc.).
 */
class ReportesRRHHController extends RRHHBaseController
{
    public function __construct(private PlanillaCalculatorService $calc) {}

    public function quincena(Request $request): JsonResponse
    {
        try {
        $subordinadosIds = $this->getSubordinadosIds();

        $anio       = (int) ($request->query('anio', now()->year));
        $mes        = (int) ($request->query('mes', now()->month));
        $quincena   = (int) ($request->query('quincena', now()->day <= 15 ? 1 : 2));
        $sucursalId  = $request->query('sucursal_id');
        $deptoId     = $request->query('departamento_id');

        // Calcular rango de fechas de la quincena actual
        [$desdeAct, $hastaAct] = $this->calc->rangoQuincena($anio, $mes, $quincena);

        // Quincena anterior
        [$prevAnio, $prevMes, $prevQ] = $this->calc->quincenaAnterior($anio, $mes, $quincena);
        [$desdePrev, $hastaPrev] = $this->calc->rangoQuincena($prevAnio, $prevMes, $prevQ);

        // Estándar 30 días/mes: cada quincena siempre 15 días (El Salvador)
        $diasQuincena     = PlanillaCalculatorService::DIAS_QUINCENA;
        $diasQuincenaPrev = PlanillaCalculatorService::DIAS_QUINCENA;

        // --- Cargar empleados filtrados ---
        $empleados = $this->getEmpleadosFiltrados($subordinadosIds, $sucursalId, $deptoId);

        // --- Cargar eventos ambas quincenas ---
        $empIds = collect($empleados)->pluck('id')->toArray();

        $permisosAct  = $this->getPermisos($empIds, $desdeAct, $hastaAct);
        $permisosPrev = $this->getPermisos($empIds, $desdePrev, $hastaPrev);

        $incapAct  = $this->getIncapacidades($empIds, $desdeAct, $hastaAct);
        $incapPrev = $this->getIncapacidades($empIds, $desdePrev, $hastaPrev);

        $vacacAct  = $this->getVacaciones($empIds, $desdeAct, $hastaAct);
        $vacacPrev = $this->getVacaciones($empIds, $desdePrev, $hastaPrev);

        $ausAct   = $this->getAusencias($empIds, $desdeAct, $hastaAct);
        $ausPrev  = $this->getAusencias($empIds, $desdePrev, $hastaPrev);

        // --- Horas nocturnas (quincena vencida), extras (quincena actual) y asuetos (quincena vencida) ---
        $horasNocturnasMap = $this->getHorasNocturnas($empIds, $desdePrev, $hastaPrev);
        $horasExtraMap     = $this->getHorasExtra($empIds, $desdeAct, $hastaAct);
        $horasAsuetoMap    = $this->getHorasAsueto($empIds, $desdePrev, $hastaPrev);
        $descuentosMap     = $this->getOrdenesDescuento($empIds, $desdeAct, $hastaAct, $quincena);

        // --- Mapa de tipo de sucursal por empleado (fallback si el join devolvió null) ---
        $sucursalTipoMap = $this->getSucursalTiposMap(
            array_unique(array_column($empleados, 'sucursal_id'))
        );

        // --- Construir report por empleado ---
        $reporte = [];

        foreach ($empleados as $emp) {
            $eid = $emp['id'];

            // Días NO trabajados (actuales — descuentan)
            $diasNoTrabajadosAct = $this->calcDiasNoTrabajadosDescuentos(
                $eid, $permisosAct, $incapAct, $vacacAct, $ausAct, $desdeAct, $hastaAct
            );

            // Tipo de sucursal: usar el del JOIN; si es null, buscar por sucursal_id
            $sucursalTipo = $emp['sucursal_tipo']
                ?? ($sucursalTipoMap[$emp['sucursal_id'] ?? 0] ?? null);

            // Días propinas: solo empleados de sucursales operativas (restaurante)
            // Si la quincena anterior es antes del inicio del sistema → 0 (sin datos históricos)
            $esRestaurante = $sucursalTipo === 'operativa';
            $inicioSistema = Carbon::parse(config('app.rrhh_inicio_propinas', '2026-04-16'));

            if ($esRestaurante && $hastaPrev->gte($inicioSistema)) {
                $eventosPrev = $this->calcDiasTodosEventos(
                    $eid, $permisosPrev, $incapPrev, $vacacPrev, $ausPrev, $desdePrev, $hastaPrev
                );
                $diasPropinas = max(0, $diasQuincenaPrev - $eventosPrev['total']);
            } else {
                $diasPropinas = 0;
            }

            $reporte[] = [
                'empleado_id'        => $eid,
                'codigo'             => $emp['codigo'] ?? null,
                'nombre'             => $emp['nombre'] ?? ($emp['nombre_completo'] ?? '—'),
                'sucursal'           => $emp['sucursal'] ?? null,
                'sucursal_tipo'      => $sucursalTipo,
                'departamento'       => $emp['departamento'] ?? null,
                'cargo'              => $emp['cargo'] ?? null,
                'dias_quincena'      => $diasQuincena,
                'dias_no_trabajados' => $diasNoTrabajadosAct['total'],
                'dias_trabajados'    => max(0, $diasQuincena - $diasNoTrabajadosAct['total']),
                'detalles'           => $diasNoTrabajadosAct['detalles'],
                'dias_propinas'      => $diasPropinas,
                'horas_nocturnas'    => round($horasNocturnasMap[$eid] ?? 0, 2),
                'horas_extra'        => round($horasExtraMap[$eid] ?? 0, 2),
                'horas_asueto'       => round($horasAsuetoMap[$eid] ?? 0, 2),
                'descuentos_quincenal' => round($descuentosMap[$eid] ?? 0, 2),
            ];
        }

        return response()->json([
            'success'   => true,
            'data'      => $reporte,
            'meta' => [
                'anio'        => $anio,
                'mes'         => $mes,
                'quincena'    => $quincena,
                'desde'       => $desdeAct->toDateString(),
                'hasta'       => $hastaAct->toDateString(),
                'prev_desde'  => $desdePrev->toDateString(),
                'prev_hasta'  => $hastaPrev->toDateString(),
            ],
        ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'file'    => $e->getFile() . ':' . $e->getLine(),
            ], 500);
        }
    }

    // ─── Carga de datos ──────────────────────────────────────────────────────

    private function getPermisos(array $empIds, Carbon $desde, Carbon $hasta): \Illuminate\Support\Collection
    {
        return Permiso::with('tipoPermiso')
            ->whereIn('empleado_id', $empIds)
            ->where('estado', 'aprobado')
            ->whereBetween('fecha', [$desde->toDateString(), $hasta->toDateString()])
            ->get();
    }

    private function getIncapacidades(array $empIds, Carbon $desde, Carbon $hasta): \Illuminate\Support\Collection
    {
        return Incapacidad::whereIn('empleado_id', $empIds)
            ->where('fecha_inicio', '<=', $hasta->toDateString())
            ->where('fecha_fin',    '>=', $desde->toDateString())
            ->get();
    }

    private function getVacaciones(array $empIds, Carbon $desde, Carbon $hasta): \Illuminate\Support\Collection
    {
        return Vacacion::whereIn('empleado_id', $empIds)
            ->where('estado', 'aprobado')
            ->where('fecha_inicio', '<=', $hasta->toDateString())
            ->where('fecha_fin',    '>=', $desde->toDateString())
            ->get();
    }

    private function getAusencias(array $empIds, Carbon $desde, Carbon $hasta): \Illuminate\Support\Collection
    {
        return AusenciaInjustificada::whereIn('empleado_id', $empIds)
            ->whereBetween('fecha', [$desde->toDateString(), $hasta->toDateString()])
            ->get();
    }

    private function getEmpleadosFiltrados(array $ids, $sucursalId, $deptoId): array
    {
        if (empty($ids)) return [];

        $query = DB::connection('pgsql')
            ->table('empleados as e')
            ->join('sucursales as s', 's.id', '=', 'e.sucursal_id')
            ->leftJoin('tipos_sucursal as ts', 'ts.id', '=', 's.tipo_sucursal_id')
            ->leftJoin('cargos as c', 'c.id', '=', 'e.cargo_id')
            // Departamento como miembro
            ->leftJoin('departamentos as d', 'd.id', '=', 'e.departamento_id')
            // Departamento como jefe (cuando departamento_id es null)
            ->leftJoin('departamentos as dj', 'dj.jefe_empleado_id', '=', 'e.id')
            ->whereIn('e.id', $ids)
            ->where('e.activo', true);

        if ($sucursalId) {
            $query->where('e.sucursal_id', (int) $sucursalId);
        }

        if ($deptoId) {
            // Incluir miembros y también el jefe del departamento
            $query->where(function ($q) use ($deptoId) {
                $q->where('e.departamento_id', (int) $deptoId)
                  ->orWhere('dj.id', (int) $deptoId);
            });
        }

        return $query
            ->select(
                'e.id',
                'e.codigo',
                DB::raw("CONCAT(e.nombres, ' ', e.apellidos) as nombre"),
                's.nombre as sucursal',
                'ts.codigo as sucursal_tipo',
                'e.sucursal_id',
                'e.departamento_id',
                DB::raw("COALESCE(d.nombre, dj.nombre) as departamento"),
                'c.nombre as cargo'
            )->get()->map(fn($r) => (array) $r)->toArray();
    }

    // ─── Cálculos ─────────────────────────────────────────────────────────────

    /**
     * Días NO trabajados con criterios de descuento (para quincena actual).
     */
    private function calcDiasNoTrabajadosDescuentos(
        int $eid,
        $permisos, $incapacidades, $vacaciones, $ausencias,
        Carbon $desde, Carbon $hasta
    ): array {
        $detalles = [];
        $total    = 0;

        // Permisos sin goce
        foreach ($permisos->where('empleado_id', $eid) as $p) {
            if ($p->tipoPermiso && $p->tipoPermiso->categoria === 'sin_goce') {
                $dias = (float) ($p->dias ?? ($p->horas_solicitadas ? $p->horas_solicitadas / 8 : 0));
                $total += $dias;
                $detalles[] = ['tipo' => 'Permiso sin goce', 'dias' => $dias, 'fecha' => $p->fecha?->toDateString()];
            }
        }

        // Incapacidades privadas (todas) + ISSS solo los días > 3
        foreach ($incapacidades->where('empleado_id', $eid) as $inc) {
            $dias = (int) $inc->dias;
            $diasEnQuincena = $this->diasSolapados($inc->fecha_inicio, $inc->fecha_fin, $desde, $hasta);

            if ($inc->tipo_institucion === 'privada') {
                $total += $diasEnQuincena;
                $detalles[] = ['tipo' => 'Incapacidad privada', 'dias' => $diasEnQuincena, 'fecha' => $inc->fecha_inicio?->toDateString()];
            } elseif ($inc->tipo_institucion === 'isss') {
                // ISSS: primeros 3 días los cubre el empleador, del 4to en adelante descuenta
                $descuento = max(0, $dias - 3);
                $descuentoEnQ = min($descuento, $diasEnQuincena);
                if ($descuentoEnQ > 0) {
                    $total += $descuentoEnQ;
                    $detalles[] = ['tipo' => 'Incapacidad ISSS >3 días', 'dias' => $descuentoEnQ, 'fecha' => $inc->fecha_inicio?->toDateString()];
                }
            }
        }

        // Vacaciones
        foreach ($vacaciones->where('empleado_id', $eid) as $v) {
            $diasEnQ = $this->diasSolapados($v->fecha_inicio, $v->fecha_fin, $desde, $hasta);
            if ($diasEnQ > 0) {
                $total += $diasEnQ;
                $detalles[] = ['tipo' => 'Vacaciones', 'dias' => $diasEnQ, 'fecha' => $v->fecha_inicio?->toDateString()];
            }
        }

        // Ausencias injustificadas
        foreach ($ausencias->where('empleado_id', $eid) as $a) {
            $total += 1;
            $detalles[] = ['tipo' => 'Ausencia injustificada', 'dias' => 1, 'fecha' => $a->fecha?->toDateString()];
        }

        return ['total' => round($total, 2), 'detalles' => $detalles];
    }

    /**
     * TODOS los días sin trabajar (para días propinas de quincena anterior).
     */
    private function calcDiasTodosEventos(
        int $eid,
        $permisos, $incapacidades, $vacaciones, $ausencias,
        Carbon $desde, Carbon $hasta
    ): array {
        $detalles = [];
        $total    = 0;

        foreach ($permisos->where('empleado_id', $eid) as $p) {
            // Días Cadejo son con goce de sueldo — no reducen días laborados ni propinas
            if ($p->tipoPermiso && $p->tipoPermiso->categoria === 'cadejo') continue;
            $dias = (float) ($p->dias ?? ($p->horas_solicitadas ? $p->horas_solicitadas / 8 : 0));
            $total += $dias;
            $tipo = $p->tipoPermiso ? $p->tipoPermiso->nombre : 'Permiso';
            $detalles[] = ['tipo' => $tipo, 'dias' => $dias, 'fecha' => $p->fecha?->toDateString()];
        }

        foreach ($incapacidades->where('empleado_id', $eid) as $inc) {
            $diasEnQ = $this->diasSolapados($inc->fecha_inicio, $inc->fecha_fin, $desde, $hasta);
            if ($diasEnQ > 0) {
                $tipo = $inc->tipo_institucion === 'isss' ? 'Incapacidad ISSS' : 'Incapacidad privada';
                $total += $diasEnQ;
                $detalles[] = ['tipo' => $tipo, 'dias' => $diasEnQ, 'fecha' => $inc->fecha_inicio?->toDateString()];
            }
        }

        foreach ($vacaciones->where('empleado_id', $eid) as $v) {
            $diasEnQ = $this->diasSolapados($v->fecha_inicio, $v->fecha_fin, $desde, $hasta);
            if ($diasEnQ > 0) {
                $total += $diasEnQ;
                $detalles[] = ['tipo' => 'Vacaciones', 'dias' => $diasEnQ, 'fecha' => $v->fecha_inicio?->toDateString()];
            }
        }

        foreach ($ausencias->where('empleado_id', $eid) as $a) {
            $total += 1;
            $detalles[] = ['tipo' => 'Ausencia injustificada', 'dias' => 1, 'fecha' => $a->fecha?->toDateString()];
        }

        return ['total' => round($total, 2), 'detalles' => $detalles];
    }

    /**
     * Calcula cuántos días de un rango [inicio, fin] caen dentro de [desde, hasta].
     */
    private function diasSolapados($inicio, $fin, Carbon $desde, Carbon $hasta): int
    {
        $start = max(Carbon::parse($inicio), $desde);
        $end   = min(Carbon::parse($fin), $hasta);
        return max(0, $start->diffInDays($end) + 1);
    }

    // ─── Endpoint: Horas Quincena ─────────────────────────────────────────────

    /**
     * Reporte completo: días trabajados, horas laboradas, extras y nocturnidades.
     *
     * Para empleados operativos (con horarios_empleado): horas calculadas del schedule.
     * Para empleados administrativos (sin horarios): base = días laborables × 8h,
     * extras = solicitudes aprobadas de horas extras en la quincena.
     * Ambos grupos descuentan permisos sin goce e incapacidades por horas.
     */
    public function horasQuincena(Request $request): JsonResponse
    {
        try {
            $subordinadosIds = $this->getSubordinadosIds();

            $anio      = (int) ($request->query('anio', now()->year));
            $mes       = (int) ($request->query('mes', now()->month));
            $quincena  = (int) ($request->query('quincena', now()->day <= 15 ? 1 : 2));
            $sucursalId = $request->query('sucursal_id');
            $deptoId    = $request->query('departamento_id');

            [$desde, $hasta] = $this->calc->rangoQuincena($anio, $mes, $quincena);
            $diasQuincena    = PlanillaCalculatorService::DIAS_QUINCENA;

            // Período VENCIDO para extras/nocturnidades (mismo criterio que PlanillaSalariosService)
            // Q1 de pago → horarios del 16-fin del mes ANTERIOR
            // Q2 de pago → horarios del 1-15 del mes ACTUAL
            if ($quincena === 1) {
                $mesV  = $mes === 1 ? 12 : $mes - 1;
                $anioV = $mes === 1 ? $anio - 1 : $anio;
                $desdeVenc = Carbon::create($anioV, $mesV, 16);
                $hastaVenc = Carbon::create($anioV, $mesV)->endOfMonth()->startOfDay();
            } else {
                $desdeVenc = Carbon::create($anio, $mes, 1);
                $hastaVenc = Carbon::create($anio, $mes, 15);
            }

            $empleados = $this->getEmpleadosFiltrados($subordinadosIds, $sucursalId, $deptoId);
            $empIds    = collect($empleados)->pluck('id')->toArray();

            // Ausencias (para días no trabajados y descuento de horas) — período actual
            $permisosAct = $this->getPermisos($empIds, $desde, $hasta);
            $incapAct    = $this->getIncapacidades($empIds, $desde, $hasta);
            $vacacAct    = $this->getVacaciones($empIds, $desde, $hasta);
            $ausAct      = $this->getAusencias($empIds, $desde, $hasta);

            // Horas laboradas del período actual
            $horasActual = $this->getHorasDetalle($empIds, $desde, $hasta);

            // Extras y nocturnidades del período VENCIDO (lo que se cobra en esta quincena)
            $horasVencido = $this->getHorasDetalle($empIds, $desdeVenc, $hastaVenc);

            // Extras de solicitudes aprobadas (principalmente admin sin horarios)
            $extrasMap = $this->getHorasExtrasSolicitudes($empIds, $anio, $mes, $quincena);

            // Días laborables Mon-Fri en el período (base para admin)
            $diasLaborables = $this->diasLaborablesEnPeriodo($desde, $hasta);

            $reporte = [];
            foreach ($empleados as $emp) {
                $eid = $emp['id'];

                // Días no trabajados
                $noTrabajados = $this->calcDiasNoTrabajadosDescuentos(
                    $eid, $permisosAct, $incapAct, $vacacAct, $ausAct, $desde, $hasta
                );

                $horariosAct  = $horasActual[$eid] ?? null;
                $horariosVenc = $horasVencido[$eid] ?? null;
                $tieneHorarios = $horariosAct !== null && $horariosAct['laboradas'] > 0;

                if ($tieneHorarios) {
                    // Laboradas: período actual
                    $hLaboradas = $horariosAct['laboradas'];
                    // Extras y nocturnidades: período VENCIDO (lo que se pagará en esta quincena)
                    $hNocturnas = $horariosVenc !== null ? $horariosVenc['nocturnas'] : 0.0;
                    $hExtra     = ($horariosVenc !== null ? $horariosVenc['extra'] : 0.0) + ($extrasMap[$eid] ?? 0);
                } else {
                    // Admin sin horarios: base días laborables × 8h, restar permisos e incapacidades
                    $horasAusencia = $this->calcHorasAusencias($eid, $permisosAct, $incapAct, $desde, $hasta);
                    $hLaboradas = max(0.0, $diasLaborables * 8.0 - $horasAusencia);
                    $hNocturnas = 0.0;
                    $hExtra     = $extrasMap[$eid] ?? 0;
                }

                $hLaboradas = round($hLaboradas, 2);
                $pct = $hLaboradas > 0 ? round($hNocturnas / $hLaboradas * 100, 1) : 0;

                $reporte[] = [
                    'empleado_id'        => $eid,
                    'codigo'             => $emp['codigo'] ?? null,
                    'nombre'             => $emp['nombre'] ?? '—',
                    'sucursal'           => $emp['sucursal'] ?? null,
                    'sucursal_tipo'      => $emp['sucursal_tipo'] ?? null,
                    'departamento'       => $emp['departamento'] ?? null,
                    'cargo'              => $emp['cargo'] ?? null,
                    'dias_quincena'      => $diasQuincena,
                    'dias_no_trabajados' => $noTrabajados['total'],
                    'dias_trabajados'    => max(0, $diasQuincena - $noTrabajados['total']),
                    'detalles'           => $noTrabajados['detalles'],
                    'horas_laboradas'    => $hLaboradas,
                    'horas_nocturnas'    => round($hNocturnas, 2),
                    'horas_extra'        => round($hExtra, 2),
                    'pct_nocturnas'      => $pct,
                    'es_admin'           => !$tieneHorarios,
                ];
            }

            return response()->json([
                'success' => true,
                'data'    => $reporte,
                'meta'    => [
                    'anio'              => $anio,
                    'mes'               => $mes,
                    'quincena'          => $quincena,
                    'desde'             => $desde->toDateString(),
                    'hasta'             => $hasta->toDateString(),
                    'dias_laborables'   => $diasLaborables,
                    'vencido_desde'     => $desdeVenc->toDateString(),
                    'vencido_hasta'     => $hastaVenc->toDateString(),
                ],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'file'    => $e->getFile() . ':' . $e->getLine(),
            ], 500);
        }
    }

    /**
     * Horas extras de solicitudes aprobadas para una quincena de trabajo.
     * Agrupa por empleado_id y suma las horas.
     */
    private function getHorasExtrasSolicitudes(array $empIds, int $anio, int $mes, int $quincena): array
    {
        if (empty($empIds)) return [];

        $rows = DB::connection('rrhh')
            ->table('horas_extras_solicitudes')
            ->whereIn('empleado_id', $empIds)
            ->where('estado', 'aprobada')
            ->where('quincena_trabajo_anio', $anio)
            ->where('quincena_trabajo_mes',  $mes)
            ->where('quincena_trabajo_num',  $quincena)
            ->get(['empleado_id', 'horas']);

        $result = [];
        foreach ($rows as $r) {
            $eid = (int) $r->empleado_id;
            $result[$eid] = ($result[$eid] ?? 0.0) + (float) $r->horas;
        }
        return $result;
    }

    /**
     * Cuenta días laborables (lunes–viernes) entre $desde y $hasta inclusive.
     */
    private function diasLaborablesEnPeriodo(Carbon $desde, Carbon $hasta): int
    {
        $count   = 0;
        $current = $desde->copy();
        while ($current->lte($hasta)) {
            if (!$current->isSaturday() && !$current->isSunday()) {
                $count++;
            }
            $current->addDay();
        }
        return $count;
    }

    /**
     * Horas de ausencia que reducen las horas laboradas (8h por día ausente):
     *   - Permisos sin goce
     *   - Incapacidades privadas
     *   - Incapacidades ISSS días > 3
     */
    private function calcHorasAusencias(
        int $eid,
        $permisos,
        $incapacidades,
        Carbon $desde,
        Carbon $hasta
    ): float {
        $horas = 0.0;

        foreach ($permisos->where('empleado_id', $eid) as $p) {
            if ($p->tipoPermiso && $p->tipoPermiso->categoria === 'sin_goce') {
                $dias = (float) ($p->dias ?? ($p->horas_solicitadas ? $p->horas_solicitadas / 8 : 0));
                $horas += $dias * 8;
            }
        }

        foreach ($incapacidades->where('empleado_id', $eid) as $inc) {
            $diasEnQ   = $this->diasSolapados($inc->fecha_inicio, $inc->fecha_fin, $desde, $hasta);
            $totalDias = (int) $inc->dias;
            if ($inc->tipo_institucion === 'privada') {
                $horas += $diasEnQ * 8;
            } elseif ($inc->tipo_institucion === 'isss') {
                $descuento = max(0, min($totalDias - 3, $diasEnQ));
                $horas += $descuento * 8;
            }
        }

        return $horas;
    }

    /**
     * Devuelve horas_laboradas, horas_nocturnas y horas_extra por empleado.
     * Consolidado: una sola pasada sobre horarios_empleado.
     *
     * @return array<int, array{laboradas:float, nocturnas:float, extra:float}>
     */
    private function getHorasDetalle(array $empIds, Carbon $desde, Carbon $hasta): array
    {
        if (empty($empIds)) return [];

        $horarios = DB::connection('pgsql')
            ->table('horarios_empleado')
            ->whereIn('empleado_id', $empIds)
            ->whereBetween('fecha', [$desde->toDateString(), $hasta->toDateString()])
            ->where('tipo', 'normal')
            ->whereNotNull('hora_inicio')
            ->whereNotNull('hora_fin')
            ->get(['empleado_id', 'fecha', 'hora_inicio', 'hora_fin']);

        $timeToMins = function (string $t): int {
            [$hh, $mm] = array_pad(explode(':', $t), 2, '0');
            return (int) $hh * 60 + (int) $mm;
        };

        $noctMins = function (int $inicio, int $fin): int {
            $noct = 0;
            $z2s = max($inicio, 19 * 60); $z2e = min($fin, 24 * 60);
            if ($z2e > $z2s) $noct += $z2e - $z2s;
            if ($fin > 24 * 60) $noct += min($fin, 30 * 60) - 24 * 60;
            return $noct;
        };

        $incap = \App\Services\RRHH\PlanillaSalariosService::diasIncapacidad($empIds, $desde->toDateString(), $hasta->toDateString());

        // Agrupar por empleado → semana ISO → fecha → turnos
        $byEmpSemana = [];
        foreach ($horarios as $h) {
            $eid     = (int) $h->empleado_id;
            $weekKey = Carbon::parse($h->fecha)->format('o-W');
            $byEmpSemana[$eid][$weekKey][$h->fecha][] = $h;
        }

        $result = [];
        foreach ($byEmpSemana as $eid => $semanas) {
            $result[$eid] = ['laboradas' => 0.0, 'nocturnas' => 0.0, 'extra' => 0.0];
            foreach ($semanas as $diasSemana) {
                $totalMinSemana  = 0;
                $totalNoctSemana = 0;
                foreach ($diasSemana as $turnos) {
                    foreach ($turnos as $t) {
                        $ini = $timeToMins($t->hora_inicio);
                        $fin = $timeToMins($t->hora_fin);
                        if ($fin <= $ini) $fin += 24 * 60;
                        $totalMinSemana  += ($fin - $ini);
                        // Día de incapacidad: no se labora, no suma nocturnidad
                        if (!isset($incap[$eid][substr((string) $t->fecha, 0, 10)])) $totalNoctSemana += $noctMins($ini, $fin);
                    }
                }
                $horasSemana = $totalMinSemana / 60;
                $noctSemana  = $totalNoctSemana / 60;

                $result[$eid]['laboradas'] += $horasSemana;
                $result[$eid]['nocturnas'] += $noctSemana;
                // Art. 161 CT-SV: extras = horas que superan 44 semanales
                $result[$eid]['extra']     += max(0.0, $horasSemana - 44.0);
            }
        }

        return $result;
    }

    /**
     * Suma de descuentos quincenales de órdenes de descuento activas.
     * Usa monto_q1 para la 1ra quincena, monto_q2 para la 2da.
     *
     * @return array<int, float>  empleado_id => monto_total_descuento
     */
    private function getOrdenesDescuento(array $empIds, Carbon $desde, Carbon $hasta, int $quincena): array
    {
        if (empty($empIds)) return [];

        $rows = DB::connection('pgsql')
            ->table('ordenes_descuento')
            ->whereIn('empleado_id', $empIds)
            ->where('estado_id', 1) // Activa
            ->where('fecha_inicio', '<=', $hasta->toDateString())
            ->where(function ($q) use ($desde) {
                $q->whereNull('fecha_fin')
                  ->orWhere('fecha_fin', '>=', $desde->toDateString());
            })
            ->get(['empleado_id', 'monto_q1', 'monto_q2']);

        $result = [];
        foreach ($rows as $r) {
            $eid   = (int) $r->empleado_id;
            $monto = $quincena === 1 ? (float) $r->monto_q1 : (float) $r->monto_q2;
            $result[$eid] = ($result[$eid] ?? 0.0) + $monto;
        }
        return $result;
    }

    /**
     * Calcula horas nocturnas por empleado en la quincena (Art. 161 CT-SV).
     * Zonas: 00:00–06:00 y 19:00–24:00 (incluyendo crucen de medianoche).
     *
     * @return array<int, float>  empleado_id => horas_nocturnas
     */
    private function getHorasNocturnas(array $empIds, Carbon $desde, Carbon $hasta): array
    {
        if (empty($empIds)) return [];

        $horarios = DB::connection('pgsql')
            ->table('horarios_empleado')
            ->whereIn('empleado_id', $empIds)
            ->whereBetween('fecha', [$desde->toDateString(), $hasta->toDateString()])
            ->where('tipo', 'normal')
            ->whereNotNull('hora_inicio')
            ->whereNotNull('hora_fin')
            ->get(['empleado_id', 'hora_inicio', 'hora_fin']);

        $result = [];

        $timeToMins = function (string $t): int {
            [$hh, $mm] = array_pad(explode(':', $t), 2, '0');
            return (int) $hh * 60 + (int) $mm;
        };

        foreach ($horarios as $h) {
            $eid = (int) $h->empleado_id;
            if (!isset($result[$eid])) $result[$eid] = 0.0;

            $inicio = $timeToMins($h->hora_inicio);
            $fin    = $timeToMins($h->hora_fin);
            if ($fin <= $inicio) $fin += 24 * 60; // cruza medianoche

            $noct = 0;

            // 19:00–24:00 (parte nocturna antes de medianoche)
            $z2s = max($inicio, 19 * 60);
            $z2e = min($fin, 24 * 60);
            if ($z2e > $z2s) $noct += $z2e - $z2s;

            // 00:00–06:00 del día siguiente (solo para turnos que cruzan medianoche desde la noche)
            if ($fin > 24 * 60) {
                $noct += min($fin, 30 * 60) - 24 * 60;
            }

            $result[$eid] += $noct / 60;
        }

        return $result;
    }

    /**
     * Calcula horas extra por empleado en la quincena (Arts. 161-162 CT-SV).
     * Jornada nocturna (>4h nocturnas en el día): límite 7h. Diurna: 8h.
     *
     * @return array<int, float>  empleado_id => horas_extra
     */
    private function getHorasExtra(array $empIds, Carbon $desde, Carbon $hasta): array
    {
        if (empty($empIds)) return [];

        $horarios = DB::connection('pgsql')
            ->table('horarios_empleado')
            ->whereIn('empleado_id', $empIds)
            ->whereBetween('fecha', [$desde->toDateString(), $hasta->toDateString()])
            ->where('tipo', 'normal')
            ->whereNotNull('hora_inicio')
            ->whereNotNull('hora_fin')
            ->get(['empleado_id', 'fecha', 'hora_inicio', 'hora_fin']);

        $timeToMins = function (string $t): int {
            [$hh, $mm] = array_pad(explode(':', $t), 2, '0');
            return (int) $hh * 60 + (int) $mm;
        };

        $horasNoctTurno = function (int $inicio, int $fin): float {
            $noct = 0;
            $z2s = max($inicio, 19 * 60); $z2e = min($fin, 24 * 60);
            if ($z2e > $z2s) $noct += $z2e - $z2s;
            if ($fin > 24 * 60) $noct += min($fin, 30 * 60) - 24 * 60;
            return $noct / 60;
        };

        // Agrupar por empleado → fecha → turnos
        $grouped = [];
        foreach ($horarios as $h) {
            $grouped[(int) $h->empleado_id][$h->fecha][] = $h;
        }

        $result = [];
        foreach ($grouped as $eid => $dias) {
            $result[$eid] = 0.0;
            foreach ($dias as $turnos) {
                $totalHorasDia = 0.0;
                $totalNoctDia  = 0.0;
                foreach ($turnos as $t) {
                    $i = $timeToMins($t->hora_inicio);
                    $f = $timeToMins($t->hora_fin);
                    if ($f <= $i) $f += 24 * 60;
                    $totalHorasDia += ($f - $i) / 60;
                    $totalNoctDia  += $horasNoctTurno($i, $f);
                }
                $maxHoras = $totalNoctDia > 4 ? 7 : 8;
                $result[$eid] += max(0.0, $totalHorasDia - $maxHoras);
            }
        }

        return $result;
    }

    /**
     * Calcula horas de asueto por empleado: 8h por cada día de asueto en el que
     * el empleado tiene un registro tipo='normal' en horarios_empleado.
     *
     * @return array<int, float>  empleado_id => horas_asueto
     */
    private function getHorasAsueto(array $empIds, Carbon $desde, Carbon $hasta): array
    {
        if (empty($empIds)) return [];

        $fechasAsueto = DB::connection('pgsql')
            ->table('asuetos')
            ->where('activo', true)
            ->whereBetween('fecha', [$desde->toDateString(), $hasta->toDateString()])
            ->pluck('fecha')
            ->toArray();

        if (empty($fechasAsueto)) return [];

        $horarios = DB::connection('pgsql')
            ->table('horarios_empleado')
            ->whereIn('empleado_id', $empIds)
            ->whereIn('fecha', $fechasAsueto)
            ->where('tipo', 'normal')
            ->distinct()
            ->get(['empleado_id', 'fecha']);

        $result = [];
        $vistos = [];
        foreach ($horarios as $h) {
            $eid  = (int) $h->empleado_id;
            $key  = $eid . '_' . $h->fecha;
            if (isset($vistos[$key])) continue; // un solo turno por día cuenta
            $vistos[$key] = true;
            $result[$eid] = ($result[$eid] ?? 0.0) + 8.0;
        }

        return $result;
    }

    // ─── Endpoint: Asistencias quincenales ───────────────────────────────────

    /**
     * Reporte de asistencias: días laborados y ausencias desglosadas por tipo.
     * Incluye empleados activos + desvinculados (retiro) dentro de la quincena.
     */
    public function asistencia(Request $request): JsonResponse
    {
        try {
            $subordinadosIds = $this->getSubordinadosIds();

            $anio       = (int) ($request->query('anio', now()->year));
            $mes        = (int) ($request->query('mes', now()->month));
            $quincena   = (int) ($request->query('quincena', now()->day <= 15 ? 1 : 2));
            $sucursalId = $request->query('sucursal_id');
            $deptoId    = $request->query('departamento_id');

            [$desde, $hasta] = $this->calc->rangoQuincena($anio, $mes, $quincena);
            $diasQuincena    = PlanillaCalculatorService::DIAS_QUINCENA;

            // Empleados activos
            $empleados    = $this->getEmpleadosFiltrados($subordinadosIds, $sucursalId, $deptoId);
            $idsActivos   = array_column($empleados, 'id');

            // Para desvinculados e inactivos: ampliar el universo a todos los empleados
            // (activos + inactivos) que el usuario puede ver, ya que getSubordinadosIds()
            // filtra solo activos y excluiría a quienes ya fueron desvinculados.
            $todosIds = $this->getTodosEmpleadosIdsConInactivos($sucursalId);

            // Empleados desvinculados en la quincena
            $desvinculados = $this->getDesvinculadosEnPeriodo(
                $todosIds, $desde, $hasta, $sucursalId, $deptoId
            );
            foreach ($desvinculados as $d) {
                if (!in_array($d['id'], $idsActivos)) {
                    $empleados[] = $d;
                }
            }

            // Inactivos que aparecen en planilla del período (ej. desvinculados sin registro formal)
            $idsYaIncluidos = array_column($empleados, 'id');
            $inactivosConPlanilla = $this->getInactivosConPlanillaEnPeriodo(
                $todosIds, $desde, $hasta, $sucursalId, $deptoId, $idsYaIncluidos
            );
            foreach ($inactivosConPlanilla as $i) {
                $empleados[] = $i;
            }

            $empIds = array_column($empleados, 'id');

            // Cargar eventos
            $permisos      = $this->getPermisos($empIds, $desde, $hasta);
            $incapacidades = $this->getIncapacidades($empIds, $desde, $hasta);
            $vacaciones    = $this->getVacaciones($empIds, $desde, $hasta);
            $ausencias     = $this->getAusencias($empIds, $desde, $hasta);
            $suspensiones  = $this->getSuspensionesEnPeriodo($empIds, $desde, $hasta);
            $desvinMap     = $this->getDesvinculacionesMap($empIds, $desde, $hasta);

            $reporte = [];
            foreach ($empleados as $emp) {
                $eid = $emp['id'];

                // Incapacidades
                $diasIncapIsss    = 0;
                $diasIncapPrivada = 0;
                foreach ($incapacidades->where('empleado_id', $eid) as $inc) {
                    $dias = $this->diasSolapados($inc->fecha_inicio, $inc->fecha_fin, $desde, $hasta);
                    if ($inc->tipo_institucion === 'isss') {
                        $diasIncapIsss += $dias;
                    } else {
                        $diasIncapPrivada += $dias;
                    }
                }

                // Permisos sin goce
                $diasPermSinGoce = 0.0;
                foreach ($permisos->where('empleado_id', $eid) as $p) {
                    if ($p->tipoPermiso && $p->tipoPermiso->categoria === 'sin_goce') {
                        $diasPermSinGoce += (float) ($p->dias ?? ($p->horas_solicitadas ? $p->horas_solicitadas / 8 : 0));
                    }
                }

                // Vacaciones
                $diasVacaciones = 0;
                foreach ($vacaciones->where('empleado_id', $eid) as $v) {
                    $diasVacaciones += $this->diasSolapados($v->fecha_inicio, $v->fecha_fin, $desde, $hasta);
                }

                // Ausencias injustificadas
                $diasAusencias = $ausencias->where('empleado_id', $eid)->count();

                // Suspensiones (días específicos en la quincena)
                $diasSuspension = $suspensiones->filter(fn($s) => (int) $s->empleado_id === $eid)->count();

                // Retiro (despido / renuncia durante la quincena)
                $diasRetiro  = 0;
                $retiroTipo  = null;
                if (isset($desvinMap[$eid])) {
                    $fechaEfectiva = Carbon::parse($desvinMap[$eid]['fecha_efectiva']);
                    // Días posteriores a la fecha efectiva hasta el fin de la quincena
                    if ($fechaEfectiva->lt($hasta)) {
                        $diasRetiro = max(0, $fechaEfectiva->copy()->addDay()->diffInDays($hasta->copy()->addDay()));
                    }
                    $retiroTipo = $desvinMap[$eid]['tipo'];
                }

                $totalNoTrabajados = $diasIncapIsss + $diasIncapPrivada + $diasPermSinGoce
                    + $diasVacaciones + $diasAusencias + $diasSuspension + $diasRetiro;

                $reporte[] = [
                    'empleado_id'       => $eid,
                    'codigo'            => $emp['codigo'] ?? null,
                    'nombre'            => $emp['nombre'] ?? '—',
                    'cargo'             => $emp['cargo'] ?? null,
                    'sucursal'          => $emp['sucursal'] ?? null,
                    'sucursal_tipo'     => $emp['sucursal_tipo'] ?? null,
                    'departamento'      => $emp['departamento'] ?? null,
                    'dias_periodo'      => $diasQuincena,
                    'dias_laborados'    => max(0, $diasQuincena - $totalNoTrabajados),
                    'incap_isss'        => $diasIncapIsss,
                    'incap_privada'     => $diasIncapPrivada,
                    'perm_sin_goce'     => round($diasPermSinGoce, 2),
                    'vacaciones'        => $diasVacaciones,
                    'ausencias'         => $diasAusencias,
                    'suspensiones'      => $diasSuspension,
                    'retiro'            => $diasRetiro,
                    'retiro_tipo'       => $retiroTipo,
                    'total_no_trabajados' => round($totalNoTrabajados, 2),
                ];
            }

            usort($reporte, fn($a, $b) => strcmp($a['nombre'] ?? '', $b['nombre'] ?? ''));

            return response()->json([
                'success' => true,
                'data'    => $reporte,
                'meta'    => [
                    'anio'     => $anio,
                    'mes'      => $mes,
                    'quincena' => $quincena,
                    'desde'    => $desde->toDateString(),
                    'hasta'    => $hasta->toDateString(),
                ],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'file'    => $e->getFile() . ':' . $e->getLine(),
            ], 500);
        }
    }

    private function getDesvinculadosEnPeriodo(
        array $ids, Carbon $desde, Carbon $hasta, $sucursalId, $deptoId
    ): array {
        if (empty($ids)) return [];

        $desvinIds = DB::connection('rrhh')
            ->table('desvinculaciones')
            ->whereIn('empleado_id', $ids)
            ->where('estado', 'aprobado')
            ->whereBetween('fecha_efectiva', [$desde->toDateString(), $hasta->toDateString()])
            ->pluck('empleado_id')
            ->toArray();

        if (empty($desvinIds)) return [];

        $query = DB::connection('pgsql')
            ->table('empleados as e')
            ->join('sucursales as s', 's.id', '=', 'e.sucursal_id')
            ->leftJoin('tipos_sucursal as ts', 'ts.id', '=', 's.tipo_sucursal_id')
            ->leftJoin('cargos as c', 'c.id', '=', 'e.cargo_id')
            ->leftJoin('departamentos as d', 'd.id', '=', 'e.departamento_id')
            ->leftJoin('departamentos as dj', 'dj.jefe_empleado_id', '=', 'e.id')
            ->whereIn('e.id', $desvinIds);

        if ($sucursalId) $query->where('e.sucursal_id', (int) $sucursalId);
        if ($deptoId) {
            $query->where(function ($q) use ($deptoId) {
                $q->where('e.departamento_id', (int) $deptoId)
                  ->orWhere('dj.id', (int) $deptoId);
            });
        }

        return $query->select(
            'e.id', 'e.codigo',
            DB::raw("CONCAT(e.nombres, ' ', e.apellidos) as nombre"),
            's.nombre as sucursal',
            'ts.codigo as sucursal_tipo',
            'e.sucursal_id',
            'e.departamento_id',
            DB::raw("COALESCE(d.nombre, dj.nombre) as departamento"),
            'c.nombre as cargo'
        )->get()->map(fn($r) => (array) $r)->toArray();
    }

    private function getInactivosConPlanillaEnPeriodo(
        array $ids, Carbon $desde, Carbon $hasta, $sucursalId, $deptoId, array $excluirIds
    ): array {
        if (empty($ids)) return [];

        // Buscar por mes completo — así Q2 aparece al ver Q1 del mismo mes
        $planillaIds = DB::connection('rrhh')
            ->table('planillas')
            ->whereYear('fecha_inicio', $desde->year)
            ->whereMonth('fecha_inicio', $desde->month)
            ->pluck('id');

        if ($planillaIds->isEmpty()) return [];

        $inactivosIds = DB::connection('rrhh')
            ->table('planilla_lineas')
            ->whereIn('planilla_id', $planillaIds)
            ->pluck('empleado_id')
            ->unique()
            ->diff($excluirIds)
            ->values()
            ->toArray();

        if (empty($inactivosIds)) return [];

        $query = DB::connection('pgsql')
            ->table('empleados as e')
            ->join('sucursales as s', 's.id', '=', 'e.sucursal_id')
            ->leftJoin('tipos_sucursal as ts', 'ts.id', '=', 's.tipo_sucursal_id')
            ->leftJoin('cargos as c', 'c.id', '=', 'e.cargo_id')
            ->leftJoin('departamentos as d', 'd.id', '=', 'e.departamento_id')
            ->leftJoin('departamentos as dj', 'dj.jefe_empleado_id', '=', 'e.id')
            ->whereIn('e.id', $ids)
            ->whereIn('e.id', $inactivosIds)
            ->where('e.activo', false)
            ->where(fn ($w) => $w->whereNull('e.es_beneficiario')->orWhere('e.es_beneficiario', false));

        if ($sucursalId) $query->where('e.sucursal_id', (int) $sucursalId);
        if ($deptoId) {
            $query->where(function ($q) use ($deptoId) {
                $q->where('e.departamento_id', (int) $deptoId)
                  ->orWhere('dj.id', (int) $deptoId);
            });
        }

        return $query->select(
            'e.id', 'e.codigo',
            DB::raw("CONCAT(e.nombres, ' ', e.apellidos) as nombre"),
            's.nombre as sucursal',
            'ts.codigo as sucursal_tipo',
            'e.sucursal_id',
            'e.departamento_id',
            DB::raw("COALESCE(d.nombre, dj.nombre) as departamento"),
            'c.nombre as cargo'
        )->get()->map(fn($r) => (array) $r)->toArray();
    }

    private function getDesvinculacionesMap(array $empIds, Carbon $desde, Carbon $hasta): array
    {
        if (empty($empIds)) return [];

        $rows = DB::connection('rrhh')
            ->table('desvinculaciones')
            ->whereIn('empleado_id', $empIds)
            ->where('estado', 'aprobado')
            ->whereBetween('fecha_efectiva', [$desde->toDateString(), $hasta->toDateString()])
            ->get(['empleado_id', 'fecha_efectiva', 'tipo']);

        $map = [];
        foreach ($rows as $r) {
            $map[(int) $r->empleado_id] = [
                'fecha_efectiva' => $r->fecha_efectiva,
                'tipo'           => $r->tipo,
            ];
        }
        return $map;
    }

    private function getSuspensionesEnPeriodo(array $empIds, Carbon $desde, Carbon $hasta): \Illuminate\Support\Collection
    {
        if (empty($empIds)) return collect();

        return DB::connection('rrhh')
            ->table('dias_suspension as ds')
            ->join('amonestaciones as a', 'a.id', '=', 'ds.amonestacion_id')
            ->whereIn('a.empleado_id', $empIds)
            ->whereBetween('ds.fecha', [$desde->toDateString(), $hasta->toDateString()])
            ->select('a.empleado_id', 'ds.fecha')
            ->get();
    }

    /**
     * Devuelve el tipo de sucursal ('operativa' | 'area_corporativa' | null)
     * para un array de sucursal_id. Usado como fallback cuando el LEFT JOIN
     * en getEmpleadosFiltrados devuelve null (tipo_sucursal_id no mapeado).
     *
     * @param  int[]  $sucursalIds
     * @return array<int, string|null>
     */
    private function getSucursalTiposMap(array $sucursalIds): array
    {
        $ids = array_filter($sucursalIds);
        if (empty($ids)) return [];

        $rows = DB::connection('pgsql')
            ->table('sucursales as s')
            ->leftJoin('tipos_sucursal as ts', 'ts.id', '=', 's.tipo_sucursal_id')
            ->whereIn('s.id', $ids)
            ->select('s.id', 'ts.codigo as sucursal_tipo')
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row->id] = $row->sucursal_tipo;
        }
        return $map;
    }

    // ─── Maestro de Empleados ─────────────────────────────────────────────────

    public function maestroEmpleados(Request $request): JsonResponse
    {
        try {
            $soloActivos    = $request->boolean('solo_activos', true);
            $sucursalId     = $request->input('sucursal_id');
            $departamentoId = $request->input('departamento_id');

            // 1. Empleados desde pgsql
            $query = DB::connection('pgsql')
                ->table('empleados as e')
                ->leftJoin('cargos as c',      'c.id', '=', 'e.cargo_id')
                ->leftJoin('sucursales as s',   's.id', '=', 'e.sucursal_id')
                ->leftJoin('departamentos as d', 'd.id', '=', 'e.departamento_id');

            if ($soloActivos) {
                $query->where('e.activo', true);
            }
            if ($sucursalId) {
                $query->where('e.sucursal_id', (int) $sucursalId);
            }
            if ($departamentoId) {
                $query->where('e.departamento_id', (int) $departamentoId);
            }

            $empleados = $query->select(
                'e.id',
                'e.codigo',
                'e.nombres',
                'e.apellidos',
                DB::raw("CONCAT(e.nombres, ' ', e.apellidos) as nombre_completo"),
                'e.email',
                'e.fecha_ingreso',
                'e.fecha_contrato_sp',
                'e.salario_base',
                'e.activo',
                'e.es_pensionado',
                'c.nombre as cargo',
                's.nombre as sucursal',
                'd.nombre as departamento'
            )->orderBy('s.nombre')->orderBy('e.apellidos')->get();

            if ($empleados->isEmpty()) {
                return response()->json(['success' => true, 'data' => []]);
            }

            $empIds = $empleados->pluck('id')->toArray();

            // 2. Documentos desde rrhh
            $docs = DB::connection('rrhh')
                ->table('expediente_documentos')
                ->whereIn('empleado_id', $empIds)
                ->whereIn('tipo', ['dui', 'nit', 'isss', 'afp', 'licencia_conducir', 'portacion_arma'])
                ->orderBy('updated_at', 'desc')
                ->get(['empleado_id', 'tipo', 'numero', 'entidad_emisora', 'fecha_vencimiento']);

            $docsMap = [];
            foreach ($docs as $doc) {
                $eid  = (int) $doc->empleado_id;
                $tipo = $doc->tipo;
                if (!isset($docsMap[$eid][$tipo])) {
                    $docsMap[$eid][$tipo] = $doc;
                }
            }

            // 3. Datos personales extendidos desde rrhh
            $dpRows = DB::connection('rrhh')
                ->table('expediente_datos_personales')
                ->whereIn('empleado_id', $empIds)
                ->get([
                    'empleado_id',
                    'fecha_nacimiento', 'genero', 'estado_civil', 'grupo_sanguineo',
                    'lugar_nacimiento', 'profesion', 'domicilio', 'nacionalidad',
                    'nombre_padre', 'nombre_madre', 'nombre_conyuge',
                    'estatura_mts', 'peso_lbs', 'senales_especiales',
                    'es_discapacitado', 'tipo_discapacidad',
                    'num_seguro_vida', 'num_ansp', 'fecha_titulo_ansp', 'nivel_academico',
                ]);
            $dpMap = $dpRows->keyBy('empleado_id');

            // 4. Certificaciones desde rrhh
            $certRows = DB::connection('rrhh')
                ->table('expediente_certificaciones')
                ->whereIn('empleado_id', $empIds)
                ->get([
                    'empleado_id',
                    'constancia_medica', 'fecha_constancia_medica',
                    'constancia_psicologica', 'fecha_constancia_psicologica',
                    'prueba_poligrafo', 'prueba_alcohol', 'capacitado_seg',
                    'fue_policia', 'num_en_inst_policial', 'fecha_rep_policia',
                    'solvencia_policial', 'fecha_solvencia_policial',
                    'antecedentes_penales', 'fecha_antecedentes_penales',
                    'certificado_estudio_original',
                ]);
            $certMap = $certRows->keyBy('empleado_id');

            // 5. Contactos: celular y emergencia
            $contactos = DB::connection('rrhh')
                ->table('expediente_contactos')
                ->whereIn('empleado_id', $empIds)
                ->whereIn('tipo', ['celular', 'telefono'])
                ->orderBy('orden')
                ->get(['empleado_id', 'tipo', 'valor', 'nombre_contacto', 'es_emergencia']);

            $celularMap   = [];
            $emergMap     = [];
            foreach ($contactos as $ct) {
                $eid = (int) $ct->empleado_id;
                if ($ct->es_emergencia && !isset($emergMap[$eid])) {
                    $emergMap[$eid] = $ct;
                } elseif (!$ct->es_emergencia && !isset($celularMap[$eid])) {
                    $celularMap[$eid] = $ct;
                }
            }

            // 6. Contratos desde rrhh (para fecha_fin SP e indefinido)
            $tipoSP    = TipoContrato::where('es_periodo_prueba', true)->where('activo', true)->first();
            $tipoIndef = TipoContrato::where('es_periodo_prueba', false)->where('activo', true)
                ->whereNull('duracion_dias')->first();

            $contratosSP = $tipoSP
                ? ContratoEmpleado::whereIn('empleado_id', $empIds)
                    ->where('tipo_contrato_id', $tipoSP->id)
                    ->orderBy('fecha_inicio')
                    ->get(['empleado_id', 'fecha_inicio', 'fecha_fin'])
                    ->keyBy('empleado_id')
                : collect();

            $contratosIndef = $tipoIndef
                ? ContratoEmpleado::whereIn('empleado_id', $empIds)
                    ->where('tipo_contrato_id', $tipoIndef->id)
                    ->orderBy('fecha_inicio')
                    ->get(['empleado_id', 'fecha_inicio'])
                    ->keyBy('empleado_id')
                : collect();

            // 7. Construir filas del maestro
            $data = $empleados->map(function ($emp) use (
                $docsMap, $dpMap, $certMap, $celularMap, $emergMap,
                $contratosSP, $contratosIndef
            ) {
                $eid  = (int) $emp->id;
                $dui  = $docsMap[$eid]['dui']             ?? null;
                $nit  = $docsMap[$eid]['nit']             ?? null;
                $isss = $docsMap[$eid]['isss']            ?? null;
                $afp  = $docsMap[$eid]['afp']             ?? null;
                $lic  = $docsMap[$eid]['licencia_conducir'] ?? null;
                $arma = $docsMap[$eid]['portacion_arma']  ?? null;
                $dp   = $dpMap->get($eid);
                $cert = $certMap->get($eid);
                $cel  = $celularMap[$eid] ?? null;
                $emrg = $emergMap[$eid]   ?? null;
                $sp   = $contratosSP->get($eid);
                $indef = $contratosIndef->get($eid);

                return [
                    // Identificación
                    'codigo'                => $emp->codigo,
                    'nombres'               => $emp->nombres,
                    'apellidos'             => $emp->apellidos,
                    'nombre_completo'       => $emp->nombre_completo,
                    'email'                 => $emp->email,
                    // Ubicación
                    'cargo'                 => $emp->cargo,
                    'sucursal'              => $emp->sucursal,
                    'departamento'          => $emp->departamento,
                    // Contrato / salario
                    'fecha_ingreso'         => $emp->fecha_ingreso,
                    'salario_base'          => $emp->salario_base !== null ? (float) $emp->salario_base : null,
                    'activo'                => (bool) $emp->activo,
                    'es_pensionado'         => (bool) $emp->es_pensionado,
                    'fecha_inicio_sp'       => $sp?->fecha_inicio,
                    'fecha_fin_sp'          => $sp?->fecha_fin,
                    'fecha_contrato_indef'  => $indef?->fecha_inicio ?? $emp->fecha_ingreso,
                    // Documentos base
                    'dui'                   => $dui?->numero,
                    'nit'                   => $nit?->numero,
                    'isss'                  => $isss?->numero,
                    'afp_entidad'           => $afp?->entidad_emisora,
                    'afp_nup'               => $afp?->numero,
                    // Documentos extendidos
                    'lic_conducir'          => $lic?->numero,
                    'lic_conducir_venc'     => $lic?->fecha_vencimiento,
                    'lic_portacion_arma'    => $arma?->numero,
                    'lic_portacion_arma_venc' => $arma?->fecha_vencimiento,
                    // Datos personales
                    'fecha_nacimiento'      => $dp?->fecha_nacimiento,
                    'genero'                => $dp?->genero,
                    'estado_civil'          => $dp?->estado_civil,
                    'grupo_sanguineo'       => $dp?->grupo_sanguineo,
                    'lugar_nacimiento'      => $dp?->lugar_nacimiento,
                    'profesion'             => $dp?->profesion,
                    'domicilio'             => $dp?->domicilio,
                    'nacionalidad'          => $dp?->nacionalidad,
                    'nombre_padre'          => $dp?->nombre_padre,
                    'nombre_madre'          => $dp?->nombre_madre,
                    'nombre_conyuge'        => $dp?->nombre_conyuge,
                    'estatura_mts'          => $dp?->estatura_mts !== null ? (float) $dp->estatura_mts : null,
                    'peso_lbs'              => $dp?->peso_lbs !== null ? (float) $dp->peso_lbs : null,
                    'senales_especiales'    => $dp?->senales_especiales,
                    'es_discapacitado'      => $dp?->es_discapacitado !== null ? (bool) $dp->es_discapacitado : null,
                    'tipo_discapacidad'     => $dp?->tipo_discapacidad,
                    'num_seguro_vida'       => $dp?->num_seguro_vida,
                    'num_ansp'              => $dp?->num_ansp,
                    'fecha_titulo_ansp'     => $dp?->fecha_titulo_ansp,
                    'nivel_academico'       => $dp?->nivel_academico,
                    // Contacto
                    'celular'               => $cel?->valor,
                    'contacto_emergencia'   => $emrg?->nombre_contacto,
                    'tel_emergencia'        => $emrg?->valor,
                    // Certificaciones
                    'constancia_medica'             => $cert?->constancia_medica !== null ? (bool) $cert->constancia_medica : null,
                    'fecha_constancia_medica'       => $cert?->fecha_constancia_medica,
                    'constancia_psicologica'        => $cert?->constancia_psicologica !== null ? (bool) $cert->constancia_psicologica : null,
                    'fecha_constancia_psicologica'  => $cert?->fecha_constancia_psicologica,
                    'prueba_poligrafo'              => $cert?->prueba_poligrafo !== null ? (bool) $cert->prueba_poligrafo : null,
                    'prueba_alcohol'                => $cert?->prueba_alcohol !== null ? (bool) $cert->prueba_alcohol : null,
                    'capacitado_seg'                => $cert?->capacitado_seg !== null ? (bool) $cert->capacitado_seg : null,
                    'fue_policia'                   => $cert?->fue_policia !== null ? (bool) $cert->fue_policia : null,
                    'num_en_inst_policial'          => $cert?->num_en_inst_policial,
                    'solvencia_policial'            => $cert?->solvencia_policial !== null ? (bool) $cert->solvencia_policial : null,
                    'fecha_solvencia_policial'      => $cert?->fecha_solvencia_policial,
                    'antecedentes_penales'          => $cert?->antecedentes_penales !== null ? (bool) $cert->antecedentes_penales : null,
                    'fecha_antecedentes_penales'    => $cert?->fecha_antecedentes_penales,
                    'certificado_estudio_original'  => $cert?->certificado_estudio_original !== null ? (bool) $cert->certificado_estudio_original : null,
                ];
            })->values();

            return response()->json(['success' => true, 'data' => $data]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }
}
