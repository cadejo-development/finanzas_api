<?php

namespace App\Http\Controllers\Api\RRHH;

use App\Models\HorarioEmpleado;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Gestión de horarios semanales por empleado.
 *
 * Roles:
 *  - jefatura   → solo el equipo asignado a su departamento/sucursal
 *  - rrhh_admin → todos, con ?sucursal_id=N opcional para filtrar
 */
class HorariosController extends RRHHBaseController
{
    use \App\Http\Controllers\Api\RRHH\Traits\RRHHCapturesExceptions;
    /**
     * GET /rrhh/horarios
     *
     * Params:
     *  - semana_inicio  (date Y-m-d, lunes de la semana)  requerido
     *  - sucursal_id    (int) solo para rrhh_admin
     *
     * Retorna:
     * {
     *   semana_inicio, semana_fin,
     *   sucursales: [{id, nombre}]  (solo rrhh_admin, para el selector)
     *   empleados: [
     *     { id, nombre, cargo, departamento, dias: { 'YYYY-MM-DD': {id?, hora_inicio, hora_fin, tipo} } }
     *   ]
     * }
     */
    public function index(Request $request): JsonResponse
    {
        $semanaInicio = $request->query('semana_inicio');
        if (!$semanaInicio) {
            // Por defecto: lunes de la semana actual
            $semanaInicio = Carbon::now()->startOfWeek(Carbon::MONDAY)->toDateString();
        }

        $inicio = Carbon::parse($semanaInicio)->startOfWeek(Carbon::MONDAY);
        $fin    = $inicio->copy()->endOfWeek(Carbon::SUNDAY);

        // ── Universo de empleados según rol ──────────────────────────────────
        $empleadoIds = $this->resolverEmpleadosIds($request);

        if (empty($empleadoIds)) {
            return response()->json([
                'semana_inicio' => $inicio->toDateString(),
                'semana_fin'    => $fin->toDateString(),
                'empleados'     => [],
                'sucursales'    => $this->getSucursalesParaSelector(),
            ]);
        }

        // ── Datos de empleados ────────────────────────────────────────────────
        $empleados = DB::connection('pgsql')
            ->table('empleados as e')
            ->leftJoin('cargos as c', 'e.cargo_id', '=', 'c.id')
            ->leftJoin('departamentos as d', 'e.departamento_id', '=', 'd.id')
            ->leftJoin('sucursales as s', 's.id', '=', 'e.sucursal_id')
            ->whereIn('e.id', $empleadoIds)
            ->where('e.activo', true)
            ->orderBy('e.nombres')
            ->select('e.id', 'e.nombres', 'e.apellidos', 'c.nombre as cargo', 'd.nombre as departamento', 'e.sucursal_id', 's.nombre as sucursal')
            ->get();

        // ── Horarios de la semana ─────────────────────────────────────────────
        $horarios = HorarioEmpleado::whereIn('empleado_id', $empleadoIds)
            ->whereBetween('fecha', [$inicio->toDateString(), $fin->toDateString()])
            ->get()
            ->groupBy('empleado_id');

        // ── Eventos automáticos aprobados (vacaciones, permisos, incapacidades) ──
        $eventosAuto = $this->getEventosAuto($empleadoIds, $inicio, $fin);

        $resultado = $empleados->map(function ($emp) use ($horarios, $eventosAuto) {
            $dias = [];
            /** @var \Illuminate\Support\Collection $registros */
            $registros = $horarios->get($emp->id, collect());
            foreach ($registros as $h) {
                $fecha = $h->fecha instanceof \Carbon\Carbon ? $h->fecha->toDateString() : substr($h->fecha, 0, 10);
                if (!isset($dias[$fecha])) $dias[$fecha] = [];
                $dias[$fecha][] = [
                    'id'          => $h->id,
                    'hora_inicio' => $h->hora_inicio ? substr($h->hora_inicio, 0, 5) : null,
                    'hora_fin'    => $h->hora_fin    ? substr($h->hora_fin,    0, 5) : null,
                    'tipo'        => $h->tipo,
                    'parte'       => $h->parte ?? 1,
                    'notas'       => $h->notas,
                ];
            }
            // Overlay eventos automáticos (no reemplazan turnos de trabajo, suman info)
            foreach ($eventosAuto[$emp->id] ?? [] as $fecha => $evento) {
                if (!isset($dias[$fecha])) $dias[$fecha] = [];
                // Solo agregar si no existe ya un evento auto en esa fecha
                $yaTieneAuto = collect($dias[$fecha])->contains('auto', true);
                if (!$yaTieneAuto) {
                    $dias[$fecha][] = $evento;
                }
            }
            return [
                'id'          => $emp->id,
                'nombre'      => trim($emp->nombres . ' ' . $emp->apellidos),
                'cargo'       => $emp->cargo        ?? '',
                'departamento'=> $emp->departamento ?? '',
                'sucursal'    => $emp->sucursal     ?? '',
                'dias'        => $dias,
            ];
        });

        return response()->json([
            'semana_inicio' => $inicio->toDateString(),
            'semana_fin'    => $fin->toDateString(),
            'empleados'     => $resultado->values(),
            'sucursales'    => $this->getSucursalesParaSelector(),
        ]);
    }

    /**
     * GET /rrhh/horarios/resumen-quincena?anio=2026&mes=12&q=1[&sucursal_id=]
     * Resumen de la quincena con las MISMAS reglas de la planilla (PlanillaSalariosService),
     * contado hasta hoy si la quincena está en curso:
     *  - Días a pagar: 15 menos días no trabajados (permisos sin goce, incapacidades —ISSS desde el
     *    4.º día, privadas completas—, ausencias injustificadas, suspensiones y un séptimo por semana
     *    con ausencia o suspensión). Los permisos con goce y las vacaciones no descuentan.
     *  - Horas extras: por semana ISO, lo que pasa de 44 h, solo con turnos dentro de la quincena.
     *  - Nocturnidad: 7:00 p. m. a 12:00 a. m. y la parte después de medianoche de turnos que la cruzan (hasta 6:00 a. m.).
     *  Las extras y nocturnidades de esta quincena se pagan en la quincena siguiente.
     */
    public function resumenQuincena(Request $request): JsonResponse
    {
        $tz   = 'America/El_Salvador';
        $hoy  = Carbon::now($tz)->startOfDay();
        $anio = (int) $request->query('anio', $hoy->year);
        $mes  = (int) $request->query('mes', $hoy->month);
        $q    = (int) $request->query('q', $hoy->day <= 15 ? 1 : 2);
        $ini  = Carbon::create($anio, $mes, $q === 1 ? 1 : 16, 0, 0, 0, $tz);
        $fin  = $q === 1 ? Carbon::create($anio, $mes, 15, 0, 0, 0, $tz) : $ini->copy()->endOfMonth()->startOfDay();
        if ($ini->gt($hoy)) {
            return response()->json(['message' => 'Solo se pueden consultar quincenas pasadas o la quincena en curso.'], 422);
        }
        $hasta = $fin->lt($hoy) ? $fin->copy() : $hoy->copy();
        $DIAS_Q = \App\Services\RRHH\PlanillaCalculatorService::DIAS_QUINCENA;

        // Gerencia de Operaciones: por defecto su gente a cargo; con sucursal, todo el personal de esa sucursal
        $vista = $request->query('sucursal_id') ? 'sucursal' : 'equipo';
        if ($vista === 'equipo' && $this->esGerenciaOps() && !$this->esAdminRrhh()) {
            $propio = DB::connection('pgsql')->table('empleados')
                ->where('user_id', $this->getEffectiveUser()->id)->where('activo', true)->value('id');
            $ids = $propio ? ($this->lineaPorJerarquia((int) $propio) ?? []) : [];
            $vista = 'a_cargo';
        } else {
            $ids = $this->resolverEmpleadosIds($request);
        }

        $base = [
            'vista' => $vista,
            'periodo' => ['anio' => $anio, 'mes' => $mes, 'q' => $q, 'inicio' => $ini->toDateString(), 'fin' => $fin->toDateString(),
                          'hasta' => $hasta->toDateString(), 'en_curso' => $fin->gte($hoy)],
            'limite_semanal' => 44,
            'sucursales' => $this->getSucursalesParaSelector(),
        ];
        if (empty($ids)) return response()->json($base + ['empleados' => [], 'totales' => null]);

        $emps = DB::connection('pgsql')->table('empleados as e')
            ->leftJoin('cargos as c', 'e.cargo_id', '=', 'c.id')
            ->leftJoin('sucursales as s', 's.id', '=', 'e.sucursal_id')
            ->leftJoin('tipos_sucursal as ts', 'ts.id', '=', 's.tipo_sucursal_id')
            ->whereIn('e.id', $ids)->where('e.activo', true)
            ->orderBy('c.nombre')->orderBy('e.nombres')
            ->get(['e.id', 'e.codigo', 'e.nombres', 'e.apellidos', 'e.fecha_ingreso', 'c.nombre as cargo', 's.nombre as sucursal', 's.geo_departamento_id', 'ts.codigo as tipo_sucursal']);

        // ── Mismos datos que la planilla, hasta hoy ─────────────────────────────
        $svc       = app(\App\Services\RRHH\PlanillaSalariosService::class);
        // Días a pagar: igual que la planilla (que se corre entre el 12 y el 14): asume la quincena
        // completa y descuenta lo registrado en toda la quincena (incluye permisos/incapacidades futuros).
        $permisos  = $svc->getPermisos($ids, $ini, $fin);
        $incaps    = $svc->getIncapacidades($ids, $ini, $fin);
        // Más las faltas de quincenas anteriores que quedaron pendientes (se marcaron después de
        // aprobar esa planilla): la planilla de esta quincena las descuenta. En el resumen de su
        // quincena original siguen apareciendo en su fecha real.
        $ausencias = $svc->getAusencias($ids, $ini, $fin)
            ->concat($svc->getFaltasPendientes('ausencia', $ids, $anio, $mes, $q, $ini));
        $suspens   = $svc->getSuspensiones($ids, $ini, $fin)
            ->concat($svc->getFaltasPendientes('suspension', $ids, $anio, $mes, $q, $ini));
        $septAplic = $svc->getSeptimosAplicados($ids, $anio, $mes, $q, $ini);

        // Faltas de ESTA quincena que su planilla (ya aprobada) no aplicó: se descuentan en la siguiente.
        // Se muestran en su fecha real, pero no restan días a pagar de esta quincena.
        [$sA, $sM, $sQ] = $q === 1 ? [$anio, $mes, 2] : ($mes === 12 ? [$anio + 1, 1, 1] : [$anio, $mes + 1, 1]);
        $sIni = Carbon::create($sA, $sM, $sQ === 1 ? 1 : 16, 0, 0, 0, $tz);
        $aSiguiente = [];
        foreach (['ausencia', 'suspension'] as $tp) {
            foreach ($svc->getFaltasPendientes($tp, $ids, $sA, $sM, $sQ, $sIni) as $it) {
                $fx = Carbon::parse($it->fecha)->toDateString();
                if ($fx >= $ini->toDateString() && $fx <= $fin->toDateString()) $aSiguiente[$tp][(int) $it->id] = true;
            }
        }
        $ausencias = $ausencias->reject(fn ($a) => empty($a->pendiente_anterior) && isset($aSiguiente['ausencia'][(int) $a->id]))->values();
        $suspens   = $suspens->reject(fn ($s) => empty($s->pendiente_anterior) && isset($aSiguiente['suspension'][(int) $s->id]))->values();

        // Control de 44 h: semanas completas (lunes a domingo) que tocan la quincena, con lo programado
        $semIni = $ini->copy()->startOfWeek(Carbon::MONDAY);
        $semFin = $fin->copy()->endOfWeek(Carbon::SUNDAY)->startOfDay();
        $turnosSemana = DB::connection('pgsql')->table('horarios_empleado')
            ->whereIn('empleado_id', $ids)
            ->whereBetween('fecha', [$semIni->toDateString(), $semFin->toDateString()])
            ->where('tipo', 'normal')->whereNotNull('hora_inicio')->whereNotNull('hora_fin')
            ->get(['empleado_id', 'fecha', 'hora_inicio', 'hora_fin'])
            ->groupBy('empleado_id');
        $vacio     = collect();
        // Asuetos trabajados en esta quincena (la planilla los paga en la quincena siguiente)
        $asuetos   = $svc->getAsuetosEnRango($ini, $hasta);
        $horAsueto = $svc->getHorariosNormalEnAsuetos($ids, $asuetos);

        // Turnos de la quincena hasta hoy (para extras y nocturnidad, como la planilla)
        $turnos = DB::connection('pgsql')->table('horarios_empleado')
            ->whereIn('empleado_id', $ids)
            ->whereBetween('fecha', [$ini->toDateString(), $hasta->toDateString()])
            ->where('tipo', 'normal')->whereNotNull('hora_inicio')->whereNotNull('hora_fin')
            ->get(['empleado_id', 'fecha', 'hora_inicio', 'hora_fin'])
            ->groupBy('empleado_id');
        $prog = DB::connection('pgsql')->table('horarios_empleado')
            ->whereIn('empleado_id', $ids)
            ->whereBetween('fecha', [$ini->toDateString(), $fin->toDateString()])
            ->where('tipo', 'normal')
            ->selectRaw('empleado_id, count(distinct fecha) as n')->groupBy('empleado_id')->pluck('n', 'empleado_id');
        $toMins = fn (string $t): int => (int) explode(':', $t)[0] * 60 + (int) (explode(':', $t)[1] ?? 0);

        // Mismo criterio que la planilla de salarios: prueba aprobada → desde el día siguiente al fin;
        // prueba sin aprobar → no va en salarios (honorarios); sin prueba → desde su fecha de ingreso.
        $inicioSal = $svc->inicioEnSalarios(
            collect($emps)->map(fn ($e) => ['id' => (int) $e->id, 'fecha_ingreso' => $e->fecha_ingreso])->all(),
            $ini, $fin
        );
        $estPrueba = DB::connection('rrhh')->table('periodos_prueba')->whereIn('empleado_id', $ids)
            ->orderBy('fecha_inicio')->orderBy('id')->get(['empleado_id', 'estado', 'fecha_fin_estimada'])
            ->keyBy('empleado_id');

        $filas = [];
        foreach ($emps as $e) {
            $eid = (int) $e->id;

            // Días a pagar (calcularLinea de la planilla)
            $desdeEf = $ini->copy();
            $fueraSalarios = array_key_exists($eid, $inicioSal) && $inicioSal[$eid] === null;
            if ($fueraSalarios) {
                $desdeEf = $fin->copy()->addDay();
            } elseif (!empty($inicioSal[$eid])) {
                $desdeEf = Carbon::parse($inicioSal[$eid], $tz)->startOfDay();
            }
            $pr = $estPrueba[$eid] ?? null;
            $enPrueba = $pr && $pr->estado === 'en_prueba';
            $diasEfectivos = $desdeEf->gt($fin) ? 0 : min($DIAS_Q, (int) $desdeEf->diffInDays($fin) + 1);
            $noTrab = $svc->calcDiasNoTrabajados($eid, $permisos, $incaps, $vacio, $ausencias, $suspens, $desdeEf, $fin, $septAplic[$eid] ?? []);
            $diasPagar = min($DIAS_Q, max(0, $diasEfectivos - $noTrab));

            // Desglose de los descuentos
            $sinGoce = 0.0;
            foreach ($permisos->where('empleado_id', $eid) as $p) {
                if ($p->tipoPermiso && $p->tipoPermiso->categoria === 'sin_goce') {
                    $sinGoce += (float) ($p->dias ?? ($p->horas_solicitadas ? $p->horas_solicitadas / 8 : 0));
                }
            }
            $misAus  = $ausencias->where('empleado_id', $eid);
            $misSusp = $suspens->filter(fn ($s) => $s->amonestacion?->empleado_id === $eid);
            $faltas = [];
            foreach ($misAus as $a)  $faltas[Carbon::parse($a->fecha)->toDateString()] = !empty($a->pendiente_anterior) ? 'ausencia_anterior' : 'ausencia';
            foreach ($misSusp as $s) $faltas[Carbon::parse($s->fecha)->toDateString()] = !empty($s->pendiente_anterior) ? 'suspension_anterior' : 'suspension';
            // Las que pasan a la siguiente planilla siguen visibles en su fecha
            if (!empty($aSiguiente['ausencia'])) foreach ($svc->getAusencias([$eid], $ini, $fin) as $a) if (isset($aSiguiente['ausencia'][(int) $a->id])) $faltas[Carbon::parse($a->fecha)->toDateString()] = 'ausencia_siguiente';
            if (!empty($aSiguiente['suspension'])) foreach ($svc->getSuspensiones([$eid], $ini, $fin) as $s) if (isset($aSiguiente['suspension'][(int) $s->id])) $faltas[Carbon::parse($s->fecha)->toDateString()] = 'suspension_siguiente';
            ksort($faltas);
            $nSept = count(array_diff(\App\Services\RRHH\PlanillaSalariosService::semanasConAusencia(
                collect($misAus->all())->concat($misSusp->all())), array_keys($septAplic[$eid] ?? [])));
            $incapDias = max(0, round($noTrab - $sinGoce - $misAus->count() - $misSusp->count() - $nSept, 2));

            // Extras (semana ISO dentro de la quincena) y nocturnidad
            $porSemana = []; $noct = 0; $minT = 0; $diasTurno = [];
            foreach ($turnos->get($eid, collect()) as $t) {
                $i = $toMins($t->hora_inicio); $f = $toMins($t->hora_fin);
                if ($f <= $i) $f += 1440;
                $wk = Carbon::parse($t->fecha)->format('o-W');
                $porSemana[$wk] ??= ['inicio' => Carbon::parse($t->fecha)->startOfWeek(Carbon::MONDAY)->toDateString(), 'horas' => 0.0];
                $porSemana[$wk]['horas'] += ($f - $i) / 60.0;
                $minT += $f - $i;
                $diasTurno[substr((string) $t->fecha, 0, 10)] = true;
                $n = 0;
                $z1s = max($i, 19 * 60); $z1e = min($f, 24 * 60);
                if ($z1e > $z1s) $n += $z1e - $z1s;
                if ($f > 1440) $n += min($f, 1440 + 6 * 60) - 1440;
                $noct += $n;
            }
            ksort($porSemana);
            $extras = 0.0; $semanas = [];
            foreach ($porSemana as $w) {
                $ex = max(0.0, $w['horas'] - 44.0);
                $extras += $ex;
                $semanas[] = ['inicio' => $w['inicio'], 'fin' => Carbon::parse($w['inicio'])->addDays(6)->toDateString(),
                              'horas' => round($w['horas'], 2), 'extras' => round($ex, 2)];
            }

            // Semanas completas programadas (control de 44 h; no cambia lo que se paga)
            $semCompletas = [];
            foreach ($turnosSemana->get($eid, collect()) as $t) {
                $i = $toMins($t->hora_inicio); $f = $toMins($t->hora_fin);
                if ($f <= $i) $f += 1440;
                $lun = Carbon::parse($t->fecha)->startOfWeek(Carbon::MONDAY)->toDateString();
                $semCompletas[$lun] = ($semCompletas[$lun] ?? 0) + ($f - $i) / 60.0;
            }
            ksort($semCompletas);
            $semanasControl = [];
            foreach ($semCompletas as $lun => $hs) {
                $semanasControl[] = ['inicio' => $lun, 'fin' => Carbon::parse($lun)->addDays(6)->toDateString(),
                                     'horas' => round($hs, 2), 'excede' => $hs > 44.0];
            }

            $administrativo = ($e->tipo_sucursal ?? '') !== 'operativa';
            $filas[] = [
                'id' => $eid, 'codigo' => $e->codigo,
                'nombre' => trim($e->nombres . ' ' . $e->apellidos),
                'cargo' => $e->cargo ?? '', 'sucursal' => $e->sucursal ?? '',
                'administrativo'   => $administrativo,
                'en_prueba'        => $enPrueba,
                'prueba_vence'     => $enPrueba ? substr((string) $pr->fecha_fin_estimada, 0, 10) : null,
                'inicio_salarios'  => $fueraSalarios ? null : ($inicioSal[$eid] ?? null),
                'dias_laborados'   => round($diasPagar, 2),        // días a pagar según planilla
                'dias_turno'       => count($diasTurno),            // días con turno registrado a la fecha
                'dias_programados' => (int) ($prog[$eid] ?? 0),
                'horas'            => round($minT / 60, 2),
                'nocturnas'        => round($noct / 60, 2),
                'extras'           => round($extras, 2),
                'asuetos'          => $svc->contarAsuetosEmpleado($eid, $e->geo_departamento_id !== null ? (int) $e->geo_departamento_id : null, $asuetos, $horAsueto),
                'ausencias'        => $misAus->count(),
                'suspension'       => $misSusp->count(),
                'septimos'         => $nSept,
                'incapacidad'      => $incapDias,
                'sin_goce'         => round($sinGoce, 2),
                'dias_descontados' => round($noTrab, 2),
                'fechas_faltas'    => $faltas,
                'sin_horario'      => !$administrativo && !isset($prog[$eid]),
                'semanas'          => $semanas,
                'semanas_completas'=> $semanasControl,
                'semanas_mas_44'   => count(array_filter($semanasControl, fn ($s) => $s['excede'])),
            ];
        }

        $col = collect($filas);
        return response()->json($base + [
            'empleados' => $filas,
            'totales' => [
                'personas' => $col->count(),
                'sin_horario' => $col->where('sin_horario', true)->count(),
                'dias_laborados' => round($col->sum('dias_laborados'), 2),
                'horas' => round($col->sum('horas'), 2),
                'nocturnas' => round($col->sum('nocturnas'), 2),
                'extras' => round($col->sum('extras'), 2),
                'con_extras' => $col->where('extras', '>', 0)->count(),
                'con_semanas_mas_44' => $col->where('semanas_mas_44', '>', 0)->count(),
                'asuetos' => $col->sum('asuetos'),
                'ausencias' => $col->sum('ausencias'),
                'suspension' => $col->sum('suspension'),
                'septimos' => $col->sum('septimos'),
                'incapacidad' => round($col->sum('incapacidad'), 2),
                'sin_goce' => round($col->sum('sin_goce'), 2),
                'dias_descontados' => round($col->sum('dias_descontados'), 2),
            ],
        ]);
    }

    /**
     * GET /rrhh/horarios/mi-horario
     * Devuelve el horario semanal del empleado autenticado (solo lectura).
     */
    public function miHorario(Request $request): JsonResponse
    {
        $semanaInicio = $request->query('semana_inicio');
        $inicio = $semanaInicio
            ? Carbon::parse($semanaInicio)->startOfWeek(Carbon::MONDAY)
            : Carbon::now()->startOfWeek(Carbon::MONDAY);
        $fin = $inicio->copy()->endOfWeek(Carbon::SUNDAY);

        // Buscar el empleado_id del usuario efectivo (respeta ViewAs)
        $user = $this->getEffectiveUser();
        $empleado = DB::connection('pgsql')
            ->table('empleados as e')
            ->leftJoin('cargos as c', 'e.cargo_id', '=', 'c.id')
            ->where('e.user_id', $user->id)
            ->select('e.id', 'e.nombres', 'e.apellidos', 'c.nombre as cargo')
            ->first();

        if (!$empleado) {
            return response()->json(['dias' => [], 'semana_inicio' => $inicio->toDateString(), 'semana_fin' => $fin->toDateString()]);
        }

        $horarios = HorarioEmpleado::where('empleado_id', $empleado->id)
            ->whereBetween('fecha', [$inicio->toDateString(), $fin->toDateString()])
            ->get();

        $dias = [];
        foreach ($horarios as $h) {
            $fecha = $h->fecha instanceof \Carbon\Carbon ? $h->fecha->toDateString() : substr($h->fecha, 0, 10);
            if (!isset($dias[$fecha])) $dias[$fecha] = [];
            $dias[$fecha][] = [
                'hora_inicio' => $h->hora_inicio ? substr($h->hora_inicio, 0, 5) : null,
                'hora_fin'    => $h->hora_fin    ? substr($h->hora_fin,    0, 5) : null,
                'tipo'        => $h->tipo,
                'parte'       => $h->parte ?? 1,
                'notas'       => $h->notas,
            ];
        }

        // Overlay de eventos automáticos (vacaciones, permisos, incapacidades)
        $eventosAuto = $this->getEventosAuto([$empleado->id], $inicio, $fin);
        foreach ($eventosAuto[$empleado->id] ?? [] as $fecha => $evento) {
            if (!isset($dias[$fecha])) $dias[$fecha] = [];
            // Solo agregar si no hay ya un turno manual del mismo tipo
            $tiposExistentes = array_column($dias[$fecha], 'tipo');
            if (!in_array($evento['tipo'], $tiposExistentes)) {
                $dias[$fecha][] = $evento;
            }
        }

        return response()->json([
            'semana_inicio' => $inicio->toDateString(),
            'semana_fin'    => $fin->toDateString(),
            'empleado'      => [
                'nombre' => trim($empleado->nombres . ' ' . $empleado->apellidos),
                'cargo'  => $empleado->cargo ?? '',
            ],
            'dias' => $dias,
        ]);
    }

    /**
     * POST /rrhh/horarios/bulk
     *
     * Body: { registros: [{empleado_id, fecha, parte, hora_inicio, hora_fin, tipo, notas?}] }
     * Hace upsert (INSERT … ON CONFLICT DO UPDATE).
     */
    public function bulk(Request $request): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request) {
            $validated = $request->validate([
                'registros'                => 'required|array|min:1',
                'registros.*.empleado_id'  => 'required|integer',
                'registros.*.fecha'        => 'required|date_format:Y-m-d',
                'registros.*.parte'        => 'required|integer|min:1|max:3',
                'registros.*.hora_inicio'  => 'nullable|date_format:H:i',
                'registros.*.hora_fin'     => 'nullable|date_format:H:i',
                'registros.*.tipo'         => 'required|in:normal,libre,vacacion,dia_cadejo,incapacidad',
                'registros.*.notas'        => 'nullable|string|max:200',
            ]);

            $allowedIds = $this->resolverEmpleadosIds($request);
            $now        = Carbon::now('America/El_Salvador');
            $audUsuario = Auth::user()?->name ?? 'sistema';

            $upserted = [];
            foreach ($validated['registros'] as $row) {
                if (!in_array($row['empleado_id'], $allowedIds)) {
                    continue; // no tiene permisos sobre este empleado
                }

                // Límite de edición: hasta las 03:00 AM del día siguiente (hora El Salvador)
                $fechaTurno = Carbon::parse($row['fecha'], 'America/El_Salvador');
                $limiteEdicion = $fechaTurno->copy()->addDay()->setTime(3, 0, 0);
                if ($now->gt($limiteEdicion)) {
                    return response()->json([
                        'message' => "El horario del {$row['fecha']} ya no puede modificarse (límite: 03:00 AM del día siguiente).",
                    ], 422);
                }

                $horario = HorarioEmpleado::updateOrCreate(
                    ['empleado_id' => $row['empleado_id'], 'fecha' => $row['fecha'], 'parte' => $row['parte']],
                    [
                        'hora_inicio' => $row['hora_inicio'] ?? null,
                        'hora_fin'    => $row['hora_fin']    ?? null,
                        'tipo'        => $row['tipo'],
                        'parte'       => $row['parte'],
                        'notas'       => $row['notas'] ?? null,
                        'aud_usuario' => $audUsuario,
                        'updated_at'  => $now,
                    ]
                );
                $upserted[] = $horario->id;
            }

            return response()->json(['guardados' => count($upserted)]);
        });
    }

    /**
     * DELETE /rrhh/horarios/{empleadoId}/{fecha}/{parte}
     * Elimina la parte específica del turno de ese día (1, 2 ó 3).
     */
    public function destroy(int $empleadoId, string $fecha, int $parte): JsonResponse
    {
        return $this->captureAndRespond(request(), function () use ($empleadoId, $fecha, $parte) {
            $request = request();
            $allowedIds = $this->resolverEmpleadosIds($request);

            if (!in_array($empleadoId, $allowedIds)) {
                abort(403, 'No tiene permisos sobre este empleado.');
            }

            // Límite de edición: hasta las 03:00 AM del día siguiente (hora El Salvador)
            $now          = Carbon::now('America/El_Salvador');
            $fechaTurno   = Carbon::parse($fecha, 'America/El_Salvador');
            $limiteEdicion = $fechaTurno->copy()->addDay()->setTime(3, 0, 0);
            if ($now->gt($limiteEdicion)) {
                abort(422, "El horario del {$fecha} ya no puede modificarse (límite: 03:00 AM del día siguiente).");
            }

            HorarioEmpleado::where('empleado_id', $empleadoId)
                ->where('fecha', $fecha)
                ->where('parte', $parte)
                ->delete();

            return response()->json(['ok' => true]);
        });
    }

    /**
     * POST /rrhh/horarios/swap
     * Body: { empleado_a_id, empleado_b_id, fecha }
     * Intercambia los turnos manuales (normal/libre) de dos empleados en una fecha dada.
     */
    public function swap(Request $request): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request) {
            $validated = $request->validate([
                'empleado_a_id' => 'required|integer',
                'empleado_b_id' => 'required|integer',
                'fecha'         => 'required|date_format:Y-m-d',
            ]);

            if (!$this->puedeGestionar((int) $validated['empleado_a_id'])) {
                return response()->json(['message' => 'Sin permiso sobre empleado A.'], 403);
            }
            if (!$this->puedeGestionar((int) $validated['empleado_b_id'])) {
                return response()->json(['message' => 'Sin permiso sobre empleado B.'], 403);
            }

            $empAId = (int) $validated['empleado_a_id'];
            $empBId = (int) $validated['empleado_b_id'];
            $fecha  = $validated['fecha'];

            // Límite de edición: hasta las 03:00 AM del día siguiente (hora El Salvador)
            $now           = Carbon::now('America/El_Salvador');
            $limiteEdicion = Carbon::parse($fecha, 'America/El_Salvador')->addDay()->setTime(3, 0, 0);
            if ($now->gt($limiteEdicion)) {
                return response()->json([
                    'message' => "El horario del {$fecha} ya no puede modificarse (límite: 03:00 AM del día siguiente).",
                ], 422);
            }

            $TIPOS_MANUALES = ['normal', 'libre'];

            $turnosA = HorarioEmpleado::where('empleado_id', $empAId)
                ->where('fecha', $fecha)
                ->whereIn('tipo', $TIPOS_MANUALES)
                ->get();

            $turnosB = HorarioEmpleado::where('empleado_id', $empBId)
                ->where('fecha', $fecha)
                ->whereIn('tipo', $TIPOS_MANUALES)
                ->get();

            HorarioEmpleado::where('empleado_id', $empAId)->where('fecha', $fecha)->whereIn('tipo', $TIPOS_MANUALES)->delete();
            HorarioEmpleado::where('empleado_id', $empBId)->where('fecha', $fecha)->whereIn('tipo', $TIPOS_MANUALES)->delete();

            $audUsuario = Auth::user()?->name ?? 'sistema';

            foreach ($turnosB as $t) {
                HorarioEmpleado::create([
                    'empleado_id' => $empAId,
                    'fecha'       => $fecha,
                    'hora_inicio' => $t->hora_inicio,
                    'hora_fin'    => $t->hora_fin,
                    'tipo'        => $t->tipo,
                    'parte'       => $t->parte ?? 1,
                    'notas'       => $t->notas,
                    'aud_usuario' => $audUsuario,
                ]);
            }
            foreach ($turnosA as $t) {
                HorarioEmpleado::create([
                    'empleado_id' => $empBId,
                    'fecha'       => $fecha,
                    'hora_inicio' => $t->hora_inicio,
                    'hora_fin'    => $t->hora_fin,
                    'tipo'        => $t->tipo,
                    'parte'       => $t->parte ?? 1,
                    'notas'       => $t->notas,
                    'aud_usuario' => $audUsuario,
                ]);
            }

            return response()->json(['success' => true]);
        });
    }

    // ── Helpers privados ──────────────────────────────────────────────────────

    /**
     * Resuelve el listado de IDs de empleados que el usuario puede gestionar,
     * aplicando filtro de sucursal para rrhh_admin.
     */
    private function resolverEmpleadosIds(Request $request): array
    {
        $esAdminOGerencia = $this->esAdminRrhh() || $this->esGerenciaOps();
        $sucursalId = $request->query('sucursal_id');

        if ($esAdminOGerencia) {
            if ($sucursalId) {
                return DB::connection('pgsql')
                    ->table('empleados')
                    ->where('sucursal_id', $sucursalId)
                    ->where('activo', true)
                    ->pluck('id')
                    ->map(fn($id) => (int)$id)
                    ->all();
            }
            if ($this->esAdminRrhh()) return $this->todosEmpleadosActivos();
            return array_map('intval', $this->getSubordinadosIds());
        }

        // Si pide una sucursal adicional (user_sucursales), devolver todos sus empleados
        if ($sucursalId) {
            $user = $this->getEffectiveUser();
            $esSucursalAdicional = DB::connection('pgsql')
                ->table('user_sucursales')
                ->where('user_id', $user->id)
                ->where('sucursal_id', (int)$sucursalId)
                ->exists();

            if ($esSucursalAdicional) {
                return DB::connection('pgsql')
                    ->table('empleados')
                    ->where('sucursal_id', (int)$sucursalId)
                    ->where('activo', true)
                    ->pluck('id')
                    ->map(fn($id) => (int)$id)
                    ->all();
            }
        }

        $todos = array_map('intval', $this->getSubordinadosIds());

        // Incluir el propio empleado del jefe/gerente (getSubordinadosIds lo excluye)
        $propioId = DB::connection('pgsql')
            ->table('empleados')
            ->where('user_id', $this->getEffectiveUser()->id)
            ->where('activo', true)
            ->value('id');
        if ($propioId && !in_array((int) $propioId, $todos)) {
            $todos[] = (int) $propioId;
        }

        if ($sucursalId && !empty($todos)) {
            return DB::connection('pgsql')
                ->table('empleados')
                ->whereIn('id', $todos)
                ->where('sucursal_id', (int)$sucursalId)
                ->where('activo', true)
                ->pluck('id')
                ->map(fn($id) => (int)$id)
                ->all();
        }
        return $todos;
    }

    /**
     * Lista de sucursales para el selector del frontend.
     * Admin/gerencia_ops: todas las sucursales operativas.
     * Jefatura: sucursales del equipo + sucursales adicionales en user_sucursales.
     */
    private function getSucursalesParaSelector(): ?array
    {
        if ($this->esAdminRrhh() || $this->esGerenciaOps()) {
            return DB::connection('pgsql')
                ->table('sucursales as s')
                ->leftJoin('tipos_sucursal as t', 't.id', 's.tipo_sucursal_id')
                ->where('s.activa', true)
                ->where('t.codigo', 'operativa')
                ->orderBy('s.nombre')
                ->select('s.id', 's.nombre')
                ->get()
                ->toArray();
        }

        $user = $this->getEffectiveUser();

        // Sucursales del equipo (vía subordinados)
        $ids = $this->getSubordinadosIds();
        $sucursalesEquipo = empty($ids) ? collect() : DB::connection('pgsql')
            ->table('empleados as e')
            ->join('sucursales as s', 's.id', '=', 'e.sucursal_id')
            ->whereIn('e.id', $ids)
            ->where('e.activo', true)
            ->whereNotNull('e.sucursal_id')
            ->select('s.id', 's.nombre')
            ->distinct()
            ->get();

        // Sucursales adicionales asignadas en user_sucursales
        $sucursalesAdicionales = DB::connection('pgsql')
            ->table('user_sucursales as us')
            ->join('sucursales as s', 's.id', '=', 'us.sucursal_id')
            ->where('us.user_id', $user->id)
            ->where('s.activa', true)
            ->select('s.id', 's.nombre')
            ->get();

        $todas = $sucursalesEquipo->merge($sucursalesAdicionales)
            ->unique('id')
            ->sortBy('nombre')
            ->values()
            ->toArray();

        return count($todas) > 1 ? $todas : null;
    }

    /**
     * Todos los IDs de empleados activos para rrhh_admin sin filtro extra.
     */
    private function todosEmpleadosActivos(): array
    {
        return DB::connection('pgsql')
            ->table('empleados')
            ->where('activo', true)
            ->pluck('id')
            ->map(fn($id) => (int)$id)
            ->all();
    }

    /**
     * Devuelve eventos automáticos (vacaciones, permisos, incapacidades aprobadas)
     * agrupados por empleado_id y fecha.
     * Formato: [ empleado_id => [ 'YYYY-MM-DD' => evento, ... ], ... ]
     */
    private function getEventosAuto(array $empleadoIds, Carbon $inicio, Carbon $fin): array
    {
        if (empty($empleadoIds)) return [];

        $eventos = [];
        $inicioStr = $inicio->toDateString();
        $finStr    = $fin->toDateString();

        // ── Vacaciones aprobadas ─────────────────────────────────────────────
        $vacaciones = DB::connection('rrhh')
            ->table('vacaciones')
            ->whereIn('empleado_id', $empleadoIds)
            ->where('estado', 'aprobado')
            ->where('fecha_inicio', '<=', $finStr)
            ->where('fecha_fin',    '>=', $inicioStr)
            ->select('empleado_id', 'fecha_inicio', 'fecha_fin')
            ->get();

        foreach ($vacaciones as $v) {
            $cur = Carbon::parse($v->fecha_inicio)->max($inicio)->copy();
            $end = Carbon::parse($v->fecha_fin)->min($fin);
            while ($cur->lte($end)) {
                $f = $cur->toDateString();
                $eventos[$v->empleado_id][$f] = ['tipo' => 'vacacion', 'auto' => true, 'parte' => 99];
                $cur->addDay();
            }
        }

        // ── Permisos aprobados ───────────────────────────────────────────────
        $permisos = DB::connection('rrhh')
            ->table('permisos as p')
            ->join('tipos_permiso as tp', 'tp.id', '=', 'p.tipo_permiso_id')
            ->whereIn('p.empleado_id', $empleadoIds)
            ->where('p.estado', 'aprobado')
            ->whereBetween('p.fecha', [$inicioStr, $finStr])
            ->select('p.empleado_id', 'p.fecha', 'tp.categoria', 'p.hora_inicio', 'p.hora_fin', 'p.horas_solicitadas')
            ->get();

        foreach ($permisos as $p) {
            // Si ya tiene vacación ese día, no sobreescribir
            if (isset($eventos[$p->empleado_id][$p->fecha])) continue;
            $tipo = ($p->categoria === 'cadejo') ? 'dia_cadejo' : 'permiso';
            $conGoce = in_array($p->categoria, ['personal', 'especial', 'cadejo']);
            $eventos[$p->empleado_id][$p->fecha] = [
                'tipo'             => $tipo,
                'auto'             => true,
                'parte'            => 99,
                'con_goce'         => $conGoce,
                'hora_inicio'      => $p->hora_inicio ? substr($p->hora_inicio, 0, 5) : null,
                'hora_fin'         => $p->hora_fin    ? substr($p->hora_fin,    0, 5) : null,
                'horas_solicitadas'=> $p->horas_solicitadas,
            ];
        }

        // ── Incapacidades registradas ────────────────────────────────────────
        $incapacidades = DB::connection('rrhh')
            ->table('incapacidades')
            ->whereIn('empleado_id', $empleadoIds)
            ->where('fecha_inicio', '<=', $finStr)
            ->where('fecha_fin',    '>=', $inicioStr)
            ->select('empleado_id', 'fecha_inicio', 'fecha_fin')
            ->get();

        foreach ($incapacidades as $inc) {
            $cur = Carbon::parse($inc->fecha_inicio)->max($inicio)->copy();
            $end = Carbon::parse($inc->fecha_fin)->min($fin);
            while ($cur->lte($end)) {
                $f = $cur->toDateString();
                if (!isset($eventos[$inc->empleado_id][$f])) {
                    $eventos[$inc->empleado_id][$f] = ['tipo' => 'incapacidad', 'auto' => true, 'parte' => 99];
                }
                $cur->addDay();
            }
        }

        return $eventos;
    }

    /**
     * GET /rrhh/horarios/empleado/{empleadoId}
     * Devuelve el horario semanal de un empleado específico (para jefaturas/gerentes).
     */
    public function empleadoSemana(Request $request, int $empleadoId): JsonResponse
    {
        $semanaInicio = $request->query('semana_inicio');
        $inicio = $semanaInicio
            ? Carbon::parse($semanaInicio)->startOfWeek(Carbon::MONDAY)
            : Carbon::now()->startOfWeek(Carbon::MONDAY);
        $fin = $inicio->copy()->endOfWeek(Carbon::SUNDAY);

        $empleado = DB::connection('pgsql')
            ->table('empleados as e')
            ->leftJoin('cargos as c', 'e.cargo_id', '=', 'c.id')
            ->where('e.id', $empleadoId)
            ->where('e.activo', true)
            ->select('e.id', 'e.nombres', 'e.apellidos', 'c.nombre as cargo')
            ->first();

        if (!$empleado) {
            return response()->json(['error' => 'Empleado no encontrado'], 404);
        }

        $horarios = HorarioEmpleado::where('empleado_id', $empleadoId)
            ->whereBetween('fecha', [$inicio->toDateString(), $fin->toDateString()])
            ->get();

        $dias = [];
        foreach ($horarios as $h) {
            $fecha = $h->fecha instanceof \Carbon\Carbon ? $h->fecha->toDateString() : substr($h->fecha, 0, 10);
            if (!isset($dias[$fecha])) $dias[$fecha] = [];
            $dias[$fecha][] = [
                'hora_inicio' => $h->hora_inicio ? substr($h->hora_inicio, 0, 5) : null,
                'hora_fin'    => $h->hora_fin    ? substr($h->hora_fin,    0, 5) : null,
                'tipo'        => $h->tipo,
                'parte'       => $h->parte ?? 1,
                'notas'       => $h->notas,
            ];
        }

        $eventosAuto = $this->getEventosAuto([$empleadoId], $inicio, $fin);
        foreach ($eventosAuto[$empleadoId] ?? [] as $fecha => $evento) {
            if (!isset($dias[$fecha])) $dias[$fecha] = [];
            $tiposExistentes = array_column($dias[$fecha], 'tipo');
            if (!in_array($evento['tipo'], $tiposExistentes)) {
                $dias[$fecha][] = $evento;
            }
        }

        return response()->json([
            'semana_inicio' => $inicio->toDateString(),
            'semana_fin'    => $fin->toDateString(),
            'empleado'      => [
                'id'     => $empleado->id,
                'nombre' => trim($empleado->nombres . ' ' . $empleado->apellidos),
                'cargo'  => $empleado->cargo ?? '',
            ],
            'dias' => $dias,
        ]);
    }
}
