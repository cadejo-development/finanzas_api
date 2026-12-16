<?php

namespace App\Http\Controllers\Api\RRHH;

use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * "Mi Equipo": seguimiento del jefe de unidad a su personal.
 * Quién está hoy y quién no, permisos y vacaciones por aprobar, incapacidades,
 * vacaciones solicitadas / próximas / pagadas y saldos. Sin montos de salario.
 */
class MiEquipoController extends RRHHBaseController
{
    /** GET /rrhh/mi-equipo */
    public function index(): JsonResponse
    {
        [$ids, $propioId, $lin] = $this->equipo();
        $linea = array_flip($lin ?? []);
        $hoy = now()->startOfDay();
        $h   = $hoy->toDateString();
        $rr  = DB::connection('rrhh');

        $emps = DB::connection('pgsql')->table('empleados as e')
            ->leftJoin('cargos as c', 'c.id', '=', 'e.cargo_id')
            ->leftJoin('sucursales as s', 's.id', '=', 'e.sucursal_id')
            ->whereIn('e.id', $ids ?: [0])->where('e.activo', true)
            ->get(['e.id', 'e.codigo', 'e.nombres', 'e.apellidos', 'e.fecha_ingreso', 'c.nombre as cargo', 's.nombre as sucursal'])
            ->keyBy('id');
        $ids = $emps->keys()->all();
        $nom = fn($id) => isset($emps[$id]) ? trim($emps[$id]->nombres . ' ' . $emps[$id]->apellidos) : '—';

        // Ausencias de hoy
        $vacHoy = $rr->table('vacaciones')->whereIn('empleado_id', $ids ?: [0])->whereIn('estado', ['aprobado', 'aprobada'])
            ->where('fecha_inicio', '<=', $h)->where('fecha_fin', '>=', $h)->pluck('fecha_fin', 'empleado_id');
        $incHoy = $rr->table('incapacidades')->whereIn('empleado_id', $ids ?: [0])
            ->where('fecha_inicio', '<=', $h)->where('fecha_fin', '>=', $h)->pluck('fecha_fin', 'empleado_id');
        $perHoy = $rr->table('permisos')->whereIn('empleado_id', $ids ?: [0])->whereIn('estado', ['aprobado', 'aprobada'])
            ->where('fecha', $h)->pluck('fecha', 'empleado_id');
        $ausHoy = $rr->table('ausencias_injustificadas')->whereIn('empleado_id', $ids ?: [0])->where('fecha', $h)->pluck('fecha', 'empleado_id');

        // Saldos de vacaciones (año actual o último)
        $saldos = $rr->table('saldos_vacaciones')->whereIn('empleado_id', $ids ?: [0])
            ->orderByDesc('anio')->get(['empleado_id', 'dias_disponibles', 'dias_usados', 'dias_acumulados'])->unique('empleado_id')->keyBy('empleado_id');

        $periodosVac = \App\Models\RRHH\Vacacion::usadosPeriodoVigente($ids);
        $equipo = collect($ids)->map(function ($id) use ($emps, $vacHoy, $incHoy, $perHoy, $ausHoy, $saldos, $hoy, $linea, $periodosVac) {
            $e = $emps[$id];
            [$estado, $hasta] = match (true) {
                isset($incHoy[$id]) => ['Incapacidad', $incHoy[$id]],
                isset($vacHoy[$id]) => ['Vacaciones', $vacHoy[$id]],
                isset($perHoy[$id]) => ['Permiso', null],
                isset($ausHoy[$id]) => ['Ausente', null],
                default             => ['Disponible', null],
            };
            $aniv = null; $anios = null;
            if ($e->fecha_ingreso) {
                $fi = Carbon::parse($e->fecha_ingreso);
                $aniv = $fi->copy()->year($hoy->year);
                if ($aniv->lt($hoy)) $aniv->addYear();
                $anios = $aniv->year - $fi->year;
            }
            return [
                'id' => $id, 'codigo' => $e->codigo, 'nombre' => trim($e->nombres . ' ' . $e->apellidos),
                'cargo' => $e->cargo, 'sucursal' => $e->sucursal, 'fecha_ingreso' => $e->fecha_ingreso,
                'estado_hoy' => $estado, 'hasta' => $hasta, 'directo' => isset($linea[$id]),
                'proximo_derecho_vacacion' => $aniv?->toDateString(), 'anios_que_cumple' => $anios,
                'saldo_vacaciones' => isset($saldos[$id]) ? max(0.0, (float) $saldos[$id]->dias_disponibles + (float) ($saldos[$id]->dias_acumulados ?? 0) - (float) ($periodosVac[$id]['usados'] ?? 0) - (float) ($periodosVac[$id]['programados'] ?? 0)) : null,
            ];
        })->sortBy('nombre')->values();

        // Por aprobar
        $lineaIds = array_keys($linea);
        $scope = function ($q) use ($lineaIds, $propioId) {
            $q->whereIn('empleado_id', $lineaIds ?: [0]);
            if ($propioId) $q->orWhere('jefe_id', $propioId);
        };
        $permisos = $rr->table('permisos as p')->leftJoin('tipos_permiso as t', 't.id', '=', 'p.tipo_permiso_id')
            ->where($scope)->where('p.estado', 'pendiente')->orderBy('p.fecha')
            ->get(['p.id', 'p.empleado_id', 'p.fecha', 'p.dias', 'p.horas_solicitadas', 'p.es_dia_completo', 'p.motivo', 't.nombre as tipo', 'p.created_at']);
        $vacPend = $rr->table('vacaciones')->where($scope)->where('estado', 'pendiente')->orderBy('fecha_inicio')
            ->get(['id', 'empleado_id', 'fecha_inicio', 'fecha_fin', 'dias', 'created_at']);

        // Evaluaciones de período de prueba por informar (se habilitan 5 días antes del fin; vencidas se resaltan)
        $evalPrueba = $rr->table('periodos_prueba')->whereIn('empleado_id', $ids ?: [0])->where('estado', 'en_prueba')
            ->whereNotNull('fecha_fin_estimada')->where('fecha_fin_estimada', '<=', $hoy->copy()->addDays(5)->toDateString())
            ->orderBy('fecha_fin_estimada')
            ->get()
            ->map(function ($p) use ($hoy) {
                unset($p->respuestas_evaluacion, $p->jefe_respuestas);
                $p->evaluada_jefe = !empty($p->jefe_recomendacion ?? null);
                $fin = Carbon::parse($p->fecha_fin_estimada)->startOfDay();
                $p->dias_para_vencer = (int) $hoy->copy()->startOfDay()->diffInDays($fin, false);
                $p->vencida = $p->dias_para_vencer < 0;
                return $p;
            });

        // Incapacidades vigentes y de los últimos 60 días
        $inc = $rr->table('incapacidades as i')->leftJoin('tipos_incapacidad as t', 't.id', '=', 'i.tipo_incapacidad_id')
            ->whereIn('i.empleado_id', $ids ?: [0])->where('i.fecha_fin', '>=', $hoy->copy()->subDays(60)->toDateString())
            ->orderByDesc('i.fecha_inicio')
            ->get(['i.empleado_id', 'i.fecha_inicio', 'i.fecha_fin', 'i.dias', 't.nombre as tipo', 'i.tipo_institucion']);

        // Vacaciones aprobadas próximas / en curso
        $vacProx = $rr->table('vacaciones')->whereIn('empleado_id', $ids ?: [0])->whereIn('estado', ['aprobado', 'aprobada'])
            ->where('fecha_fin', '>=', $h)->orderBy('fecha_inicio')->limit(30)
            ->get(['empleado_id', 'fecha_inicio', 'fecha_fin', 'dias']);

        // Vacaciones pagadas en planilla (año en curso, sin montos)
        $pagadas = $rr->table('planilla_lineas as l')->join('planillas as p', 'p.id', '=', 'l.planilla_id')
            ->whereIn('l.empleado_id', $ids ?: [0])->where('l.estado', 'activo')->where('l.vacaciones', '>', 0)
            ->where('p.anio', $hoy->year)
            ->orderByDesc('p.mes')->orderByDesc('p.quincena')
            ->get(['l.empleado_id', 'p.anio', 'p.mes', 'p.quincena', 'p.estado']);

        $conNombre = fn($rows) => $rows->map(fn($r) => (array) $r + ['nombre' => $nom($r->empleado_id), 'codigo' => $emps[$r->empleado_id]->codigo ?? null])->values();

        return response()->json(['success' => true, 'data' => [
            'resumen' => [
                'personal'    => count($ids),
                'linea_directa' => $equipo->where('directo', true)->count(),
                'disponibles' => $equipo->where('estado_hoy', 'Disponible')->count(),
                'fuera_hoy'   => $equipo->where('estado_hoy', '!=', 'Disponible')->count(),
                'por_aprobar' => $permisos->count() + $vacPend->count(),
                'evaluaciones_prueba' => $evalPrueba->where('evaluada_jefe', false)->count(),
                'evaluaciones_vencidas' => $evalPrueba->where('evaluada_jefe', false)->where('vencida', true)->count(),
                'incapacitados_hoy' => $equipo->where('estado_hoy', 'Incapacidad')->count(),
                'vacaciones_hoy'    => $equipo->where('estado_hoy', 'Vacaciones')->count(),
            ],
            'equipo'               => $equipo,
            'permisos_pendientes'  => $conNombre($permisos),
            'vacaciones_pendientes'=> $conNombre($vacPend),
            'evaluaciones_prueba'  => $conNombre($evalPrueba),
            'incapacidades'        => $conNombre($inc),
            'vacaciones_proximas'  => $conNombre($vacProx),
            'vacaciones_pagadas'   => $conNombre($pagadas),
        ]]);
    }
    /** Equipo visible del usuario: [ids, propioId, lineaDirectaIds] */
    private function equipo(): array
    {
        $propioId = null;
        try { $propioId = $this->getJefeEmpleado()->id; } catch (\Throwable) {}

        // El equipo se arma con el organigrama, sin importar el rol (un admin de RRHH que
        // también es jefe ve SU unidad, no toda la empresa). Toda el área se ve;
        // solo la línea directa se resuelve.
        $area  = $propioId ? $this->areaPorJerarquia((int) $propioId) : null;
        $lin   = $propioId ? $this->lineaPorJerarquia((int) $propioId) : null;
        if ($area === null) {
            // No es jefe de ninguna unidad: jefaturas por sucursal (no aplica a RRHH, que ve todo en sus módulos)
            $esRrhh = $this->esAdminRrhh() || $this->esAnalistaRrhh();
            $area = $esRrhh ? [] : $this->getSubordinadosIds();
            $lin  = $esRrhh ? [] : $this->getLineaDirectaIds();
        }
        $ids = array_values(array_diff(array_unique(array_merge($area, $lin ?? [])), [$propioId]));
        return [$ids, $propioId, $lin];
    }

    /**
     * POST /rrhh/mi-equipo/evaluacion-prueba/{periodoId}
     * El gerente / jefe llena la evaluación de período de prueba (desde 5 días antes del fin).
     * RRHH luego realiza (o no) la contratación definitiva.
     */
    public function evaluarPrueba(Request $request, int $periodoId): JsonResponse
    {
        $v = $request->validate([
            'respuestas'    => 'required|array',
            'recomendacion' => 'required|in:contratar,no_contratar',
            'comentarios'   => 'nullable|string|max:2000',
        ]);
        $rr = DB::connection('rrhh');
        $p  = $rr->table('periodos_prueba')->where('id', $periodoId)->first();
        abort_if(!$p, 404, 'Período de prueba no encontrado.');

        [$ids] = $this->equipo();
        abort_unless(in_array((int) $p->empleado_id, array_map('intval', $ids), true), 403, 'Esta persona no es de tu equipo.');
        abort_unless($p->estado === 'en_prueba', 422, 'El período de prueba ya fue resuelto por RRHH.');
        $desde = Carbon::parse($p->fecha_fin_estimada)->startOfDay()->subDays(5);
        abort_if(now()->startOfDay()->lt($desde), 422, 'La evaluación se habilita 5 días antes de que venza la prueba (desde el ' . $desde->format('d/m/Y') . ').');

        $criterios = $rr->table('periodos_prueba_criterios')->where('activo', true)->pluck('id')->map(fn($i) => (int) $i)->all();
        $resp = [];
        foreach ($criterios as $cid) {
            abort_unless(array_key_exists($cid, $v['respuestas']) || array_key_exists((string) $cid, $v['respuestas']), 422, 'Responde todas las preguntas de la evaluación.');
            $resp[$cid] = (bool) ($v['respuestas'][$cid] ?? $v['respuestas'][(string) $cid]);
        }
        $puntaje = $criterios ? round(count(array_filter($resp)) / count($criterios) * 10, 1) : 0;
        abort_if($v['recomendacion'] === 'contratar' && $puntaje < 7, 422, "Para recomendar la contratación el puntaje debe ser 7 o mayor (actual: $puntaje/10).");

        $u = auth()->user();
        $rr->table('periodos_prueba')->where('id', $periodoId)->update([
            'jefe_recomendacion'   => $v['recomendacion'],
            'jefe_respuestas'      => json_encode($resp),
            'jefe_puntaje'         => $puntaje,
            'jefe_comentarios'     => $v['comentarios'] ?? null,
            'jefe_evaluado_por_id' => $u?->id,
            'jefe_evaluado_por'    => $u?->name ?? $u?->email,
            'jefe_evaluado_en'     => now(),
            'updated_at'           => now(),
        ]);

        return response()->json(['success' => true, 'puntaje' => $puntaje,
            'message' => 'Evaluación enviada a RRHH. RRHH realizará la contratación definitiva.']);
    }
}
