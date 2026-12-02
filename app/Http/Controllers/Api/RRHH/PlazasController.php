<?php

namespace App\Http\Controllers\Api\RRHH;

use App\Http\Controllers\Controller;
use App\Models\RRHH\Plaza;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PlazasController extends Controller
{
    use \App\Http\Controllers\Api\RRHH\Traits\RRHHCapturesExceptions;

    public function index(Request $request)
    {
        $q = Plaza::with(['cargo:id,nombre,codigo', 'departamento:id,nombre', 'empleado:id,nombres,apellidos,plaza_id'])
                  ->withExists(['empleado as ocupada' => fn($q) => $q->where('activo', true)]);

        if ($request->has('departamento_id') && $request->departamento_id !== '') {
            $val = $request->departamento_id;
            if ($val === 'NULL' || $val === 'null') {
                $q->whereNull('departamento_id');
            } else {
                $q->where('departamento_id', $val);
            }
        }
        if ($request->filled('cargo_id')) {
            $q->where('cargo_id', $request->cargo_id);
        }
        if ($request->has('activo') && $request->activo !== '') {
            $q->where('activo', filter_var($request->activo, FILTER_VALIDATE_BOOLEAN));
        }
        if ($request->filled('search')) {
            $search = '%' . $request->search . '%';
            $q->whereHas('cargo', fn($c) => $c->where('nombre', 'ilike', $search))
              ->orWhere('codigo', 'ilike', $search);
        }

        $plazas = $q->orderBy('departamento_id')->orderBy('id')->get();

        return response()->json($plazas);
    }

    public function disponiblesSucursal(Request $request)
    {
        $sucursalId      = (int) $request->query('sucursal_id', 0);
        $cargoExcluir    = (int) $request->query('cargo_id_excluir', 0);

        if (!$sucursalId) return response()->json([]);

        $rows = DB::connection('pgsql')->select("
            SELECT p.id AS plaza_id, p.codigo AS plaza_codigo, c.id AS cargo_id, c.nombre AS cargo_nombre
            FROM plazas p
            JOIN cargos c ON c.id = p.cargo_id
            JOIN departamentos d ON d.id = p.departamento_id
            LEFT JOIN empleados e ON e.plaza_id = p.id AND e.activo = true
            WHERE d.sucursal_id = ?
              AND p.activo = true
              AND e.id IS NULL
              AND c.id != ?
            ORDER BY c.nombre
        ", [$sucursalId, $cargoExcluir ?: 0]);

        return response()->json($rows);
    }

    public function exceso(Request $request)
    {
        $dptoId = $request->query('departamento_id');
        if (!$dptoId) return response()->json([]);

        $empleados = DB::connection('pgsql')->select("
            SELECT e.id, e.nombres, e.apellidos, e.cargo_id, e.departamento_id,
                   c.nombre as cargo_nombre, c.codigo as cargo_codigo
            FROM empleados e
            JOIN cargos c ON c.id = e.cargo_id
            WHERE e.activo = true
              AND e.departamento_id = ?
              AND (
                e.plaza_id IS NULL
                OR EXISTS (
                  SELECT 1 FROM plazas p
                  WHERE p.id = e.plaza_id AND p.departamento_id != e.departamento_id
                )
              )
            ORDER BY c.nombre, e.apellidos
        ", [$dptoId]);

        return response()->json($empleados);
    }

    public function vacantesParaAsignar(Request $request)
    {
        $cargoId = $request->query('cargo_id');
        $dptoId  = $request->query('departamento_id');
        if (!$cargoId || !$dptoId) return response()->json([]);

        $plazas = DB::connection('pgsql')->select("
            SELECT p.id, p.codigo
            FROM plazas p
            LEFT JOIN empleados e ON e.plaza_id = p.id AND e.activo = true
            WHERE p.cargo_id = ? AND p.departamento_id = ? AND p.activo = true AND e.id IS NULL
            ORDER BY p.codigo
        ", [$cargoId, $dptoId]);

        return response()->json($plazas);
    }

    public function asignarEmpleado(Request $request, int $id)
    {
        return $this->captureAndRespond($request, function () use ($request, $id) {
            $plaza = Plaza::findOrFail($id);

            if (!$plaza->activo) {
                return response()->json(['message' => 'La plaza no está activa.'], 422);
            }

            $ocupada = DB::connection('pgsql')
                ->selectOne("SELECT id FROM empleados WHERE plaza_id = ? AND activo = true LIMIT 1", [$id]);
            if ($ocupada) {
                return response()->json(['message' => 'La plaza ya está ocupada por otro empleado.'], 422);
            }

            $data = $request->validate(['empleado_id' => 'required|integer|exists:pgsql.empleados,id']);

            // Si el empleado tenía una plaza fantasma (sin código), eliminarla.
            $fantasma = DB::connection('pgsql')->selectOne(
                "SELECT p.id FROM plazas p
                 JOIN empleados e ON e.plaza_id = p.id
                 WHERE e.id = ? AND e.activo = true
                   AND p.activo = true
                   AND (p.codigo IS NULL OR p.codigo = '')",
                [$data['empleado_id']]
            );

            // Sincronizar cargo_id del empleado con el de la plaza (pueden diferir
            // en cargos homónimos como CRG0003/CRG0010 "Gerente de Sucursal").
            DB::connection('pgsql')->statement(
                "UPDATE empleados SET plaza_id = ?, cargo_id = ?, updated_at = NOW() WHERE id = ?",
                [$id, $plaza->cargo_id, $data['empleado_id']]
            );

            if ($fantasma) {
                DB::connection('pgsql')->statement(
                    "DELETE FROM plazas WHERE id = ?", [$fantasma->id]
                );
            }

            return response()->json(['ok' => true]);
        });
    }

    public function empleadosSinPlaza(int $id)
    {
        $plaza = Plaza::findOrFail($id);

        // Filtra por nombre de cargo (no cargo_id) para incluir empleados
        // con cargos homónimos (ej: CRG0003 y CRG0010 ambos "Gerente de Sucursal").
        $rows = DB::connection('pgsql')->select("
            SELECT e.id, e.codigo, e.nombres, e.apellidos
            FROM empleados e
            JOIN cargos c ON c.id = e.cargo_id
            WHERE e.activo = true
              AND c.nombre = (SELECT nombre FROM cargos WHERE id = ?)
              AND (e.plaza_id IS NULL
                   OR NOT EXISTS (
                       SELECT 1 FROM plazas p
                       WHERE p.id = e.plaza_id
                         AND p.activo = true
                         AND p.codigo IS NOT NULL
                         AND p.codigo <> ''
                   ))
            ORDER BY e.apellidos, e.nombres
        ", [$plaza->cargo_id]);

        return response()->json($rows);
    }

    public function liberarEmpleado(int $id)
    {
        return $this->captureAndRespond(request(), function () use ($id) {
            $emp = DB::connection('pgsql')
                ->selectOne("SELECT id FROM empleados WHERE plaza_id = ? AND activo = true LIMIT 1", [$id]);

            if (!$emp) {
                return response()->json(['message' => 'La plaza no tiene empleado activo asignado.'], 422);
            }

            $now = now();

            DB::connection('pgsql')->statement(
                "UPDATE empleados SET plaza_id = NULL, updated_at = ? WHERE id = ?",
                [$now, $emp->id]
            );

            try {
                DB::connection('rrhh')->statement(
                    "UPDATE empleados SET plaza_id = NULL, updated_at = ? WHERE id = ?",
                    [$now, $emp->id]
                );
            } catch (\Throwable) {}

            app(\App\Services\RRHH\PlazaHistorialService::class)->liberar($id, $now, 'traslado');

            return response()->json(['ok' => true]);
        });
    }

    public function store(Request $request)
    {
        return $this->captureAndRespond($request, function () use ($request) {
            $data = $request->validate([
                'cargo_id'        => 'required|exists:pgsql.cargos,id',
                'departamento_id' => 'nullable|exists:pgsql.departamentos,id',
                'codigo'          => 'nullable|string|max:30',
            ]);

            $data['activo']      = true;
            $data['aud_usuario'] = auth()->user()?->name ?? 'sistema';

            $plaza = Plaza::create($data);
            $plaza->load(['cargo:id,nombre,codigo', 'departamento:id,nombre']);

            return response()->json($plaza, 201);
        });
    }

    public function update(Request $request, int $id)
    {
        return $this->captureAndRespond($request, function () use ($request, $id) {
            $plaza = Plaza::findOrFail($id);

            $data = $request->validate([
                'cargo_id'        => 'required|exists:pgsql.cargos,id',
                'departamento_id' => 'nullable|exists:pgsql.departamentos,id',
                'codigo'          => 'nullable|string|max:30',
            ]);

            $data['aud_usuario'] = auth()->user()?->name ?? 'sistema';
            $plaza->update($data);
            $plaza->load(['cargo:id,nombre,codigo', 'departamento:id,nombre']);

            return response()->json($plaza);
        });
    }

    public function toggleActivo(int $id)
    {
        return $this->captureAndRespond(request(), function () use ($id) {
            $plaza = Plaza::findOrFail($id);

            if ($plaza->activo) {
                $ocupada = $plaza->empleado()->where('activo', true)->exists();
                if ($ocupada) {
                    $emp = $plaza->empleado()->where('activo', true)->first();
                    return response()->json([
                        'message' => "No se puede inactivar: la plaza está ocupada por {$emp->nombres} {$emp->apellidos}.",
                    ], 422);
                }
            }

            $plaza->update([
                'activo'      => !$plaza->activo,
                'aud_usuario' => auth()->user()?->name ?? 'sistema',
            ]);

            return response()->json($plaza);
        });
    }

    public function stats()
    {
        // Dos enfoques según tipo de departamento:
        // OPERACIONES (RESTAURANTE%): headcount por nombre de cargo vs plazas presupuestadas.
        //   Agrupa por cargo_nombre para tolerar IDs de cargo duplicados.
        //   Exceso = empleados en ese cargo > plazas de ese cargo.
        // ADMINISTRATIVO: plaza_id como fuente de verdad (igual que pantalla de admin).
        //   Vacante = plaza sin empleado vinculado; exceso = empleado sin plaza válida.
        $rows = DB::connection('pgsql')->select("
            WITH
            -- ═══ OPERACIONES: headcount vs plazas, agrupado por cargo nombre ═════════
            op_plazas AS (
                SELECT p.departamento_id AS dpto_id, cg.nombre AS cargo,
                       COUNT(*)::int AS num_plazas
                FROM plazas p
                JOIN cargos cg ON cg.id = p.cargo_id
                JOIN departamentos d ON d.id = p.departamento_id
                WHERE p.activo = true AND d.nombre ILIKE 'RESTAURANTE%'
                GROUP BY p.departamento_id, cg.nombre
            ),
            op_emps AS (
                SELECT e.departamento_id AS dpto_id, cg.nombre AS cargo,
                       COUNT(*)::int AS num_emps
                FROM empleados e
                JOIN cargos cg ON cg.id = e.cargo_id
                JOIN departamentos d ON d.id = e.departamento_id
                WHERE e.activo = true AND e.departamento_id IS NOT NULL
                  AND d.nombre ILIKE 'RESTAURANTE%'
                GROUP BY e.departamento_id, cg.nombre
            ),
            op_balance AS (
                SELECT COALESCE(p.dpto_id,  e.dpto_id)  AS dpto_id,
                       COALESCE(p.cargo,    e.cargo)    AS cargo,
                       COALESCE(p.num_plazas, 0)        AS num_plazas,
                       COALESCE(e.num_emps,   0)        AS num_emps
                FROM op_plazas p
                FULL OUTER JOIN op_emps e ON e.dpto_id = p.dpto_id AND e.cargo = p.cargo
            ),
            op_dept AS (
                SELECT dpto_id,
                       SUM(num_plazas)::int                           AS total,
                       SUM(LEAST(num_plazas, num_emps))::int          AS ocupadas,
                       SUM(GREATEST(0, num_plazas - num_emps))::int   AS vacantes,
                       SUM(GREATEST(0, num_emps   - num_plazas))::int AS exceso
                FROM op_balance GROUP BY dpto_id
            ),
            op_vac_cargo AS (
                SELECT dpto_id, cargo, GREATEST(0, num_plazas - num_emps)::int AS cantidad
                FROM op_balance WHERE num_plazas > num_emps
            ),
            op_exc_cargo AS (
                SELECT dpto_id, cargo, GREATEST(0, num_emps - num_plazas)::int AS cantidad
                FROM op_balance WHERE num_emps > num_plazas
            ),
            op_vac_agg AS (
                SELECT dpto_id,
                       json_agg(json_build_object('cargo', cargo, 'cantidad', cantidad)
                                ORDER BY cantidad DESC) AS cargos_vacantes_json
                FROM op_vac_cargo GROUP BY dpto_id
            ),
            op_exc_agg AS (
                SELECT dpto_id,
                       json_agg(json_build_object('cargo', cargo, 'cantidad', cantidad)
                                ORDER BY cantidad DESC) AS cargos_exceso_json
                FROM op_exc_cargo GROUP BY dpto_id
            ),

            -- ═══ ADMINISTRATIVO: plaza_id approach ════════════════════════════════════
            adm_plazas_estado AS (
                SELECT p.departamento_id AS dpto_id, cg.nombre AS cargo,
                       (e.id IS NOT NULL) AS ocupada
                FROM plazas p
                JOIN cargos cg ON cg.id = p.cargo_id
                JOIN departamentos d ON d.id = p.departamento_id
                LEFT JOIN empleados e ON e.plaza_id = p.id AND e.activo = true
                WHERE p.activo = true AND d.nombre NOT ILIKE 'RESTAURANTE%'
            ),
            adm_totals AS (
                SELECT dpto_id,
                       COUNT(*)::int                           AS total,
                       COUNT(*) FILTER (WHERE ocupada)::int   AS ocupadas,
                       COUNT(*) FILTER (WHERE NOT ocupada)::int AS vacantes
                FROM adm_plazas_estado GROUP BY dpto_id
            ),
            adm_vac_cargo AS (
                SELECT dpto_id, cargo, COUNT(*)::int AS cantidad
                FROM adm_plazas_estado WHERE NOT ocupada
                GROUP BY dpto_id, cargo
            ),
            adm_vac_agg AS (
                SELECT dpto_id,
                       json_agg(json_build_object('cargo', cargo, 'cantidad', cantidad)
                                ORDER BY cantidad DESC) AS cargos_vacantes_json
                FROM adm_vac_cargo GROUP BY dpto_id
            ),
            adm_exc_emp AS (
                SELECT e.departamento_id AS dpto_id, cg.nombre AS cargo
                FROM empleados e
                JOIN cargos cg ON cg.id = e.cargo_id
                JOIN departamentos d ON d.id = e.departamento_id
                WHERE e.activo = true AND e.departamento_id IS NOT NULL
                  AND d.nombre NOT ILIKE 'RESTAURANTE%'
                  AND (
                      e.plaza_id IS NULL
                      OR NOT EXISTS (
                          SELECT 1 FROM plazas p
                          WHERE p.id = e.plaza_id AND p.activo = true
                            AND p.departamento_id = e.departamento_id
                      )
                  )
            ),
            adm_exc_cargo AS (
                SELECT dpto_id, cargo, COUNT(*)::int AS cantidad
                FROM adm_exc_emp GROUP BY dpto_id, cargo
            ),
            adm_exc_agg AS (
                SELECT dpto_id, SUM(cantidad)::int AS exceso,
                       json_agg(json_build_object('cargo', cargo, 'cantidad', cantidad)
                                ORDER BY cantidad DESC) AS cargos_exceso_json
                FROM adm_exc_cargo GROUP BY dpto_id
            )

            -- ═══ RESULT ════════════════════════════════════════════════════════════════
            SELECT od.dpto_id, COALESCE(d.nombre, 'Sin departamento') AS departamento,
                   'operaciones' AS tipo,
                   od.total, od.ocupadas, od.vacantes, od.exceso,
                   COALESCE(ova.cargos_vacantes_json::text, '[]') AS cargos_vacantes_json,
                   COALESCE(oea.cargos_exceso_json::text,  '[]') AS cargos_exceso_json
            FROM op_dept od
            LEFT JOIN departamentos d  ON d.id = od.dpto_id
            LEFT JOIN op_vac_agg ova   ON ova.dpto_id = od.dpto_id
            LEFT JOIN op_exc_agg oea   ON oea.dpto_id = od.dpto_id

            UNION ALL

            SELECT at.dpto_id, COALESCE(d.nombre, 'Sin departamento') AS departamento,
                   'administrativo' AS tipo,
                   at.total, at.ocupadas, at.vacantes,
                   COALESCE(ae.exceso, 0) AS exceso,
                   COALESCE(ava.cargos_vacantes_json::text, '[]') AS cargos_vacantes_json,
                   COALESCE(ae.cargos_exceso_json::text,   '[]') AS cargos_exceso_json
            FROM adm_totals at
            LEFT JOIN departamentos d   ON d.id = at.dpto_id
            LEFT JOIN adm_vac_agg ava   ON ava.dpto_id = at.dpto_id
            LEFT JOIN adm_exc_agg ae    ON ae.dpto_id  = at.dpto_id

            UNION ALL

            -- ADM depts con exceso pero sin plazas propias
            SELECT ae.dpto_id, COALESCE(d.nombre, 'Sin departamento') AS departamento,
                   'administrativo' AS tipo,
                   0, 0, 0, ae.exceso, '[]', ae.cargos_exceso_json::text
            FROM adm_exc_agg ae
            LEFT JOIN departamentos d ON d.id = ae.dpto_id
            WHERE ae.dpto_id NOT IN (SELECT dpto_id FROM adm_totals)

            ORDER BY departamento
        ");

        $porDpto = collect($rows)->map(fn($r) => [
            'departamento_id' => $r->dpto_id,
            'departamento'    => $r->departamento,
            'tipo'            => $r->tipo,
            'total'           => $r->total,
            'ocupadas'        => $r->ocupadas,
            'vacantes'        => $r->vacantes,
            'exceso'          => $r->exceso,
            'pct'             => $r->total > 0 ? round($r->ocupadas / $r->total * 100, 1) : 0,
            'cargos_vacantes' => json_decode($r->cargos_vacantes_json ?? '[]', true) ?? [],
            'cargos_exceso'   => json_decode($r->cargos_exceso_json  ?? '[]', true) ?? [],
        ])->values();

        $total    = $porDpto->sum('total');
        $ocupadas = $porDpto->sum('ocupadas');
        $vacantes = $porDpto->sum('vacantes');
        $exceso   = $porDpto->sum('exceso');

        return response()->json([
            'resumen' => [
                'total'         => $total,
                'ocupadas'      => $ocupadas,
                'vacantes'      => $vacantes,
                'exceso'        => $exceso,
                'pct_cobertura' => $total > 0 ? round($ocupadas / $total * 100, 1) : 0,
            ],
            'por_departamento' => $porDpto,
        ]);
    }

    public function historial(int $id)
    {
        $plaza = Plaza::findOrFail($id);

        $historial = $plaza->historial()
            ->with('empleado:id,nombres,apellidos,codigo')
            ->orderBy('fecha_inicio', 'desc')
            ->get()
            ->map(fn($h) => [
                'id'             => $h->id,
                'empleado_id'    => $h->empleado_id,
                'empleado'       => $h->empleado
                    ? trim("{$h->empleado->nombres} {$h->empleado->apellidos}")
                    : '—',
                'codigo_emp'     => $h->empleado?->codigo,
                'motivo_entrada' => $h->motivo_entrada,
                'fecha_inicio'   => $h->fecha_inicio?->format('Y-m-d'),
                'fecha_fin'      => $h->fecha_fin?->format('Y-m-d'),
                'motivo_salida'  => $h->motivo_salida,
                'notas'          => $h->notas,
                // actual = sin fecha_fin Y la plaza efectivamente sigue con ese empleado
                'actual'         => is_null($h->fecha_fin) && $plaza->empleado_id == $h->empleado_id,
                // huerfano = sin fecha_fin pero ya no está en la plaza (dato incompleto)
                'sin_fecha_fin'  => is_null($h->fecha_fin) && $plaza->empleado_id != $h->empleado_id,
            ]);

        return response()->json([
            'plaza'    => [
                'id'     => $plaza->id,
                'codigo' => $plaza->codigo,
                'puesto' => $plaza->puesto,
            ],
            'historial' => $historial,
        ]);
    }

    public function destroy(int $id)
    {
        return $this->captureAndRespond(request(), function () use ($id) {
            $plaza = Plaza::findOrFail($id);

            if ($plaza->empleado()->exists()) {
                return response()->json([
                    'message' => 'No se puede eliminar: la plaza tiene un empleado asignado.',
                ], 422);
            }

            $plaza->delete();

            return response()->json(null, 204);
        });
    }
}
