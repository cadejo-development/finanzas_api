<?php

namespace App\Http\Controllers\Api\RRHH;

use App\Models\RRHH\ContratoEmpleado;
use App\Models\RRHH\IngresoPersonal;
use App\Models\RRHH\PeriodoPrueba;
use App\Models\RRHH\PeriodoPruebaCriterio;
use App\Models\RRHH\TipoContrato;
use App\Models\RRHH\PlantillaContrato;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class IngresoPersonalController extends RRHHBaseController
{
    use \App\Http\Controllers\Api\RRHH\Traits\RRHHCapturesExceptions;

    /**
     * GET /api/rrhh/ingresos
     */
    public function index(): JsonResponse
    {
        $query = IngresoPersonal::with('periodoPrueba')->orderByDesc('fecha_ingreso');

        // Personal de RRHH (admin, analistas, técnico de planillas) da seguimiento a todos los ingresos
        $esRrhh = $this->esAdminRrhh() || $this->esAnalistaRrhh()
            || $this->getEffectiveUser()->hasRole('tecnico_planillas', self::RRHH_SYSTEM_ID);
        if (!$esRrhh) {
            $ids = $this->getSubordinadosIds();
            $query->whereIn('empleado_id', $ids);
        }

        $ingresos = $query->get();

        // ── Solo casos abiertos ──────────────────────────────────────────────
        // Fuera: no se presentó, no aprobado, renuncia, desvinculado, empleado inactivo o con baja.
        // Aprobados: pasan a RRHH (salen del listado de jefaturas); RRHH los ve hasta emitir el definitivo.
        $ids = $ingresos->pluck('empleado_id')->filter()->unique()->values()->all();
        $activos = $ids ? DB::connection('pgsql')->table('empleados')->whereIn('id', $ids)->where('activo', true)->pluck('id')->map(fn ($v) => (int) $v)->all() : [];
        $conBaja = $ids ? DB::connection('rrhh')->table('desvinculaciones')
            ->whereIn('empleado_id', array_map('strval', $ids))
            ->where(function ($q) { $q->whereNull('estado')->orWhereNotIn('estado', ['retractada', 'rechazado']); })
            ->pluck('empleado_id')->map(fn ($v) => (int) $v)->all() : [];
        $contratos = $ids ? DB::connection('rrhh')->table('contratos_empleado as ce')
            ->join('tipos_contrato as tc', 'tc.id', '=', 'ce.tipo_contrato_id')
            ->whereIn('ce.empleado_id', $ids)->where('ce.estado', '!=', 'cancelado')
            ->get(['ce.empleado_id', 'tc.es_periodo_prueba', 'tc.duracion_dias', 'tc.codigo']) : collect();
        $conContrato   = $contratos->pluck('empleado_id')->map(fn ($v) => (int) $v)->unique()->all();
        $conDefinitivo = $contratos->filter(fn ($t) => !$t->es_periodo_prueba && $t->duracion_dias === null
            && !str_starts_with((string) $t->codigo, 'TEMP'))->pluck('empleado_id')->map(fn ($v) => (int) $v)->unique()->all();

        $ingresos = $ingresos->filter(function ($ing) use ($esRrhh, $activos, $conBaja, $conDefinitivo) {
            $emp = (int) $ing->empleado_id;
            if ($ing->confirmacion === 'no_show') return false;
            if ($emp && (!in_array($emp, $activos, true) || in_array($emp, $conBaja, true))) return false;
            $estado = $ing->periodoPrueba?->estado;
            if (in_array($estado, ['no_aprobado', 'renuncia', 'desvinculado'], true)) return false;
            if ($estado === 'aprobado') return $esRrhh && !in_array($emp, $conDefinitivo, true);
            return true;
        })->values()->map(function ($ing) use ($conContrato, $conDefinitivo) {
            $ing->tiene_contrato   = in_array((int) $ing->empleado_id, $conContrato, true);
            $ing->tiene_definitivo = in_array((int) $ing->empleado_id, $conDefinitivo, true);
            $ing->es_restaurante   = $ing->empleado_id ? $this->esEmpleadoDeRestaurante((int) $ing->empleado_id) : false;
            return $ing;
        });

        // Adjuntar estado del perfil del cargo (cross-DB: pgsql)
        $empleadoIds = $ingresos->pluck('empleado_id')->unique()->filter()->values()->all();
        if (!empty($empleadoIds)) {
            $empPg = DB::connection('pgsql')
                ->table('empleados')
                ->whereIn('id', $empleadoIds)
                ->get(['id', 'cargo_id', 'codigo'])->keyBy('id');
            $cargoPorEmpleado = $empPg->map(fn($e) => $e->cargo_id);

            $cargoIds = $cargoPorEmpleado->unique()->filter()->values()->all();
            $perfilPorCargo = DB::connection('pgsql')
                ->table('cargos')
                ->whereIn('id', $cargoIds)
                ->get(['id', 'funciones', 'horario'])
                ->keyBy('id');

            $ingresos = $ingresos->map(function ($ing) use ($cargoPorEmpleado, $perfilPorCargo, $empPg) {
                $ing->empleado_codigo     = $empPg->get($ing->empleado_id)?->codigo;
                $cargoId = $cargoPorEmpleado->get($ing->empleado_id);
                $cargo   = $cargoId ? $perfilPorCargo->get($cargoId) : null;
                $ing->cargo_id            = $cargoId;
                $ing->cargo_tiene_funciones = !empty($cargo?->funciones);
                $ing->cargo_tiene_horario   = !empty($cargo?->horario);
                return $ing;
            });
        }

        return response()->json(['success' => true, 'data' => $ingresos]);
    }

    /**
     * GET /api/rrhh/ingresos/criterios-evaluacion
     * Devuelve los criterios activos para el formulario de evaluación.
     */
    public function criteriosEvaluacion(): JsonResponse
    {
        $criterios = PeriodoPruebaCriterio::where('activo', true)
            ->orderBy('orden')
            ->get(['id', 'orden', 'pregunta', 'descripcion']);

        return response()->json(['success' => true, 'data' => $criterios]);
    }

    /**
     * POST /api/rrhh/ingresos
     */
    public function store(Request $request): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request) {
            $validated = $request->validate([
                'empleado_id'   => 'required|integer',
                'fecha_ingreso' => 'required|date',
                'observaciones' => 'nullable|string|max:1000',
            ]);

            if (!$this->puedeGestionar($validated['empleado_id'])) {
                return response()->json(['success' => false, 'message' => 'El empleado no pertenece a tu equipo.'], 403);
            }

            $existe = IngresoPersonal::where('empleado_id', $validated['empleado_id'])
                ->where('fecha_ingreso', $validated['fecha_ingreso'])
                ->exists();

            if ($existe) {
                return response()->json(['success' => false, 'message' => 'Ya existe un registro de ingreso para este empleado en esa fecha.'], 422);
            }

            $enriched       = $this->enrichWithEmpleadoData([['empleado_id' => $validated['empleado_id']]]);
            $empleadoNombre = $enriched[0]['empleado_nombre'] ?? "Empleado #{$validated['empleado_id']}";
            $cargoNombre    = $enriched[0]['cargo_nombre']    ?? null;
            $sucursalNombre = $enriched[0]['sucursal_nombre'] ?? null;

            $ingreso = IngresoPersonal::create([
                'empleado_id'      => $validated['empleado_id'],
                'registrado_por_id'=> Auth::id(),
                'empleado_nombre'  => $empleadoNombre,
                'cargo_nombre'     => $cargoNombre,
                'sucursal_nombre'  => $sucursalNombre,
                'fecha_ingreso'    => $validated['fecha_ingreso'],
                'confirmacion'     => 'pendiente',
                'observaciones'    => $validated['observaciones'] ?? null,
                'aud_usuario'      => Auth::user()->email,
            ]);

            $fechaInicio    = \Carbon\Carbon::parse($validated['fecha_ingreso']);
            $fechaFinPrueba = $fechaInicio->copy()->addDays(PeriodoPrueba::DIAS_DEFAULT);

            PeriodoPrueba::create([
                'ingreso_id'        => $ingreso->id,
                'empleado_id'       => $validated['empleado_id'],
                'fecha_inicio'      => $fechaInicio,
                'fecha_fin_estimada'=> $fechaFinPrueba,
                'responsable_id'    => Auth::id(),
                'estado'            => 'en_prueba',
                'aud_usuario'       => Auth::user()->email,
            ]);

            $ingreso->load('periodoPrueba');

            try {
                $this->notificarAdminsRrhh(
                    tipo:           'Nuevo Ingreso de Personal',
                    empleadoNombre: $empleadoNombre,
                    detalles: array_filter([
                        'Cargo'                   => $cargoNombre,
                        'Sucursal'                => $sucursalNombre,
                        'Fecha de ingreso'        => $validated['fecha_ingreso'],
                        'Período de prueba hasta' => $fechaInicio->copy()->addDays(PeriodoPrueba::DIAS_DEFAULT)->toDateString(),
                    ]),
                    rutaFrontend: 'ingresos-personal',
                );
                $ingreso->update(['notificado_admin_en' => now()]);
            } catch (\Throwable $e) {
                Log::warning('IngresoPersonal: error notificando admins', ['error' => $e->getMessage()]);
            }

            return response()->json(['success' => true, 'data' => $ingreso], 201);
        });
    }

    /**
     * GET /api/rrhh/ingresos/{id}
     */
    public function show(int $id): JsonResponse
    {
        $ingreso = IngresoPersonal::with('periodoPrueba')->findOrFail($id);
        return response()->json(['success' => true, 'data' => $ingreso]);
    }

    /**
     * DELETE /api/rrhh/ingresos/{id}
     */
    public function destroy(int $id): JsonResponse
    {
        return $this->captureAndRespond(request(), function () use ($id) {
            if (!$this->esAdminRrhh()) {
                return response()->json(['success' => false, 'message' => 'Solo el administrador de RRHH puede eliminar registros de ingreso.'], 403);
            }

            IngresoPersonal::findOrFail($id)->delete();

            return response()->json(['success' => true, 'message' => 'Registro de ingreso eliminado.']);
        });
    }

    /**
     * PATCH /api/rrhh/ingresos/{id}/confirmacion
     * Registra si el empleado se presentó en su primer día.
     * Si se presentó: genera automáticamente el contrato por servicio profesional.
     */
    public function confirmar(Request $request, int $id): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request, $id) {
            $ingreso = IngresoPersonal::with('periodoPrueba')->findOrFail($id);

            $validated = $request->validate([
                'confirmacion'       => 'required|in:se_presento,no_show,reprogramado',
                'nueva_fecha_ingreso'=> 'required_if:confirmacion,reprogramado|nullable|date|after:today',
                'observaciones'      => 'nullable|string|max:1000',
            ]);

            $ingreso->update([
                'confirmacion'       => $validated['confirmacion'],
                'confirmado_en'      => now(),
                'confirmado_por_id'  => Auth::id(),
                'nueva_fecha_ingreso'=> $validated['nueva_fecha_ingreso'] ?? null,
                'observaciones'      => $validated['observaciones'] ?? $ingreso->observaciones,
                'aud_usuario'        => Auth::user()->email,
            ]);

            // No Show → liberar plaza, desactivar empleado y notificar a admins RRHH
            if ($validated['confirmacion'] === 'no_show') {
                if ($ingreso->empleado_id) {
                    $empNoShow = \App\Models\RRHH\Empleado::find($ingreso->empleado_id);
                    if ($empNoShow?->plaza_id) {
                        // Libera la plaza y cierra su historial (fecha efectiva = día de ingreso)
                        app(\App\Services\RRHH\PlazaHistorialService::class)->liberarEmpleado(
                            (int) $empNoShow->id,
                            \Carbon\Carbon::parse($ingreso->fecha_ingreso ?? now()),
                            'no_show'
                        );
                    }
                    // Sin acceso al portal: cancelar el programado, desactivar usuario y cerrar sesiones
                    app(\App\Services\RRHH\AccesoUsuarioService::class)->cancelarAlta((int) $ingreso->empleado_id);
                    ContratoEmpleado::where('ingreso_id', $ingreso->id)->whereIn('estado', ['borrador', 'activo'])
                        ->update(['estado' => 'cancelado', 'aud_usuario' => Auth::user()->email . ':no_show']);
                    app(\App\Services\RRHH\AccesoUsuarioService::class)->desactivarPorBaja((int) $ingreso->empleado_id, Auth::user()->email . ':no_show');
                    $empNoShow?->update([
                        'activo'      => false,
                        'plaza_id'    => null,
                        'updated_at'  => now(),
                        'aud_usuario' => Auth::user()->email,
                    ]);
                }

                try {
                    $this->notificarAdminsRrhh(
                        tipo:           'No Show — Primer Dia',
                        empleadoNombre: $ingreso->empleado_nombre,
                        detalles: array_filter([
                            'Cargo'          => $ingreso->cargo_nombre,
                            'Sucursal'       => $ingreso->sucursal_nombre,
                            'Fecha esperada' => $ingreso->fecha_ingreso?->toDateString(),
                            'Observaciones'  => $validated['observaciones'] ?? null,
                        ]),
                        rutaFrontend: "ingresos-personal?ver={$ingreso->id}",
                    );
                } catch (\Throwable $e) {
                    Log::warning('IngresoPersonal: error notificando No Show', ['error' => $e->getMessage()]);
                }
            }

            // Reprogramado → actualizar período de prueba
            if ($validated['confirmacion'] === 'reprogramado' && !empty($validated['nueva_fecha_ingreso'])) {
                $nuevaFecha = \Carbon\Carbon::parse($validated['nueva_fecha_ingreso']);
                $ingreso->periodoPrueba?->update([
                    'fecha_inicio'       => $nuevaFecha,
                    'fecha_fin_estimada' => $nuevaFecha->copy()->addDays(PeriodoPrueba::DIAS_DEFAULT),
                    'aud_usuario'        => Auth::user()->email,
                ]);
            }

            // Se presentó → asignar honorarios (tipo planilla) + generar contrato servicios profesionales
            $contratoPS = null;
            if ($validated['confirmacion'] === 'se_presento') {
                $periodo = $ingreso->periodoPrueba;
                if ($periodo) {
                    $this->asignarHonorariosParaPrueba(
                        $ingreso->empleado_id,
                        \Carbon\Carbon::parse($periodo->fecha_inicio),
                        \Carbon\Carbon::parse($periodo->fecha_fin_estimada)
                    );
                }
                $contratoPS = $this->autoGenerarContratoPS($ingreso);
                // Acceso al portal y bienvenida: hasta que se presenta
                try {
                    app(\App\Services\RRHH\AccesoUsuarioService::class)->alPresentarse((int) $ingreso->empleado_id, Auth::user()->email);
                } catch (\Throwable $e) {
                    Log::warning('IngresoPersonal: acceso no creado', ['empleado_id' => $ingreso->empleado_id, 'error' => $e->getMessage()]);
                }
            }

            $ingreso->load('periodoPrueba');

            return response()->json([
                'success'    => true,
                'data'       => $ingreso,
                'contrato_ps'=> $contratoPS,
            ]);
        });
    }

    /**
     * PATCH /api/rrhh/ingresos/{id}/periodo-prueba
     * Evalúa el período de prueba con puntaje de criterios.
     * Si estado=aprobado, el puntaje debe ser >= 7. Notifica a RRHH la AP de contratación;
     * el contrato definitivo lo elabora RRHH (no se genera automáticamente).
     */
    /**
     * PATCH /rrhh/periodos-prueba/empleado/{empleadoId}/inicio-salarios  {fecha|null, nota}
     * Fija la fecha desde la que el empleado entra a la planilla de salarios (prioridad sobre la regla de prueba).
     */
    public function inicioSalarios(Request $request, int $empleadoId): JsonResponse
    {
        $v = $request->validate([
            'fecha' => 'nullable|date',
            'nota'  => 'nullable|string|max:500',
        ]);
        $p = PeriodoPrueba::where('empleado_id', $empleadoId)->orderByDesc('fecha_inicio')->orderByDesc('id')->first();
        if (!$p) return response()->json(['success' => false, 'message' => 'El empleado no tiene período de prueba registrado.'], 404);

        \Illuminate\Support\Facades\DB::connection('rrhh')->table('periodos_prueba')->where('id', $p->id)->update([
            'fecha_inicio_salarios' => $v['fecha'] ?? null,
            'inicio_salarios_por'   => Auth::user()?->email ?? 'sistema',
            'inicio_salarios_nota'  => $v['nota'] ?? null,
            'updated_at'            => now(),
        ]);
        return response()->json(['success' => true, 'periodo_prueba_id' => $p->id, 'fecha_inicio_salarios' => $v['fecha'] ?? null]);
    }

    public function actualizarPeriodoPrueba(Request $request, int $id): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request, $id) {
            $ingreso = IngresoPersonal::with('periodoPrueba')->findOrFail($id);

            if (!$ingreso->periodoPrueba) {
                return response()->json(['success' => false, 'message' => 'Este ingreso no tiene período de prueba registrado.'], 404);
            }

            $validated = $request->validate([
                'estado'                => 'required|in:' . implode(',', PeriodoPrueba::ESTADOS),
                'comentarios'           => 'nullable|string|max:2000',
                'responsable_id'        => 'nullable|integer',
                'puntaje_evaluacion'    => 'nullable|numeric|min:0|max:10',
                'respuestas_evaluacion' => 'nullable|array',
            ]);

            // La evaluación de contratación se habilita 5 días antes del fin de la prueba
            $finPrueba = $ingreso->periodoPrueba->fecha_fin_estimada;
            if (in_array($validated['estado'], ['aprobado', 'no_aprobado'], true) && $finPrueba
                && now()->startOfDay()->lt(\Carbon\Carbon::parse($finPrueba)->startOfDay()->subDays(5))) {
                $desde = \Carbon\Carbon::parse($finPrueba)->subDays(5)->format('d/m/Y');
                return response()->json([
                    'success' => false,
                    'message' => "La evaluación de contratación se habilita 5 días antes de que venza la prueba (desde el $desde).",
                ], 422);
            }

            // Validar que si quiere contratar, el puntaje sea >= 7
            if ($validated['estado'] === 'aprobado') {
                $puntaje = $validated['puntaje_evaluacion'] ?? null;
                if ($puntaje === null || $puntaje < 7) {
                    return response()->json([
                        'success' => false,
                        'message' => "El puntaje de evaluación debe ser 7 o mayor para aprobar la contratación. Puntaje actual: {$puntaje}/10.",
                    ], 422);
                }
            }

            $periodo = $ingreso->periodoPrueba;
            $periodo->update([
                'estado'                => $validated['estado'],
                'comentarios'           => $validated['comentarios'] ?? $periodo->comentarios,
                'responsable_id'        => $validated['responsable_id'] ?? $periodo->responsable_id,
                'puntaje_evaluacion'    => $validated['puntaje_evaluacion'] ?? $periodo->puntaje_evaluacion,
                'respuestas_evaluacion' => $validated['respuestas_evaluacion'] ?? $periodo->respuestas_evaluacion,
                'evaluado_en'           => in_array($validated['estado'], ['aprobado', 'no_aprobado']) ? now() : $periodo->evaluado_en,
                'evaluado_por_id'       => in_array($validated['estado'], ['aprobado', 'no_aprobado']) ? Auth::id() : $periodo->evaluado_por_id,
                'aud_usuario'           => Auth::user()->email,
            ]);

            // AP → notificar a admins RRHH (sin notificar al empleado)
            if (in_array($validated['estado'], ['aprobado', 'no_aprobado'])) {
                try {
                    $tipoAP  = $validated['estado'] === 'aprobado'
                        ? 'AP de Contratacion — Contrato Indefinido'
                        : 'AP de No Contratacion — Fin de Periodo de Prueba';
                    $accion  = $validated['estado'] === 'aprobado'
                        ? "Período aprobado (puntaje {$validated['puntaje_evaluacion']}/10). Proceder con la emisión del contrato indefinido."
                        : "Período no aprobado. Proceder con la notificación formal al colaborador.";

                    $this->notificarAdminsRrhh(
                        tipo:           $tipoAP,
                        empleadoNombre: $ingreso->empleado_nombre,
                        detalles: array_filter([
                            'Cargo'          => $ingreso->cargo_nombre,
                            'Sucursal'       => $ingreso->sucursal_nombre,
                            'Puntaje'        => ($validated['puntaje_evaluacion'] ?? '—') . '/10',
                            'Fin de periodo' => $periodo->fecha_fin_estimada?->toDateString(),
                            'Comentarios'    => $validated['comentarios'] ?? null,
                            'Acción'         => $accion,
                        ]),
                        rutaFrontend: "ingresos-personal?ver={$ingreso->id}",
                    );
                } catch (\Throwable $e) {
                    Log::warning('IngresoPersonal: error notificando AP contratación', ['error' => $e->getMessage()]);
                }
            }

            // Renuncia / Desvinculado → notificar a admins RRHH (proceso interno)
            if (in_array($validated['estado'], ['renuncia', 'desvinculado'])) {
                try {
                    $labels = [
                        'renuncia'     => 'Periodo de Prueba — Renuncia',
                        'desvinculado' => 'Periodo de Prueba — Desvinculacion',
                    ];
                    $this->notificarAdminsRrhh(
                        tipo:           $labels[$validated['estado']],
                        empleadoNombre: $ingreso->empleado_nombre,
                        detalles: array_filter([
                            'Cargo'        => $ingreso->cargo_nombre,
                            'Sucursal'     => $ingreso->sucursal_nombre,
                            'Comentarios'  => $validated['comentarios'] ?? null,
                        ]),
                        rutaFrontend: "ingresos-personal?ver={$ingreso->id}",
                    );
                } catch (\Throwable $e) {
                    Log::warning('IngresoPersonal: error notificando renuncia/desvinculación período', ['error' => $e->getMessage()]);
                }
            }

            // Aprobado → transicionar a planilla salarios. El contrato definitivo NO se genera aquí:
            // lo elabora RRHH después de la aprobación y de la AP de contratación.
            $contratoIndefinido = null;
            if ($validated['estado'] === 'aprobado') {
                if ($periodo->fecha_fin_estimada) {
                    // Último día de honorarios = día anterior al inicio del contrato indefinido
                    $this->transicionarASalarios(
                        $ingreso->empleado_id,
                        $this->inicioContratoIndefinido($ingreso)->subDay()
                    );
                }
            }

            $ingreso->load('periodoPrueba');

            return response()->json([
                'success'             => true,
                'data'                => $ingreso,
                'contrato_indefinido' => $contratoIndefinido,
            ]);
        });
    }

    // ── Helpers de contratos automáticos ────────────────────────────────────────

    /**
     * Genera automáticamente el contrato por servicio profesional (período de prueba).
     * Busca el TipoContrato con es_periodo_prueba=true y su primera plantilla activa.
     * Devuelve el contrato creado o null si no hay tipo/plantilla configurado.
     */
    private function autoGenerarContratoPS(IngresoPersonal $ingreso): ?array
    {
        try {
            $tipo = TipoContrato::where('es_periodo_prueba', true)->where('activo', true)->first();
            if (!$tipo) return null;

            // Ya generado (p. ej. por RRHH al registrarlo en Selección y Contratación)
            if (ContratoEmpleado::where('empleado_id', $ingreso->empleado_id)->where('tipo_contrato_id', $tipo->id)
                ->where('estado', '!=', 'cancelado')->exists()) return null;

            $plantilla = PlantillaContrato::where('tipo_contrato_id', $tipo->id)
                ->where('activo', true)
                ->orderBy('id')
                ->first();

            $contrato = ContratoEmpleado::create([
                'empleado_id'     => $ingreso->empleado_id,
                'empleado_nombre' => $ingreso->empleado_nombre,
                'ingreso_id'      => $ingreso->id,
                'tipo_contrato_id'=> $tipo->id,
                'plantilla_id'    => $plantilla?->id,
                'fecha_inicio'    => $ingreso->fecha_ingreso,
                'fecha_fin'       => $ingreso->periodoPrueba?->fecha_fin_estimada,
                'estado'          => 'activo',
                'generado_por_id' => Auth::id(),
                'aud_usuario'     => Auth::user()->email,
            ]);

            $contrato->load('tipoContrato');

            return [
                'id'           => $contrato->id,
                'tipo'         => $contrato->tipoContrato?->nombre,
                'tiene_pdf'    => $plantilla !== null,
                'plantilla_id' => $plantilla?->id,
            ];
        } catch (\Throwable $e) {
            Log::warning('IngresoPersonal: error auto-generando contrato PS', ['error' => $e->getMessage(), 'ingreso_id' => $ingreso->id]);
            return null;
        }
    }

    /** La columna empleado_tipo_planilla.manual existe (ajustes manuales de RRHH). */
    private function etpTieneManual(): bool
    {
        static $v = null;
        return $v ??= \Illuminate\Support\Facades\Schema::connection('pgsql')->hasColumn('empleado_tipo_planilla', 'manual');
    }

    /**
     * Asigna tipo_planilla=honorarios al empleado por el período de prueba.
     * Cierra la asignación de salarios para que no aparezca en planilla salarios durante prueba.
     */
    private function asignarHonorariosParaPrueba(int $empleadoId, \Carbon\Carbon $fechaInicio, \Carbon\Carbon $fechaFinPrueba): void
    {
        try {
            $salId = DB::connection('pgsql')->table('tipo_planilla')->where('slug', 'salarios')->value('id');
            $honId = DB::connection('pgsql')->table('tipo_planilla')->where('slug', 'honorarios')->value('id');

            if (!$salId || !$honId) return;

            // Eliminar salarios mientras está en prueba — se recrea al aprobar (salvo ajuste manual de RRHH)
            DB::connection('pgsql')->table('empleado_tipo_planilla')
                ->where('empleado_id', $empleadoId)
                ->where('tipo_planilla_id', $salId)
                ->when($this->etpTieneManual(), fn ($w) => $w->where(fn ($q) => $q->whereNull('manual')->orWhere('manual', false)))
                ->delete();

            // Upsert honorarios
            $existing = DB::connection('pgsql')->table('empleado_tipo_planilla')
                ->where('empleado_id', $empleadoId)
                ->where('tipo_planilla_id', $honId)
                ->first();

            if ($existing && !empty($existing->manual)) {
                // Ajuste manual de RRHH: no se toca
            } elseif ($existing) {
                DB::connection('pgsql')->table('empleado_tipo_planilla')
                    ->where('id', $existing->id)
                    ->update(['fecha_inicio' => $fechaInicio->toDateString(), 'fecha_fin' => $fechaFinPrueba->toDateString(), 'updated_at' => now()]);
            } else {
                DB::connection('pgsql')->table('empleado_tipo_planilla')->insert([
                    'empleado_id'      => $empleadoId,
                    'tipo_planilla_id' => $honId,
                    'fecha_inicio'     => $fechaInicio->toDateString(),
                    'fecha_fin'        => $fechaFinPrueba->toDateString(),
                    'created_at'       => now(),
                    'updated_at'       => now(),
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('IngresoPersonal: error asignando honorarios en prueba', ['empleado_id' => $empleadoId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Al aprobar período de prueba: cierra honorarios y reabre salarios desde el día siguiente.
     */
    private function transicionarASalarios(int $empleadoId, \Carbon\Carbon $fechaFinPrueba): void
    {
        try {
            $salId = DB::connection('pgsql')->table('tipo_planilla')->where('slug', 'salarios')->value('id');
            $honId = DB::connection('pgsql')->table('tipo_planilla')->where('slug', 'honorarios')->value('id');

            if (!$salId || !$honId) return;

            $fechaInicioSalarios = $fechaFinPrueba->copy()->addDay()->toDateString();

            // Cerrar honorarios con la fecha fin real de la prueba (salvo ajuste manual de RRHH)
            DB::connection('pgsql')->table('empleado_tipo_planilla')
                ->where('empleado_id', $empleadoId)
                ->where('tipo_planilla_id', $honId)
                ->when($this->etpTieneManual(), fn ($w) => $w->where(fn ($q) => $q->whereNull('manual')->orWhere('manual', false)))
                ->update(['fecha_fin' => $fechaFinPrueba->toDateString(), 'updated_at' => now()]);

            // Reabrir o crear salarios desde el día siguiente al fin de prueba
            $existing = DB::connection('pgsql')->table('empleado_tipo_planilla')
                ->where('empleado_id', $empleadoId)
                ->where('tipo_planilla_id', $salId)
                ->first();

            if ($existing && !empty($existing->manual)) {
                // Ajuste manual de RRHH: no se toca
            } elseif ($existing) {
                DB::connection('pgsql')->table('empleado_tipo_planilla')
                    ->where('id', $existing->id)
                    ->update(['fecha_inicio' => $fechaInicioSalarios, 'fecha_fin' => null, 'updated_at' => now()]);
            } else {
                DB::connection('pgsql')->table('empleado_tipo_planilla')->insert([
                    'empleado_id'      => $empleadoId,
                    'tipo_planilla_id' => $salId,
                    'fecha_inicio'     => $fechaInicioSalarios,
                    'fecha_fin'        => null,
                    'created_at'       => now(),
                    'updated_at'       => now(),
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('IngresoPersonal: error transicionando a salarios', ['empleado_id' => $empleadoId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Inicio del contrato indefinido: día siguiente al fin del período de prueba
     * (el último día de honorarios es el fin de la prueba).
     */
    private function inicioContratoIndefinido(IngresoPersonal $ingreso): \Carbon\Carbon
    {
        $fin = $ingreso->periodoPrueba?->fecha_fin_estimada
            ?? DB::connection('rrhh')->table('periodos_prueba')->where('empleado_id', $ingreso->empleado_id)
                ->orderByDesc('fecha_inicio')->orderByDesc('id')->value('fecha_fin_estimada');
        return $fin ? \Carbon\Carbon::parse($fin)->addDay()->startOfDay() : now()->addDay()->startOfDay();
    }

    /**
     * Genera automáticamente el contrato indefinido al aprobar el período de prueba.
     */
    private function autoGenerarContratoIndefinido(IngresoPersonal $ingreso): ?array
    {
        try {
            $tipo = TipoContrato::where('es_periodo_prueba', false)
                ->where('activo', true)
                ->whereNull('duracion_dias')
                ->first();

            if (!$tipo) return null;

            $plantilla = PlantillaContrato::where('tipo_contrato_id', $tipo->id)
                ->where('activo', true)
                ->orderBy('id')
                ->first();

            // El contrato indefinido inicia el día siguiente al último día de honorarios
            $fechaInicio = $this->inicioContratoIndefinido($ingreso)->toDateString();

            $contrato = ContratoEmpleado::create([
                'empleado_id'     => $ingreso->empleado_id,
                'empleado_nombre' => $ingreso->empleado_nombre,
                'ingreso_id'      => $ingreso->id,
                'tipo_contrato_id'=> $tipo->id,
                'plantilla_id'    => $plantilla?->id,
                'fecha_inicio'    => $fechaInicio,
                'fecha_fin'       => null,
                'estado'          => 'activo',
                'generado_por_id' => Auth::id(),
                'aud_usuario'     => Auth::user()->email,
            ]);

            $contrato->load('tipoContrato');

            return [
                'id'           => $contrato->id,
                'tipo'         => $contrato->tipoContrato?->nombre,
                'tiene_pdf'    => $plantilla !== null,
                'plantilla_id' => $plantilla?->id,
            ];
        } catch (\Throwable $e) {
            Log::warning('IngresoPersonal: error auto-generando contrato indefinido', ['error' => $e->getMessage(), 'ingreso_id' => $ingreso->id]);
            return null;
        }
    }
}
