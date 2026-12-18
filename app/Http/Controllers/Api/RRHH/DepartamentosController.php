<?php

namespace App\Http\Controllers\Api\RRHH;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Services\RRHH\SucursalUnidadService;

class DepartamentosController extends Controller
{
    use \App\Http\Controllers\Api\RRHH\Traits\RRHHCapturesExceptions;

    /**
     * Retorna el árbol de departamentos con jefe, empleados y sucursal.
     * GET /api/rrhh/admin/departamentos
     */
    public function index(): JsonResponse
    {
        $depts = DB::connection('pgsql')
            ->table('departamentos as d')
            ->leftJoin('sucursales as s', 'd.sucursal_id', '=', 's.id')
            ->where('d.activo', true)
            ->select('d.id', 'd.codigo', 'd.nombre', 'd.descripcion', 'd.parent_id',
                     'd.sucursal_id', 'd.jefe_empleado_id', 'd.activo',
                     's.nombre as sucursal_nombre')
            ->orderBy('d.nombre')
            ->get()
            ->toArray();

        // Jefes
        $jefeIds = collect($depts)->pluck('jefe_empleado_id')->filter()->unique()->values()->all();
        $jefes = [];
        if (!empty($jefeIds)) {
            $jefes = DB::connection('pgsql')
                ->table('empleados')
                ->whereIn('id', $jefeIds)
                ->where('activo', true)
                ->select('id', 'nombres', 'apellidos', 'codigo')
                ->get()->keyBy('id')->toArray();
        }

        // Conteo + preview de empleados por departamento
        $deptIds = collect($depts)->pluck('id')->all();
        $counts  = [];
        $preview = [];
        if (!empty($deptIds)) {
            // Mapear jefe_empleado_id por departamento para excluirlos de la lista de miembros
            $jefeByDept = collect($depts)->pluck('jefe_empleado_id', 'id')->filter()->all();

            $empRows = DB::connection('pgsql')
                ->table('empleados')
                ->whereIn('departamento_id', $deptIds)
                ->where('activo', true)
                ->select('id', 'nombres', 'apellidos', 'departamento_id')
                ->orderBy('apellidos')
                ->get();

            foreach ($empRows as $e) {
                $did = $e->departamento_id;
                // Excluir al jefe del conteo y preview
                if (($jefeByDept[$did] ?? null) == $e->id) continue;
                $counts[$did] = ($counts[$did] ?? 0) + 1;
                if (!isset($preview[$did])) $preview[$did] = [];
                if (count($preview[$did]) < 3) {
                    $preview[$did][] = [
                        'id'     => $e->id,
                        'nombre' => $e->apellidos . ', ' . $e->nombres,
                        'inicial' => mb_strtoupper(mb_substr($e->apellidos, 0, 1)),
                    ];
                }
            }
        }

        // Enriquecer con jefe, conteo y preview
        $depts = collect($depts)->map(function ($d) use ($jefes, $counts, $preview) {
            $d = (array) $d;
            $jefe = $d['jefe_empleado_id'] ? ($jefes[$d['jefe_empleado_id']] ?? null) : null;
            $d['jefe_nombre']   = $jefe
                ? trim(($jefe instanceof \stdClass ? $jefe->nombres : $jefe['nombres']) . ' '
                     . ($jefe instanceof \stdClass ? $jefe->apellidos : $jefe['apellidos']))
                : null;
            $d['jefe_codigo']   = $jefe
                ? ($jefe instanceof \stdClass ? $jefe->codigo : $jefe['codigo'])
                : null;
            $d['jefe_inactivo'] = $d['jefe_empleado_id'] && !$jefe;
            $d['total_empleados']    = (int) ($counts[$d['id']] ?? 0);
            $d['empleados_preview']  = $preview[$d['id']] ?? [];
            $d['children'] = [];
            return $d;
        })->all();

        return response()->json([
            'success' => true,
            'data'    => $this->buildTree($depts),
        ]);
    }

    /**
     * Crear departamento.
     * POST /api/rrhh/admin/departamentos
     */
    public function store(Request $request): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request) {
            $validated = $request->validate([
                'codigo'           => 'required|string|max:30|unique:pgsql.departamentos,codigo',
                'nombre'           => 'required|string|max:150',
                'descripcion'      => 'nullable|string',
                'parent_id'        => 'nullable|integer|exists:pgsql.departamentos,id',
                'sucursal_id'      => 'nullable|integer|exists:pgsql.sucursales,id',
                'jefe_empleado_id' => 'nullable|integer|exists:pgsql.empleados,id',
                'crear_sucursal'   => 'sometimes|boolean',
                'nombre_sucursal'  => 'nullable|string|max:255',
            ]);
            $crear = (bool) ($validated['crear_sucursal'] ?? false);
            $nombreSucursal = trim((string) ($validated['nombre_sucursal'] ?? ''));
            unset($validated['crear_sucursal'], $validated['nombre_sucursal']);

            // Toda unidad nueva pertenece a una sucursal: la elegida, una nueva (si la unidad es sucursal) o la de su unidad padre
            if (empty($validated['sucursal_id'])) {
                if ($crear) {
                    $validated['sucursal_id'] = SucursalUnidadService::crearParaUnidad($nombreSucursal ?: $validated['nombre'], $validated['codigo'], $validated['parent_id'] ?? null, Auth::user()->email);
                } elseif (! empty($validated['parent_id'])) {
                    $validated['sucursal_id'] = DB::connection('pgsql')->table('departamentos')->where('id', $validated['parent_id'])->value('sucursal_id');
                }
                if (empty($validated['sucursal_id'])) {
                    return response()->json(['success' => false, 'message' => 'Indica a qué sucursal pertenece la unidad, o marca que la unidad es una sucursal nueva.'], 422);
                }
            }

            $id = DB::connection('pgsql')->table('departamentos')->insertGetId(array_merge($validated, [
                'activo'      => true,
                'aud_usuario' => Auth::user()->email,
                'created_at'  => now(),
                'updated_at'  => now(),
            ]));

            return response()->json(['success' => true, 'data' => ['id' => $id] + $validated], 201);
        });
    }

    /**
     * Actualizar departamento.
     * PUT /api/rrhh/admin/departamentos/{id}
     */
    public function update(Request $request, int $id): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request, $id) {
            $validated = $request->validate([
                'codigo'           => 'sometimes|string|max:30|unique:pgsql.departamentos,codigo,' . $id,
                'nombre'           => 'sometimes|string|max:150',
                'descripcion'      => 'nullable|string',
                'parent_id'        => 'nullable|integer|exists:pgsql.departamentos,id',
                'sucursal_id'      => 'nullable|integer|exists:pgsql.sucursales,id',
                'jefe_empleado_id' => 'nullable|integer|exists:pgsql.empleados,id',
                'crear_sucursal'   => 'sometimes|boolean',
                'nombre_sucursal'  => 'nullable|string|max:255',
            ]);
            $crear = (bool) ($validated['crear_sucursal'] ?? false);
            $nombreSucursal = trim((string) ($validated['nombre_sucursal'] ?? ''));
            unset($validated['crear_sucursal'], $validated['nombre_sucursal']);

            $actual = DB::connection('pgsql')->table('departamentos')->where('id', $id)->first();
            abort_unless($actual, 404, 'Departamento no encontrado.');
            $nombre = $validated['nombre'] ?? $actual->nombre;
            $sucursalFinal = array_key_exists('sucursal_id', $validated) ? $validated['sucursal_id'] : $actual->sucursal_id;

            if (empty($sucursalFinal)) {
                if ($crear) {
                    $validated['sucursal_id'] = SucursalUnidadService::crearParaUnidad($nombreSucursal ?: $nombre, $actual->codigo, $validated['parent_id'] ?? $actual->parent_id, Auth::user()->email);
                } elseif (SucursalUnidadService::requiereSucursal($nombre)) {
                    return response()->json(['success' => false, 'message' => 'Un restaurante necesita su sucursal: elige una o marca «Crear sucursal nueva con este nombre». Sin sucursal no aparece en traslados, plazas, planilla ni propinas.'], 422);
                }
            }

            DB::connection('pgsql')->table('departamentos')->where('id', $id)->update(
                array_merge($validated, ['aud_usuario' => Auth::user()->email, 'updated_at' => now()])
            );

            // Si la unidad cambió de sucursal, su gente pasa a esa sucursal
            $msg = 'Departamento actualizado.';
            if (! empty($validated['sucursal_id']) && (int) $validated['sucursal_id'] !== (int) $actual->sucursal_id) {
                $movidos = SucursalUnidadService::sincronizarColaboradores($id);
                if ($movidos) $msg .= ' ' . count($movidos) . ' colaborador(es) pasaron a la sucursal de la unidad.';
            }

            return response()->json(['success' => true, 'message' => $msg]);
        });
    }

    /**
     * Eliminar departamento (soft-delete via activo=false).
     * DELETE /api/rrhh/admin/departamentos/{id}
     */
    public function destroy(int $id): JsonResponse
    {
        return $this->captureAndRespond(request(), function () use ($id) {
            DB::connection('pgsql')->table('departamentos')->where('id', $id)->update([
                'activo'     => false,
                'updated_at' => now(),
            ]);

            return response()->json(['success' => true, 'message' => 'Departamento eliminado.']);
        });
    }

    /**
     * Empleados del departamento (con flag de membresía).
     * GET /api/rrhh/admin/departamentos/{id}/empleados
     */
    public function empleados(int $id): JsonResponse
    {
        $dept = DB::connection('pgsql')
            ->table('departamentos')
            ->where('id', $id)
            ->value('jefe_empleado_id');

        $miembros = DB::connection('pgsql')
            ->table('empleados as e')
            ->join('cargos as c', 'e.cargo_id', '=', 'c.id')
            ->join('sucursales as s', 'e.sucursal_id', '=', 's.id')
            ->where('e.departamento_id', $id)
            ->where('e.activo', true)
            ->when($dept, fn($q) => $q->where('e.id', '!=', $dept))
            ->select('e.id', 'e.codigo', 'e.nombres', 'e.apellidos',
                     'c.nombre as cargo', 's.nombre as sucursal')
            ->orderBy('e.apellidos')
            ->get();

        return response()->json(['success' => true, 'data' => $miembros]);
    }

    /**
     * Todos los empleados activos (para selector al asignar).
     * GET /api/rrhh/admin/empleados
     */
    public function todosEmpleados(): JsonResponse
    {
        $empleados = DB::connection('pgsql')
            ->table('empleados as e')
            ->join('cargos as c', 'e.cargo_id', '=', 'c.id')
            ->join('sucursales as s', 'e.sucursal_id', '=', 's.id')
            ->leftJoin('departamentos as d', 'e.departamento_id', '=', 'd.id')
            ->where('e.activo', true)
            ->select('e.id', 'e.codigo', 'e.nombres', 'e.apellidos',
                     'c.nombre as cargo', 's.nombre as sucursal',
                     'e.departamento_id', 'd.nombre as departamento_nombre')
            ->orderBy('e.apellidos')
            ->get();

        return response()->json(['success' => true, 'data' => $empleados]);
    }

    /**
     * Empleados inactivos — búsqueda para expedientes.
     * GET /api/rrhh/admin/empleados/inactivos?q=franklin
     */
    public function empleadosInactivos(Request $request): JsonResponse
    {
        $q = trim($request->query('q', ''));

        $query = DB::connection('pgsql')
            ->table('empleados as e')
            ->leftJoin('cargos as c', 'e.cargo_id', '=', 'c.id')
            ->leftJoin('sucursales as s', 'e.sucursal_id', '=', 's.id')
            ->where('e.activo', false)
            ->where(fn ($w) => $w->whereNull('e.es_beneficiario')->orWhere('e.es_beneficiario', false))
            ->select(
                'e.id', 'e.codigo', 'e.nombres', 'e.apellidos',
                'c.nombre as cargo', 's.nombre as sucursal', 'e.sucursal_id',
                'e.fecha_ingreso', 'e.updated_at'
            )
            ->orderBy('e.apellidos');

        if ($q !== '') {
            $like = '%' . $q . '%';
            $query->where(function ($w) use ($like) {
                $w->whereRaw("CONCAT(e.nombres, ' ', e.apellidos) ILIKE ?", [$like])
                  ->orWhereRaw("CONCAT(e.apellidos, ' ', e.nombres) ILIKE ?", [$like])
                  ->orWhere('e.codigo', 'ILIKE', $like);
            });
        }

        $empleados = $query->limit(50)->get()->map(function ($e) {
            return [
                'id'          => $e->id,
                'codigo'      => $e->codigo,
                'nombre'      => trim("{$e->nombres} {$e->apellidos}"),
                'puesto'      => $e->cargo ?? '',
                'sucursal'    => $e->sucursal ?? '',
                'sucursal_id' => $e->sucursal_id,
                'activo'      => false,
            ];
        });

        return response()->json(['success' => true, 'data' => $empleados]);
    }

    /**
     * Asignar empleado a departamento.
     * POST /api/rrhh/admin/departamentos/{id}/empleados/{empId}
     */
    public function asignarEmpleado(int $id, int $empId): JsonResponse
    {
        return $this->captureAndRespond(request(), function () use ($id, $empId) {
            // El organigrama se arma con las plazas: si ocupa una plaza de otro departamento, se corrige en Puestos y Plazas
            $plaza = DB::connection('pgsql')->table('empleados as e')
                ->join('plazas as p', 'p.id', '=', 'e.plaza_id')
                ->leftJoin('departamentos as d', 'd.id', '=', 'p.departamento_id')
                ->where('e.id', $empId)->whereNotNull('p.codigo')->where('p.codigo', '!=', '')
                ->first(['p.codigo', 'p.departamento_id', 'd.nombre as dpto']);
            if ($plaza && $plaza->departamento_id && (int) $plaza->departamento_id !== $id) {
                return response()->json([
                    'success' => false,
                    'message' => "Ocupa la plaza {$plaza->codigo} de «{$plaza->dpto}». El departamento sale de la plaza: cámbiala en Puestos y Plazas.",
                ], 422);
            }

            DB::connection('pgsql')->table('empleados')->where('id', $empId)->update([
                'departamento_id' => $id,
                'updated_at'      => now(),
            ]);

            // La sucursal del colaborador sigue a la de la unidad (traslados, planilla y propinas usan la sucursal)
            $movido = SucursalUnidadService::sincronizarColaboradores($id, $empId);
            $suc = $movido ? DB::connection('pgsql')->table('departamentos as d')->join('sucursales as s', 's.id', '=', 'd.sucursal_id')->where('d.id', $id)->value('s.nombre') : null;

            return response()->json(['success' => true, 'message' => 'Empleado asignado al departamento.' . ($suc ? " Su sucursal ahora es {$suc}." : '')]);
        });
    }

    /**
     * Quitar empleado del departamento.
     * DELETE /api/rrhh/admin/departamentos/{id}/empleados/{empId}
     */
    public function quitarEmpleado(int $id, int $empId): JsonResponse
    {
        return $this->captureAndRespond(request(), function () use ($id, $empId) {
            DB::connection('pgsql')->table('empleados')
                ->where('id', $empId)
                ->where('departamento_id', $id)
                ->update(['departamento_id' => null, 'updated_at' => now()]);

            return response()->json(['success' => true, 'message' => 'Empleado removido del departamento.']);
        });
    }

    /**
     * Asignar jefe al departamento.
     * PATCH /api/rrhh/admin/departamentos/{id}/jefe/{empId}
     */
    public function asignarJefe(int $id, int $empId): JsonResponse
    {
        return $this->captureAndRespond(request(), function () use ($id, $empId) {
            DB::connection('pgsql')->table('departamentos')->where('id', $id)->update([
                'jefe_empleado_id' => $empId,
                'updated_at'       => now(),
            ]);

            return response()->json(['success' => true, 'message' => 'Jefe asignado al departamento.']);
        });
    }

    /**
     * Quitar jefe del departamento.
     * DELETE /api/rrhh/admin/departamentos/{id}/jefe
     */
    public function quitarJefe(int $id): JsonResponse
    {
        return $this->captureAndRespond(request(), function () use ($id) {
            DB::connection('pgsql')->table('departamentos')->where('id', $id)->update([
                'jefe_empleado_id' => null,
                'updated_at'       => now(),
            ]);

            return response()->json(['success' => true, 'message' => 'Jefe removido.']);
        });
    }

    // ─── Helpers ───────────────────────────────────────────────────────────────

    private function buildTree(array $depts, ?int $parentId = null): array
    {
        return collect($depts)
            ->filter(fn($d) => $d['parent_id'] === $parentId)
            ->map(function ($d) use ($depts) {
                $d['children'] = $this->buildTree($depts, $d['id']);
                return $d;
            })
            ->values()
            ->all();
    }
}
