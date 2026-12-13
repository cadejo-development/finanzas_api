<?php

namespace App\Http\Controllers\Api\RRHH;

use App\Services\RRHH\BeneficiariosService;
use App\Services\RRHH\PlazaHistorialService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Beneficiarios: personas asociadas a un empleado (titular) que necesitan un
 * código para tener descuento en BRILO, pero que no son empleados.
 * El portal es la fuente oficial; el código usa el mismo correlativo que empleados.
 */
class BeneficiariosController extends RRHHBaseController
{
    public function __construct(private BeneficiariosService $svc) {}

    private function titulares(array $ids): array
    {
        if (empty($ids)) return [];
        return DB::connection('pgsql')->table('empleados as e')
            ->leftJoin('sucursales as s', 'e.sucursal_id', '=', 's.id')
            ->whereIn('e.id', array_unique($ids))
            ->select('e.id', 'e.codigo', 'e.nombres', 'e.apellidos', 'e.activo', 's.nombre as sucursal')
            ->get()->keyBy('id')->all();
    }

    private function formatear($b, array $tit): array
    {
        $t = $tit[$b->empleado_titular_id] ?? null;
        return [
            'id'          => $b->id,
            'codigo'      => $b->codigo,
            'nombres'     => $b->nombres,
            'apellidos'   => $b->apellidos,
            'parentesco'  => $b->parentesco,
            'estado'      => $b->estado,
            'fecha_alta'  => $b->fecha_alta,
            'fecha_baja'  => $b->fecha_baja,
            'motivo_baja' => $b->motivo_baja,
            'origen'      => $b->origen,
            'notas'       => $b->notas,
            'titular'     => $t ? [
                'id' => $t->id, 'codigo' => $t->codigo,
                'nombre' => trim($t->nombres . ' ' . $t->apellidos),
                'activo' => (bool) $t->activo, 'sucursal' => $t->sucursal,
            ] : null,
        ];
    }

    // GET /rrhh/admin/beneficiarios?q=&estado=activo|inactivo|todos
    public function index(Request $request): JsonResponse
    {
        // Mantener al día: si un titular ya no está activo, su beneficiario tampoco
        $this->svc->bajaPorTitularesInactivos($this->creadoPor());

        $estado = $request->query('estado', 'activo');
        $q      = trim((string) $request->query('q', ''));

        $rows = DB::connection('rrhh')->table('beneficiarios')
            ->when($estado !== 'todos', fn ($w) => $w->where('estado', $estado))
            ->orderBy('nombres')->orderBy('apellidos')
            ->get();

        $tit = $this->titulares($rows->pluck('empleado_titular_id')->all());
        $data = $rows->map(fn ($b) => $this->formatear($b, $tit));

        if ($q !== '') {
            $n = mb_strtolower($q);
            $data = $data->filter(function ($b) use ($n) {
                $txt = mb_strtolower($b['codigo'] . ' ' . $b['nombres'] . ' ' . $b['apellidos'] . ' '
                    . ($b['titular']['nombre'] ?? '') . ' ' . ($b['titular']['codigo'] ?? ''));
                return str_contains($txt, $n);
            });
        }

        return response()->json([
            'success'          => true,
            'data'             => $data->values(),
            'siguiente_codigo' => $this->svc->siguienteCodigo(),
            'totales'          => [
                'activos'   => DB::connection('rrhh')->table('beneficiarios')->where('estado', 'activo')->count(),
                'inactivos' => DB::connection('rrhh')->table('beneficiarios')->where('estado', 'inactivo')->count(),
            ],
        ]);
    }

    private function validarTitular(int $id): ?string
    {
        $t = DB::connection('pgsql')->table('empleados')->where('id', $id)->first();
        if (!$t) return 'El empleado titular no existe.';
        if (!$t->activo) return 'El empleado titular no está activo.';
        if (!empty($t->es_beneficiario)) return 'El titular debe ser un empleado, no un beneficiario.';
        return null;
    }

    // POST /rrhh/admin/beneficiarios — alta de un beneficiario nuevo
    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([
            'codigo'              => 'nullable|string|max:20',
            'nombres'             => 'required|string|max:150',
            'apellidos'           => 'nullable|string|max:150',
            'parentesco'          => 'nullable|string|max:60',
            'empleado_titular_id' => 'required|integer',
            'fecha_alta'          => 'nullable|date',
            'notas'               => 'nullable|string|max:1000',
        ]);

        if ($err = $this->validarTitular((int) $d['empleado_titular_id'])) {
            return response()->json(['message' => $err], 422);
        }

        $codigo = trim((string) ($d['codigo'] ?? '')) ?: (string) $this->svc->siguienteCodigo();
        if ($this->svc->codigoEnUso($codigo)) {
            return response()->json(['message' => "El código {$codigo} ya está en uso."], 422);
        }

        $id = DB::connection('rrhh')->table('beneficiarios')->insertGetId([
            'codigo'              => $codigo,
            'nombres'             => trim($d['nombres']),
            'apellidos'           => isset($d['apellidos']) ? trim($d['apellidos']) : null,
            'parentesco'          => $d['parentesco'] ?? null,
            'empleado_titular_id' => $d['empleado_titular_id'],
            'estado'              => 'activo',
            'fecha_alta'          => $d['fecha_alta'] ?? now()->toDateString(),
            'origen'              => 'nuevo',
            'notas'               => $d['notas'] ?? null,
            'registrado_por'      => $this->creadoPor(),
            'created_at'          => now(),
            'updated_at'          => now(),
        ]);

        return response()->json(['success' => true, 'id' => $id, 'codigo' => $codigo], 201);
    }

    /**
     * POST /rrhh/admin/beneficiarios/reclasificar
     * Pasa a beneficiario a una persona que hoy está registrada como empleado.
     * Conserva su código, la saca de los conteos de empleados y libera su plaza.
     */
    public function reclasificar(Request $request): JsonResponse
    {
        $d = $request->validate([
            'empleado_id'         => 'required|integer',
            'empleado_titular_id' => 'required|integer',
            'parentesco'          => 'nullable|string|max:60',
            'notas'               => 'nullable|string|max:1000',
        ]);

        if ((int) $d['empleado_id'] === (int) $d['empleado_titular_id']) {
            return response()->json(['message' => 'La persona no puede ser su propio titular.'], 422);
        }
        if ($err = $this->validarTitular((int) $d['empleado_titular_id'])) {
            return response()->json(['message' => $err], 422);
        }

        $emp = DB::connection('pgsql')->table('empleados')->where('id', $d['empleado_id'])->first();
        if (!$emp) return response()->json(['message' => 'El registro de empleado no existe.'], 404);
        if (!empty($emp->es_beneficiario)) {
            return response()->json(['message' => 'Esta persona ya fue pasada a beneficiarios.'], 422);
        }
        if (DB::connection('rrhh')->table('beneficiarios')->where('codigo', $emp->codigo)->exists()) {
            return response()->json(['message' => "Ya existe un beneficiario con el código {$emp->codigo}."], 422);
        }
        // Si es titular de otros beneficiarios, no se puede reclasificar
        if (DB::connection('rrhh')->table('beneficiarios')->where('empleado_titular_id', $emp->id)->where('estado', 'activo')->exists()) {
            return response()->json(['message' => 'Esta persona es titular de beneficiarios activos.'], 422);
        }

        $usuario = $this->creadoPor();
        $plazaLiberada = null;

        DB::connection('rrhh')->transaction(function () use ($d, $emp, $usuario, &$plazaLiberada, &$id) {
            $id = DB::connection('rrhh')->table('beneficiarios')->insertGetId([
                'codigo'              => $emp->codigo,
                'nombres'             => $emp->nombres,
                'apellidos'           => $emp->apellidos,
                'parentesco'          => $d['parentesco'] ?? null,
                'empleado_titular_id' => $d['empleado_titular_id'],
                'estado'              => 'activo',
                'fecha_alta'          => $emp->fecha_ingreso ?: now()->toDateString(),
                'empleado_origen_id'  => $emp->id,
                'origen'              => 'reclasificado',
                'notas'               => $d['notas'] ?? null,
                'registrado_por'      => $usuario,
                'created_at'          => now(),
                'updated_at'          => now(),
            ]);

            $upd = [
                'activo'          => false,
                'es_beneficiario' => true,
                'plaza_id'        => null,
                'aud_usuario'     => 'beneficiario:' . $usuario,
                'updated_at'      => now(),
            ];
            DB::connection('pgsql')->table('empleados')->where('id', $emp->id)->update($upd);
            DB::connection('rrhh')->table('empleados')->where('id', $emp->id)->update($upd);

            if ($emp->plaza_id) {
                $otros = DB::connection('pgsql')->table('empleados')
                    ->where('plaza_id', $emp->plaza_id)->where('activo', true)->count();
                if ($otros === 0) {
                    DB::connection('pgsql')->table('plazas')->where('id', $emp->plaza_id)
                        ->update(['estado' => 'vacante', 'updated_at' => now()]);
                    app(PlazaHistorialService::class)->liberar(
                        (int) $emp->plaza_id, now(), 'beneficiario',
                        'Reclasificado como beneficiario (no era empleado)'
                    );
                    $plazaLiberada = (int) $emp->plaza_id;
                }
            }
        });

        return response()->json([
            'success'        => true,
            'id'             => $id,
            'codigo'         => $emp->codigo,
            'plaza_liberada' => $plazaLiberada,
        ]);
    }

    // PUT /rrhh/admin/beneficiarios/{id}
    public function update(Request $request, int $id): JsonResponse
    {
        $b = DB::connection('rrhh')->table('beneficiarios')->where('id', $id)->first();
        if (!$b) return response()->json(['message' => 'Beneficiario no encontrado.'], 404);

        $d = $request->validate([
            'nombres'             => 'sometimes|required|string|max:150',
            'apellidos'           => 'nullable|string|max:150',
            'parentesco'          => 'nullable|string|max:60',
            'empleado_titular_id' => 'sometimes|required|integer',
            'notas'               => 'nullable|string|max:1000',
        ]);

        if (isset($d['empleado_titular_id']) && (int) $d['empleado_titular_id'] !== (int) $b->empleado_titular_id) {
            if ($err = $this->validarTitular((int) $d['empleado_titular_id'])) {
                return response()->json(['message' => $err], 422);
            }
        }

        DB::connection('rrhh')->table('beneficiarios')->where('id', $id)
            ->update(array_merge($d, ['updated_at' => now()]));

        return response()->json(['success' => true]);
    }

    // POST /rrhh/admin/beneficiarios/{id}/baja
    public function baja(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['motivo' => 'required|string|max:150', 'fecha' => 'nullable|date']);
        $n = DB::connection('rrhh')->table('beneficiarios')->where('id', $id)->where('estado', 'activo')
            ->update([
                'estado'      => 'inactivo',
                'fecha_baja'  => $d['fecha'] ?? now()->toDateString(),
                'motivo_baja' => $d['motivo'],
                'baja_por'    => $this->creadoPor(),
                'updated_at'  => now(),
            ]);
        if (!$n) return response()->json(['message' => 'El beneficiario no existe o ya está inactivo.'], 422);
        return response()->json(['success' => true]);
    }

    // POST /rrhh/admin/beneficiarios/{id}/reactivar
    public function reactivar(int $id): JsonResponse
    {
        $b = DB::connection('rrhh')->table('beneficiarios')->where('id', $id)->first();
        if (!$b) return response()->json(['message' => 'Beneficiario no encontrado.'], 404);
        if ($b->estado === 'activo') return response()->json(['message' => 'Ya está activo.'], 422);
        if ($err = $this->validarTitular((int) $b->empleado_titular_id)) {
            return response()->json(['message' => $err . ' Asigne otro titular antes de reactivarlo.'], 422);
        }
        DB::connection('rrhh')->table('beneficiarios')->where('id', $id)->update([
            'estado' => 'activo', 'fecha_baja' => null, 'motivo_baja' => null, 'baja_por' => null,
            'updated_at' => now(),
        ]);
        return response()->json(['success' => true]);
    }

    /**
     * GET /rrhh/admin/beneficiarios/movimientos?desde=&hasta=
     * Altas y bajas del período, para reflejarlas en BRILO.
     */
    public function movimientos(Request $request): JsonResponse
    {
        $desde = $request->query('desde', now()->startOfMonth()->toDateString());
        $hasta = $request->query('hasta', now()->toDateString());

        $altas = DB::connection('rrhh')->table('beneficiarios')
            ->where('origen', 'nuevo')->whereBetween('fecha_alta', [$desde, $hasta])->get();
        $bajas = DB::connection('rrhh')->table('beneficiarios')
            ->where('estado', 'inactivo')->whereBetween('fecha_baja', [$desde, $hasta])->get();

        $tit = $this->titulares($altas->concat($bajas)->pluck('empleado_titular_id')->all());

        $mov = $altas->map(fn ($b) => ['movimiento' => 'Alta', 'fecha' => $b->fecha_alta] + $this->formatear($b, $tit))
            ->concat($bajas->map(fn ($b) => ['movimiento' => 'Baja', 'fecha' => $b->fecha_baja] + $this->formatear($b, $tit)))
            ->sortBy('fecha')->values();

        return response()->json(['success' => true, 'desde' => $desde, 'hasta' => $hasta, 'data' => $mov]);
    }
}
