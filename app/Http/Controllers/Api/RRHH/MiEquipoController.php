<?php

namespace App\Http\Controllers\Api\RRHH;

use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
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
        $ids   = array_values(array_diff(array_unique(array_merge($area, $lin ?? [])), [$propioId]));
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
            ->orderByDesc('anio')->get(['empleado_id', 'dias_disponibles', 'dias_usados'])->unique('empleado_id')->keyBy('empleado_id');

        $equipo = collect($ids)->map(function ($id) use ($emps, $vacHoy, $incHoy, $perHoy, $ausHoy, $saldos, $hoy, $linea) {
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
                'saldo_vacaciones' => isset($saldos[$id]) ? (float) $saldos[$id]->dias_disponibles : null,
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
            ->get(['id', 'empleado_id', 'fecha_inicio', 'fecha_fin_estimada'])
            ->map(function ($p) use ($hoy) {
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
                'evaluaciones_prueba' => $evalPrueba->count(),
                'evaluaciones_vencidas' => $evalPrueba->where('vencida', true)->count(),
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
}
