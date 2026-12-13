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
     * Resumen de la quincena según horarios, actualizado hasta hoy:
     *  - Días laborados: días con turno de trabajo (tipo normal). Sin horario no cuenta.
     *  - Horas extras: lo que pasa de 44 h en cada semana (lunes a domingo), en orden cronológico;
     *    la semana se acumula aunque empiece en la quincena anterior.
     *  - Nocturnidad: horas trabajadas entre 7:00 p. m. y 6:00 a. m.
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
        $hasta = $fin->lt($hoy) ? $fin->copy() : $hoy->copy();   // se cuenta hasta hoy
        $desde = $ini->copy()->startOfWeek(Carbon::MONDAY);      // para acumular la semana completa
        $LIMITE = 44.0;

        // Gerencia de Operaciones: por defecto ve a su gente a cargo (sus gerentes);
        // al escoger una sucursal ve a todo el personal de esa sucursal.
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
            'limite_semanal' => $LIMITE,
            'sucursales' => $this->getSucursalesParaSelector(),
        ];
        if (empty($ids)) return response()->json($base + ['empleados' => [], 'totales' => null]);

        $emps = DB::connection('pgsql')->table('empleados as e')
            ->leftJoin('cargos as c', 'e.cargo_id', '=', 'c.id')
            ->leftJoin('sucursales as s', 's.id', '=', 'e.sucursal_id')
            ->whereIn('e.id', $ids)->where('e.activo', true)
            ->orderBy('c.nombre')->orderBy('e.nombres')
            ->leftJoin('tipos_sucursal as ts', 'ts.id', '=', 's.tipo_sucursal_id')
            ->get(['e.id', 'e.codigo', 'e.nombres', 'e.apellidos', 'e.fecha_ingreso', 'c.nombre as cargo', 's.nombre as sucursal', 'ts.codigo as tipo_sucursal']);

        // Permisos e incapacidades: mismo cálculo que la planilla (sin goce e incapacidades descuentan;
        // ISSS a partir del 4.º día). Los permisos con goce se pagan: cuentan como laborados.
        $svc      = app(\App\Services\RRHH\PlanillaSalariosService::class);
        $permisos = $svc->getPermisos($ids, $ini, $hasta);
        $incaps   = $svc->getIncapacidades($ids, $ini, $hasta);
        $vacio    = collect();

        $turnos = HorarioEmpleado::whereIn('empleado_id', $ids)
            ->whereBetween('fecha', [$desde->toDateString(), $fin->toDateString()])
            ->get(['empleado_id', 'fecha', 'hora_inicio', 'hora_fin', 'tipo'])
            ->groupBy('empleado_id');

        // Ausencias injustificadas y días de suspensión: se quita el día y el séptimo de esa semana
        $rangoQ = [$ini->toDateString(), $hasta->toDateString()];
        $faltas = [];   // empleado_id => [fecha => 'ausencia'|'suspension']
        foreach (\App\Models\RRHH\AusenciaInjustificada::whereIn('empleado_id', $ids)->whereBetween('fecha', $rangoQ)->get(['empleado_id', 'fecha']) as $a) {
            $faltas[$a->empleado_id][substr((string) ($a->fecha instanceof Carbon ? $a->fecha->toDateString() : $a->fecha), 0, 10)] = 'ausencia';
        }
        foreach (\App\Models\RRHH\DiaSuspension::with('amonestacion:id,empleado_id')
            ->whereHas('amonestacion', fn ($q) => $q->whereIn('empleado_id', $ids)->where('estado', 'aprobado')
                ->where('aplica_suspension', true)->where('invalidada', false))
            ->whereBetween('fecha', $rangoQ)->get() as $s) {
            $faltas[$s->amonestacion->empleado_id][substr((string) ($s->fecha instanceof Carbon ? $s->fecha->toDateString() : $s->fecha), 0, 10)] = 'suspension';
        }

        $min = fn ($h) => ((int) substr($h, 0, 2)) * 60 + (int) substr($h, 3, 2);
        $nocturnos = function (int $a, int $b): int {       // minutos entre 19:00 y 06:00 (b puede pasar de 1440)
            $n = 0;
            foreach ([[0, 360], [1140, 1800], [2580, 2880]] as [$x, $y]) {
                $n += max(0, min($b, $y) - max($a, $x));
            }
            return $n;
        };

        $filas = [];
        foreach ($emps as $e) {
            $porDia = [];   // fecha => [min, noct, programado]
            foreach ($turnos->get($e->id, collect()) as $t) {
                if ($t->tipo !== 'normal' || !$t->hora_inicio || !$t->hora_fin) continue;
                $f = $t->fecha instanceof Carbon ? $t->fecha->toDateString() : substr((string) $t->fecha, 0, 10);
                $a = $min($t->hora_inicio); $b = $min($t->hora_fin);
                if ($b <= $a) $b += 1440;
                $porDia[$f] ??= ['min' => 0, 'noct' => 0];
                $porDia[$f]['min']  += $b - $a;
                $porDia[$f]['noct'] += $nocturnos($a, $b);
            }
            ksort($porDia);
            $misFaltas = $faltas[$e->id] ?? [];
            // El día de ausencia o suspensión no se trabajó: no suma días ni horas
            foreach (array_keys($misFaltas) as $f) unset($porDia[$f]);
            $nAus  = count(array_filter($misFaltas, fn ($t) => $t === 'ausencia'));
            $nSusp = count(array_filter($misFaltas, fn ($t) => $t === 'suspension'));
            $semFalta = [];
            foreach (array_keys($misFaltas) as $f) $semFalta[Carbon::parse($f, $tz)->startOfWeek(Carbon::MONDAY)->toDateString()] = true;
            $nSeptimos = count($semFalta);

            $dias = 0; $prog = 0; $minT = 0; $noct = 0; $extra = 0.0;
            $semanas = []; $acum = []; // semana => horas acumuladas
            foreach ($porDia as $f => $d) {
                $fc = Carbon::parse($f, $tz);
                $sem = $fc->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
                $dentro = $f >= $ini->toDateString() && $f <= $fin->toDateString();
                if ($dentro) $prog++;
                if ($f > $hasta->toDateString()) continue;           // aún no ocurre
                $h = $d['min'] / 60;
                $antes = $acum[$sem] ?? 0.0;
                $acum[$sem] = $antes + $h;
                $ex = max(0, $acum[$sem] - max($LIMITE, $antes));     // lo que pasa de 44 en este día
                if (!$dentro) continue;                               // días de la quincena anterior solo suman a la semana
                $dias++; $minT += $d['min']; $noct += $d['noct']; $extra += $ex;
                $semanas[$sem] ??= ['inicio' => $sem, 'fin' => $fc->copy()->endOfWeek(Carbon::SUNDAY)->toDateString(), 'horas' => 0, 'extras' => 0];
                $semanas[$sem]['horas']  = round($acum[$sem], 2);
                $semanas[$sem]['extras'] = round(($semanas[$sem]['extras'] ?? 0) + $ex, 2);
            }

            // Permisos sin goce e incapacidades (días que descuenta la planilla)
            $sinGoce = 0.0; $diasConGoce = [];
            foreach ($permisos->where('empleado_id', $e->id) as $p) {
                $nd = (float) ($p->dias ?? ($p->horas_solicitadas ? $p->horas_solicitadas / 8 : 0));
                if ($p->tipoPermiso && $p->tipoPermiso->categoria === 'sin_goce') { $sinGoce += $nd; continue; }
                $f0 = Carbon::parse($p->fecha, $tz);
                for ($i = 0; $i < (int) floor($nd); $i++) {
                    $fx = $f0->copy()->addDays($i)->toDateString();
                    if ($fx >= $ini->toDateString() && $fx <= $hasta->toDateString()) $diasConGoce[$fx] = true;
                }
            }
            $noTrab = $svc->calcDiasNoTrabajados($e->id, $permisos, $incaps, $vacio, $vacio, $vacio, $ini, $hasta);
            $diasIncap = max(0, round($noTrab - $sinGoce, 2));
            $descontados = $nAus + $nSusp + $nSeptimos + $sinGoce + $diasIncap;

            $administrativo = ($e->tipo_sucursal ?? '') !== 'operativa';
            if ($administrativo) {
                // Administrativos no llevan horario: se asumen los 15 días de la quincena
                // (a la fecha si está en curso, y desde su ingreso si entró en la quincena)
                $desdeBase = $ini->copy();
                if ($e->fecha_ingreso && Carbon::parse($e->fecha_ingreso, $tz)->gt($desdeBase)) $desdeBase = Carbon::parse($e->fecha_ingreso, $tz)->startOfDay();
                $baseDias = $desdeBase->gt($hasta) ? 0 : min(15, (int) $desdeBase->diffInDays($hasta) + 1);
                if (!$fin->gt($hoy) && $desdeBase->lte($ini)) $baseDias = 15;   // quincena cerrada completa
                $dias = max(0, round($baseDias - $descontados, 2));
                $prog = 15;
            } else {
                // Restaurantes: por horario; los permisos con goce (día completo) se pagan y cuentan como laborados
                foreach (array_keys($diasConGoce) as $fx) {
                    if (!isset($porDia[$fx]) && !isset($misFaltas[$fx])) $dias++;
                }
            }

            $filas[] = [
                'id' => $e->id, 'codigo' => $e->codigo,
                'administrativo' => $administrativo,
                'sin_goce'       => round($sinGoce, 2),
                'incapacidad'    => $diasIncap,
                'nombre' => trim($e->nombres . ' ' . $e->apellidos),
                'cargo' => $e->cargo ?? '', 'sucursal' => $e->sucursal ?? '',
                'dias_laborados'  => $dias,
                'dias_programados'=> $prog,
                'horas'           => round($minT / 60, 2),
                'nocturnas'       => round($noct / 60, 2),
                'extras'          => round($extra, 2),
                'ausencias'       => $nAus,
                'suspension'      => $nSusp,
                'septimos'        => $nSeptimos,
                'dias_descontados'=> round($descontados, 2),
                'fechas_faltas'   => $misFaltas,
                'sin_horario'     => !$administrativo && $prog === 0,
                'semanas'         => array_values($semanas),
            ];
        }

        $col = collect($filas);
        return response()->json($base + [
            'empleados' => $filas,
            'totales' => [
                'personas' => $col->count(),
                'sin_horario' => $col->where('sin_horario', true)->count(),
                'dias_laborados' => $col->sum('dias_laborados'),
                'horas' => round($col->sum('horas'), 2),
                'nocturnas' => round($col->sum('nocturnas'), 2),
                'extras' => round($col->sum('extras'), 2),
                'con_extras' => $col->where('extras', '>', 0)->count(),
                'ausencias' => $col->sum('ausencias'),
                'suspension' => $col->sum('suspension'),
                'septimos' => $col->sum('septimos'),
                'incapacidad' => round($col->sum('incapacidad'), 2),
                'sin_goce' => round($col->sum('sin_goce'), 2),
                'dias_descontados' => $col->sum('dias_descontados'),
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
