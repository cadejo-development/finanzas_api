<?php

namespace App\Http\Controllers\Api\RRHH;

use App\Models\RRHH\Permiso;
use App\Models\RRHH\SaldoCadejo;
use App\Models\RRHH\TipoPermiso;
use App\Services\RRHH\SaldoCadejoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class PermisosController extends RRHHBaseController
{
    use \App\Http\Controllers\Api\RRHH\Traits\RRHHCapturesExceptions;

    /** Permisos personales (con goce), sin goce y Días Cadejo: los aprueba SOLO el jefe inmediato. */
    private const CAT_JEFE_INMEDIATO = ['personal', 'sin_goce', 'cadejo'];

    /** ¿Puede el usuario actual aprobar/rechazar este permiso de jefe inmediato? */
    private function esJefeInmediatoDe(Permiso $permiso): bool
    {
        $miId = null;
        try { $miId = $this->getJefeEmpleado()->id; } catch (\Throwable) {}
        $jefeId = $this->getJefeDepartamento((int) $permiso->empleado_id) ?? ($permiso->jefe_id ? (int) $permiso->jefe_id : null);
        if ($miId && $jefeId && (int) $jefeId === (int) $miId) return true;
        // Sin jefe identificado, o jefe sin usuario en el portal: lo resuelve RRHH para que no quede trabado
        if (($this->esAdminRrhh() || $this->esAnalistaRrhh())) {
            if (!$jefeId) return true;
            return !\Illuminate\Support\Facades\DB::connection('pgsql')->table('empleados as e')
                ->join('users as u', 'u.id', '=', 'e.user_id')
                ->where('e.id', $jefeId)->where('e.activo', true)->whereNotNull('u.email')->exists();
        }
        return false;
    }

    /**
     * Lista permisos del equipo del jefe.
     * GET /api/rrhh/permisos
     */
    public function index(): JsonResponse
    {
        $subordinadosIds = $this->getSubordinadosIds();
        // Persona inactiva buscada por su código: también se muestra su historial
        $subordinadosIds = array_values(array_unique(array_merge($subordinadosIds, $this->inactivoPorCodigo())));

        $permisos = Permiso::with('tipoPermiso')
            ->whereIn('empleado_id', $subordinadosIds)
            ->orderByDesc('id')
            ->get();

        $data = $this->enrichWithEmpleadoData($permisos->toArray());

        return response()->json(['success' => true, 'data' => $data]);
    }

    /**
     * Crea un nuevo permiso.
     * POST /api/rrhh/permisos
     */
    public function store(Request $request): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request) {
            $jefe = $this->getJefeEmpleado();

            $validated = $request->validate([
                'empleado_id'       => 'required|integer',
                'tipo_permiso_id'   => 'required|exists:rrhh.tipos_permiso,id',
                'fecha'             => 'required|date',
                'es_dia_completo'   => 'boolean',
                'hora_inicio'       => 'nullable|date_format:H:i|required_if:es_dia_completo,false',
                'hora_fin'          => 'nullable|date_format:H:i|required_if:es_dia_completo,false|after:hora_inicio',
                'dias'              => 'nullable|numeric|min:0.5|required_if:es_dia_completo,true',
                'motivo'            => 'nullable|string|max:500',
                'observaciones_jefe'=> 'nullable|string|max:500',
            ]);

            if (!$this->puedeGestionar($validated['empleado_id'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'El empleado no pertenece a tu equipo.',
                ], 403);
            }

            // Calcular horas si es parcial
            if (!($validated['es_dia_completo'] ?? true)) {
                $inicio = \Carbon\Carbon::createFromFormat('H:i', $validated['hora_inicio']);
                $fin    = \Carbon\Carbon::createFromFormat('H:i', $validated['hora_fin']);
                $validated['horas_solicitadas'] = round($inicio->floatDiffInHours($fin), 2);
                $validated['dias'] = null;
            } else {
                $validated['hora_inicio'] = null;
                $validated['hora_fin']    = null;
                $validated['horas_solicitadas'] = null;
            }

            // getAprobadorPara() resuelve correctamente la jerarquía:
            //   - Jefatura creando para subordinado → jefe_id = jefatura (auto-aprobador)
            //   - Empleado/jefe creando propio permiso → jefe_id = jefe del departamento/padre
            $aprobadorId = $this->getAprobadorPara($validated['empleado_id']) ?? $jefe->id;

            // Personal / sin goce / Cadejo: el aprobador es siempre el jefe inmediato del colaborador.
            // Si lo registra otra persona (RRHH, Operaciones, un jefe de más arriba) queda pendiente para él.
            $tipoSel = TipoPermiso::find($validated['tipo_permiso_id']);
            $soloJefeInmediato = in_array($tipoSel?->categoria, self::CAT_JEFE_INMEDIATO, true);
            $jefeInmediatoId = $soloJefeInmediato ? $this->getJefeDepartamento((int) $validated['empleado_id']) : null;
            if ($jefeInmediatoId) $aprobadorId = $jefeInmediatoId;

            // estadoParaEmpleado() determina el estado inicial según quién crea y para quién:
            //   - Jefatura para subordinado → 'aprobado' (el jefe es el aprobador)
            //   - Empleado para sí mismo    → 'pendiente' (espera al jefe)
            //   - Jefe para sí mismo        → 'pendiente' (espera al jefe padre)
            //   - rrhh_admin / analista     → 'aprobado' (autoridad máxima)
            $estadoInicial = $this->estadoParaEmpleado($validated['empleado_id'], $aprobadorId);
            if ($soloJefeInmediato) {
                $esPropio = $this->esEmpleadoPropio((int) $validated['empleado_id']);
                $estadoInicial = (!$esPropio && $jefeInmediatoId && (int) $jefeInmediatoId === (int) $jefe->id) ? 'aprobado' : 'pendiente';
            }

            $permiso = Permiso::create(array_merge($validated, [
                'jefe_id'     => $aprobadorId,
                'estado'      => $estadoInicial,
                'aud_usuario' => Auth::user()->email,
            ]));

            $permiso->load('tipoPermiso');

            // Días Cadejo auto-aprobados: descontar saldo inmediatamente
            if ($estadoInicial === 'aprobado' && $permiso->tipoPermiso?->categoria === 'cadejo') {
                $dias = (float) ($validated['dias'] ?? 1);
                $anio = (int) \Carbon\Carbon::parse($validated['fecha'])->year;
                SaldoCadejoService::descontar($validated['empleado_id'], $dias, $anio);
            }

            $tipoLabel = $permiso->tipoPermiso?->nombre ?? 'Permiso';
            $detallesPermiso = array_filter([
                'Tipo'   => $tipoLabel,
                'Fecha'  => $validated['fecha'],
                'Días'   => isset($validated['dias']) ? $validated['dias'] . ' día(s)' : null,
                'Horas'  => isset($validated['horas_solicitadas']) ? $validated['horas_solicitadas'] . ' hora(s)' : null,
                'Motivo' => $validated['motivo'] ?? null,
            ]);

            // Notificar al supervisor cuando el empleado registra su propia solicitud
            if ($this->debeNotificar($validated['empleado_id']) || ($soloJefeInmediato && $estadoInicial === 'pendiente')) {
                $this->notificarSolicitud(
                    $validated['empleado_id'],
                    $tipoLabel,
                    $detallesPermiso,
                    'permisos',
                    $permiso->id,
                    'permiso',
                );
            }

            // Aprobado de una vez por el jefe inmediato → aviso a RRHH
            if ($soloJefeInmediato && $estadoInicial === 'aprobado') {
                \App\Services\RRHH\PermisoNotificador::aprobadoARrhh($permiso, Auth::user()->name ?? Auth::user()->email);
            }

            $arr = $this->enrichWithEmpleadoData([$permiso->toArray()]);

            // Siempre notificar a gerenciaops cuando se registra un día cadejo en restaurante
            if (
                $permiso->tipoPermiso?->categoria === 'cadejo'
                && $this->esEmpleadoDeRestaurante($validated['empleado_id'])
            ) {
                $this->notificarGerenciaOps(
                    tipo:           'Día Cadejo',
                    empleadoNombre: $arr[0]['empleado_nombre'] ?? "Empleado #{$validated['empleado_id']}",
                    detalles:       $detallesPermiso,
                    rutaFrontend:   'permisos',
                );
            }

            return response()->json(['success' => true, 'data' => $arr[0]], 201);
        });
    }

    /**
     * GET /api/rrhh/permisos/{id}
     */
    public function show(int $id): JsonResponse
    {
        $permiso = Permiso::with('tipoPermiso')->findOrFail($id);
        $arr = $this->enrichWithEmpleadoData([$permiso->toArray()]);

        return response()->json(['success' => true, 'data' => $arr[0]]);
    }

    /**
     * PUT /api/rrhh/permisos/{id}
     */
    public function update(Request $request, int $id): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request, $id) {
            $permiso = Permiso::with('tipoPermiso')->findOrFail($id);
            $estadoAnterior = $permiso->estado;

            $validated = $request->validate([
                'tipo_permiso_id'    => 'sometimes|exists:rrhh.tipos_permiso,id',
                'fecha'              => 'sometimes|date',
                'es_dia_completo'    => 'sometimes|boolean',
                'hora_inicio'        => 'nullable|date_format:H:i',
                'hora_fin'           => 'nullable|date_format:H:i|after:hora_inicio',
                'dias'               => 'nullable|numeric|min:0.5',
                'motivo'             => 'nullable|string|max:500',
                'estado'             => 'sometimes|in:pendiente,aprobado,rechazado',
                'observaciones_jefe' => 'nullable|string|max:500',
            ]);

            // Recalcular horas si cambia a parcial
            if (isset($validated['es_dia_completo']) && !$validated['es_dia_completo']) {
                $inicio = $validated['hora_inicio'] ?? $permiso->hora_inicio;
                $fin    = $validated['hora_fin']    ?? $permiso->hora_fin;
                if ($inicio && $fin) {
                    $validated['horas_solicitadas'] = round(
                        \Carbon\Carbon::createFromFormat('H:i', $inicio)
                            ->floatDiffInHours(\Carbon\Carbon::createFromFormat('H:i', $fin)),
                        2
                    );
                    $validated['dias'] = null;
                }
            }

            if (isset($validated['estado']) && $validated['estado'] !== $permiso->estado && $this->esEmpleadoPropio($permiso->empleado_id)) {
                return response()->json(['success' => false, 'message' => 'No puedes aprobar ni rechazar tu propia solicitud; le corresponde a tu jefe.'], 403);
            }
            if (isset($validated['estado']) && $validated['estado'] !== $permiso->estado
                && in_array($permiso->tipoPermiso?->categoria, self::CAT_JEFE_INMEDIATO, true)
                && !$this->esJefeInmediatoDe($permiso)) {
                return response()->json(['success' => false, 'message' => 'Este permiso lo aprueba o rechaza únicamente el jefe inmediato del colaborador.'], 403);
            }
            if (isset($validated['estado']) && $validated['estado'] !== $permiso->estado && !$this->puedeResolver((int) $permiso->empleado_id, $permiso->jefe_id ? (int) $permiso->jefe_id : null)) {
                return response()->json(['success' => false, 'message' => 'Esta solicitud la resuelve el jefe directo del colaborador. Puedes verla, pero no aprobarla ni rechazarla.'], 403);
            }
            $extra = ['aud_usuario' => Auth::user()->email];
            if (isset($validated['estado']) && in_array($validated['estado'], ['aprobado', 'rechazado'])) {
                $user = Auth::user();
                $extra['aprobado_por'] = $user->name ?? explode('@', $user->email)[0];
                $extra['aprobado_at']  = now();
            }
            $permiso->update(array_merge($validated, $extra));
            $permiso->load('tipoPermiso');

            // Días Cadejo: sincronizar saldo al cambiar estado
            if ($permiso->tipoPermiso?->categoria === 'cadejo' && isset($validated['estado'])) {
                $nuevoEstado = $validated['estado'];
                $dias = (float) ($permiso->dias ?? 1);
                $anio = (int) \Carbon\Carbon::parse($permiso->fecha)->year;
                if ($nuevoEstado === 'aprobado' && $estadoAnterior !== 'aprobado') {
                    SaldoCadejoService::descontar($permiso->empleado_id, $dias, $anio);
                } elseif ($nuevoEstado === 'rechazado' && $estadoAnterior === 'aprobado') {
                    SaldoCadejoService::devolver($permiso->empleado_id, $dias, $anio);
                }
            }

            // Aprobado por el jefe inmediato → aviso a RRHH
            if (($validated['estado'] ?? null) === 'aprobado' && $estadoAnterior !== 'aprobado'
                && in_array($permiso->tipoPermiso?->categoria, self::CAT_JEFE_INMEDIATO, true)) {
                \App\Services\RRHH\PermisoNotificador::aprobadoARrhh($permiso, Auth::user()->name ?? Auth::user()->email);
            }

            $arr = $this->enrichWithEmpleadoData([$permiso->toArray()]);
            return response()->json(['success' => true, 'data' => $arr[0]]);
        });
    }

    /**
     * DELETE /api/rrhh/permisos/{id}
     */
    public function destroy(int $id): JsonResponse
    {
        return $this->captureAndRespond(request(), function () use ($id) {
            Permiso::findOrFail($id)->delete();
            return response()->json(['success' => true, 'message' => 'Permiso eliminado.']);
        });
    }

    /**
     * Saldo de permisos personales del equipo para el año actual.
     * GET /api/rrhh/permisos/saldos
     */
    public function saldos(): JsonResponse
    {
        $subordinadosIds = $this->getSubordinadosIds();
        $anio = now()->year;

        // Tipo permiso personal
        $tipoPersonal = TipoPermiso::where('codigo', 'PERSONAL')->first();

        $saldos = collect($subordinadosIds)->map(function ($empId) use ($anio, $tipoPersonal) {
            $diasUsados = Permiso::where('empleado_id', $empId)
                ->where('tipo_permiso_id', $tipoPersonal?->id)
                ->whereYear('fecha', $anio)
                ->whereIn('estado', ['pendiente', 'aprobado'])
                ->sum('dias');

            $horasUsadas = Permiso::where('empleado_id', $empId)
                ->where('tipo_permiso_id', $tipoPersonal?->id)
                ->whereYear('fecha', $anio)
                ->whereIn('estado', ['pendiente', 'aprobado'])
                ->sum('horas_solicitadas');

            return [
                'empleado_id'  => $empId,
                'anio'         => $anio,
                'max_dias'     => $tipoPersonal?->max_dias ?? 5,
                'dias_usados'  => (float) $diasUsados,
                'horas_usadas' => (float) $horasUsadas,
            ];
        });

        $data = $this->enrichWithEmpleadoData($saldos->all());

        return response()->json(['success' => true, 'data' => $data]);
    }

    /**
     * Saldo Cadejo del equipo para el año actual.
     * GET /api/rrhh/permisos/saldos-cadejo
     */
    public function saldosCadejo(): JsonResponse
    {
        $subordinadosIds = $this->getSubordinadosIds();
        $anio = now()->year;

        $saldos = SaldoCadejo::where('anio', $anio)
            ->whereIn('empleado_id', $subordinadosIds)
            ->get()
            ->map(fn($s) => array_merge($s->toArray(), [
                'dias_restantes' => $s->dias_restantes,
            ]))
            ->all();

        $data = $this->enrichWithEmpleadoData($saldos);

        return response()->json(['success' => true, 'data' => $data]);
    }
}
