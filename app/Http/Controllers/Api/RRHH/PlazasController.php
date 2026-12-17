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
        $q = Plaza::with(['cargo:id,nombre,codigo', 'departamento:id,nombre', 'empleado' => fn ($e) => $e->where('activo', true)->select('id', 'codigo', 'nombres', 'apellidos', 'plaza_id')])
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
            SELECT p.id AS plaza_id, p.codigo AS plaza_codigo, c.id AS cargo_id, c.nombre AS cargo_nombre, d.nombre AS departamento_nombre
            FROM plazas p
            JOIN cargos c ON c.id = p.cargo_id
            JOIN departamentos d ON d.id = p.departamento_id
            LEFT JOIN empleados e ON e.plaza_id = p.id AND e.activo = true
            WHERE d.sucursal_id = ?
              AND p.activo = true
              AND (p.fecha_fin IS NULL OR p.fecha_fin >= CURRENT_DATE)
              AND e.id IS NULL
              AND c.id != ?
            ORDER BY c.nombre
        ", [$sucursalId, $cargoExcluir ?: 0]);

        // Sin las plazas ya reservadas por otro traslado pendiente o por aplicar
        $reservadas = \App\Services\RRHH\TrasladoService::plazasReservadas();
        $rows = array_values(array_filter($rows, fn ($r) => !in_array((int) $r->plaza_id, $reservadas, true)));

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

    /**
     * GET /rrhh/admin/plazas/auditoria  (solo lectura)
     * Compara a cada empleado activo con su plaza: que exista, que sea del mismo
     * puesto y departamento, y que el tipo (permanente / temporal) corresponda a su contrato.
     */
    public function auditoria()
    {
        $hoy = now()->toDateString();

        $emps = DB::connection('pgsql')->select("
            SELECT e.id, e.codigo, e.nombres, e.apellidos, e.fecha_ingreso,
                   c.nombre AS cargo, d.id AS dpto_id, d.nombre AS departamento, s.nombre AS sucursal,
                   p.id AS plaza_id, p.codigo AS plaza_codigo, p.activo AS plaza_activa,
                   p.tipo_plaza, p.estado AS plaza_estado, p.fecha_fin AS plaza_fecha_fin,
                   p.fecha_liberacion AS plaza_fecha_liberacion,
                   pc.nombre AS plaza_cargo, pd.id AS plaza_dpto_id, pd.nombre AS plaza_departamento
            FROM empleados e
            LEFT JOIN cargos c         ON c.id = e.cargo_id
            LEFT JOIN departamentos d  ON d.id = e.departamento_id
            LEFT JOIN sucursales s     ON s.id = e.sucursal_id
            LEFT JOIN plazas p         ON p.id = e.plaza_id
            LEFT JOIN cargos pc        ON pc.id = p.cargo_id
            LEFT JOIN departamentos pd ON pd.id = p.departamento_id
            WHERE e.activo = true
              AND e.codigo NOT LIKE 'EXT-%'
            ORDER BY e.apellidos, e.nombres
        ");

        // Contrato vigente por empleado (el más reciente no cancelado)
        $contratos = DB::connection('rrhh')->table('contratos_empleado as ce')
            ->leftJoin('tipos_contrato as tc', 'tc.id', '=', 'ce.tipo_contrato_id')
            ->whereNotIn('ce.estado', ['cancelado', 'borrador'])
            ->orderBy('ce.fecha_inicio')->orderBy('ce.id')
            ->get(['ce.empleado_id', 'ce.fecha_inicio', 'ce.fecha_fin', 'tc.codigo', 'tc.nombre'])
            ->keyBy('empleado_id'); // keyBy conserva el último => el más reciente

        // El jefe de una unidad pertenece a ella aunque no tenga departamento_id
        $jefaturas = DB::connection('pgsql')->table('departamentos')
            ->whereNotNull('jefe_empleado_id')->where('activo', true)
            ->get(['id', 'nombre', 'jefe_empleado_id'])->keyBy('jefe_empleado_id');
        foreach ($emps as $e) {
            if (!$e->dpto_id && isset($jefaturas[$e->id])) {
                $e->dpto_id = $jefaturas[$e->id]->id;
                $e->departamento = $jefaturas[$e->id]->nombre . ' (jefe)';
            }
        }

        $ocupantes = [];
        foreach ($emps as $e) if ($e->plaza_id) $ocupantes[$e->plaza_id][] = $e->codigo;

        $rows = [];
        foreach ($emps as $e) {
            $ct = $contratos[$e->id] ?? null;
            $cod = strtoupper((string) ($ct->codigo ?? ''));
            $esTemporal = str_starts_with($cod, 'TEMP');
            // Solo el indefinido exige plaza permanente; servicios profesionales / pasantías no se juzgan
            $contratoTipo = $ct ? ($esTemporal ? 'temporal' : (str_starts_with($cod, 'INDEF') ? 'permanente' : 'otro')) : null;
            $tipoPlaza = $e->tipo_plaza ?: 'permanente';

            $prob = [];
            if (!$e->dpto_id) {
                $prob[] = ['k' => 'sin_departamento', 't' => 'Sin departamento: no aparece en Puestos y Plazas'];
            }
            if (!$e->plaza_id) {
                $prob[] = ['k' => 'sin_plaza', 't' => 'Sin plaza asignada'];
            } elseif (!$e->plaza_codigo) {
                $prob[] = ['k' => 'plaza_sin_codigo', 't' => 'Plaza sin código (fantasma)'];
            } else {
                if (!$e->plaza_activa) $prob[] = ['k' => 'plaza_inactiva', 't' => 'La plaza está inactiva'];
                if ($e->plaza_cargo && $e->cargo && mb_strtolower(trim($e->plaza_cargo)) !== mb_strtolower(trim($e->cargo))) {
                    $prob[] = ['k' => 'puesto_distinto', 't' => "Plaza de «{$e->plaza_cargo}» y su puesto es «{$e->cargo}»"];
                }
                if ($e->plaza_dpto_id && $e->dpto_id && (int) $e->plaza_dpto_id !== (int) $e->dpto_id) {
                    $prob[] = ['k' => 'depto_distinto', 't' => "Plaza en «{$e->plaza_departamento}» y está en «{$e->departamento}» (corrige la plaza o reasígnala; el departamento sigue a la plaza)"];
                }
                $finPlaza = $e->plaza_fecha_fin ?: ($tipoPlaza === 'temporal' ? $e->plaza_fecha_liberacion : null);
                $finPlaza = $finPlaza ? substr((string) $finPlaza, 0, 10) : null;
                if ($finPlaza && $finPlaza < $hoy) {
                    $prob[] = ['k' => 'plaza_vencida', 't' => "La plaza temporal venció el {$finPlaza}: amplíala o cambia a la persona de plaza"];
                } elseif ($finPlaza && $finPlaza <= now()->addDays(30)->toDateString()) {
                    $prob[] = ['k' => 'plaza_por_vencer', 't' => "La plaza temporal vence el {$finPlaza}: amplíala o cambia a la persona de plaza"];
                }
                if (count($ocupantes[$e->plaza_id] ?? []) > 1) {
                    $prob[] = ['k' => 'plaza_compartida', 't' => 'Plaza compartida con ' . implode(', ', array_diff($ocupantes[$e->plaza_id], [$e->codigo]))];
                }
            }

            $rows[] = [
                'id' => $e->id, 'codigo' => $e->codigo,
                'nombre' => trim($e->nombres . ' ' . $e->apellidos),
                'cargo' => $e->cargo, 'departamento' => $e->departamento, 'sucursal' => $e->sucursal,
                'plaza' => $e->plaza_codigo, 'tipo_plaza' => $e->plaza_id ? $tipoPlaza : null,
                'plaza_cargo' => $e->plaza_cargo, 'plaza_departamento' => $e->plaza_departamento,
                'contrato' => $ct->nombre ?? null, 'contrato_tipo' => $contratoTipo,
                'contrato_fin' => $ct->fecha_fin ?? null,
                'problemas' => $prob,
            ];
        }

        // Plazas con estado inconsistente
        $ocupadasIds = array_keys($ocupantes);
        $plazasInc = DB::connection('pgsql')->table('plazas as p')
            ->leftJoin('cargos as c', 'c.id', '=', 'p.cargo_id')
            ->leftJoin('departamentos as d', 'd.id', '=', 'p.departamento_id')
            ->where('p.activo', true)
            ->get(['p.id', 'p.codigo', 'p.estado', 'p.tipo_plaza', 'c.nombre as cargo', 'd.nombre as departamento'])
            ->map(function ($p) use ($ocupadasIds) {
                $tiene = in_array($p->id, $ocupadasIds);
                $est = $p->estado ?: 'ocupada';
                if ($tiene && $est === 'vacante') $p->problema = 'Marcada vacante pero tiene empleado';
                elseif (!$tiene && $est !== 'vacante') $p->problema = 'Marcada ocupada pero no tiene empleado activo';
                else return null;
                return $p;
            })->filter()->values();

        $conProb = array_values(array_filter($rows, fn ($r) => count($r['problemas'])));
        $resumen = [];
        foreach ($conProb as $r) foreach ($r['problemas'] as $pr) $resumen[$pr['k']] = ($resumen[$pr['k']] ?? 0) + 1;

        // Plazas temporales creadas por año (TEMP-…-AA; las antiguas por fecha de creación)
        $porAnio = [];
        DB::connection('pgsql')->table('plazas')
            ->where(fn ($q) => $q->where('tipo_plaza', 'temporal')->orWhere('codigo', 'like', 'TEMP-%'))
            ->get(['codigo', 'fecha_creacion', 'created_at', 'activo'])
            ->each(function ($p) use (&$porAnio) {
                if (preg_match('/^TEMP-.*-(\d{2})$/', (string) $p->codigo, $m)) $a = '20' . $m[1];
                else $a = substr((string) ($p->fecha_creacion ?: $p->created_at), 0, 4);
                $porAnio[$a] = ($porAnio[$a] ?? 0) + 1;
            });
        krsort($porAnio);

        $sinContrato = count(array_filter($rows, fn ($r) => !$r['contrato']));

        return response()->json([
            'sin_contrato'    => $sinContrato,
            'temporales_por_anio' => $porAnio,
            'total_empleados' => count($rows),
            'correctos'       => count($rows) - count($conProb),
            'con_problemas'   => count($conProb),
            'resumen'         => $resumen,
            'empleados'       => $conProb,
            'plazas_estado'   => $plazasInc,
        ]);
    }

    /**
     * El organigrama se arma con las plazas: el departamento (y su sucursal) del
     * empleado es el de la plaza que ocupa.
     */
    public static function sincronizarDepartamento(int $empleadoId, ?int $departamentoId): void
    {
        if (!$departamentoId) return;
        $suc = DB::connection('pgsql')->table('departamentos')->where('id', $departamentoId)->value('sucursal_id');
        $upd = ['departamento_id' => $departamentoId, 'updated_at' => now()];
        if ($suc) $upd['sucursal_id'] = $suc;
        DB::connection('pgsql')->table('empleados')->where('id', $empleadoId)->update($upd);
        try { DB::connection('rrhh')->table('empleados')->where('id', $empleadoId)->update($upd); } catch (\Throwable) {}
    }

    public function vacantesParaAsignar(Request $request)
    {
        $cargoId = $request->query('cargo_id');
        $dptoId  = $request->query('departamento_id');
        if (!$cargoId || !$dptoId) return response()->json([]);

        $plazas = DB::connection('pgsql')->select("
            SELECT p.id, p.codigo, p.tipo_plaza, p.fecha_fin
            FROM plazas p
            LEFT JOIN empleados e ON e.plaza_id = p.id AND e.activo = true
            WHERE p.cargo_id = ? AND p.departamento_id = ? AND p.activo = true AND e.id IS NULL
              AND (p.fecha_fin IS NULL OR p.fecha_fin >= CURRENT_DATE)
            ORDER BY (COALESCE(p.tipo_plaza, '') = 'temporal' OR p.fecha_fin IS NOT NULL OR COALESCE(p.codigo, '') LIKE 'TEMP-%'), p.codigo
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

            $data = $request->validate([
                'empleado_id'    => 'required|integer|exists:pgsql.empleados,id',
                'fecha_efectiva' => 'nullable|date|before_or_equal:' . now()->addDays(60)->toDateString(),
                'notas'          => 'nullable|string|max:500',
            ]);
            // Regla: un empleado inactivo no puede ocupar una plaza
            if (!DB::connection('pgsql')->table('empleados')->where('id', $data['empleado_id'])->value('activo')) {
                return response()->json(['message' => 'El empleado está inactivo: no puede ocupar una plaza.'], 422);
            }

            // Si el empleado tenía una plaza fantasma (sin código), eliminarla.
            $fantasma = DB::connection('pgsql')->selectOne(
                "SELECT p.id FROM plazas p
                 JOIN empleados e ON e.plaza_id = p.id
                 WHERE e.id = ? AND e.activo = true
                   AND p.activo = true
                   AND (p.codigo IS NULL OR p.codigo = '')",
                [$data['empleado_id']]
            );

            // Plaza real que ocupa hoy (si la tiene): se libera en el mismo paso (traslado)
            $anterior = DB::connection('pgsql')->selectOne(
                "SELECT p.id, p.codigo, p.cargo_id FROM plazas p
                 JOIN empleados e ON e.plaza_id = p.id
                 WHERE e.id = ? AND p.id <> ? AND p.codigo IS NOT NULL AND p.codigo <> ''",
                [$data['empleado_id'], $id]
            );

            // Sincronizar cargo_id del empleado con el de la plaza (pueden diferir
            // en cargos homónimos como CRG0003/CRG0010 "Gerente de Sucursal").
            DB::connection('pgsql')->statement(
                "UPDATE empleados SET plaza_id = ?, cargo_id = ?, updated_at = NOW() WHERE id = ?",
                [$id, $plaza->cargo_id, $data['empleado_id']]
            );
            try {
                DB::connection('rrhh')->statement(
                    "UPDATE empleados SET plaza_id = ?, cargo_id = ?, updated_at = NOW() WHERE id = ?",
                    [$id, $plaza->cargo_id, $data['empleado_id']]
                );
            } catch (\Throwable) {}

            DB::connection('pgsql')->table('plazas')->where('id', $id)
                ->update(['estado' => 'ocupada', 'updated_at' => now()]);

            // Organigrama: pasa al departamento de la plaza
            self::sincronizarDepartamento((int) $data['empleado_id'], $plaza->departamento_id ? (int) $plaza->departamento_id : null);

            $hist = app(\App\Services\RRHH\PlazaHistorialService::class);
            $hoy  = !empty($data['fecha_efectiva']) ? \Carbon\Carbon::parse($data['fecha_efectiva']) : now();
            $notasMov = $data['notas'] ?? null;
            if ($anterior) {
                // La plaza anterior queda vacante si nadie más activo la ocupa
                $otros = DB::connection('pgsql')->table('empleados')
                    ->where('plaza_id', $anterior->id)->where('activo', true)->count();
                if ($otros === 0) {
                    DB::connection('pgsql')->table('plazas')->where('id', $anterior->id)
                        ->update(['estado' => 'vacante', 'updated_at' => now()]);
                }
                $motivo = (int) $anterior->cargo_id === (int) $plaza->cargo_id ? 'traslado' : 'cambio_cargo';
                try {
                    $hist->liberar((int) $anterior->id, $hoy, $motivo, $notasMov);
                    $hist->ocupar($id, (int) $data['empleado_id'], $hoy, $motivo, $notasMov);
                } catch (\Throwable) {}
            } else {
                try {
                    $abierta = \App\Models\RRHH\PlazaHistorial::where('plaza_id', $id)->whereNull('fecha_fin')->exists();
                    if (!$abierta) $hist->ocupar($id, (int) $data['empleado_id'], $hoy, 'asignacion', $notasMov);
                } catch (\Throwable) {}
            }

            if ($fantasma) {
                DB::connection('pgsql')->statement(
                    "DELETE FROM plazas WHERE id = ?", [$fantasma->id]
                );
            }

            return response()->json(['ok' => true, 'plaza_anterior' => $anterior->codigo ?? null]);
        });
    }

    public function empleadosSinPlaza(int $id)
    {
        $plaza = Plaza::findOrFail($id);

        // Filtra por nombre de cargo (no cargo_id) para incluir empleados
        // con cargos homónimos (ej: CRG0003 y CRG0010 ambos "Gerente de Sucursal").
        $rows = DB::connection('pgsql')->select("
            SELECT e.id, e.codigo, e.nombres, e.apellidos, pa.codigo AS plaza_actual
            FROM empleados e
            JOIN cargos c ON c.id = e.cargo_id
            LEFT JOIN plazas pa ON pa.id = e.plaza_id AND pa.activo = true
                 AND pa.codigo IS NOT NULL AND pa.codigo <> ''
            LEFT JOIN cargos cpa ON cpa.id = pa.cargo_id
            WHERE e.activo = true
              AND c.nombre = (SELECT nombre FROM cargos WHERE id = ?)
              AND (pa.id IS NULL
                   -- Ocupa una plaza de otro puesto: se puede trasladar (libera la anterior)
                   OR cpa.nombre <> c.nombre)
            ORDER BY e.apellidos, e.nombres
        ", [$plaza->cargo_id]);

        return response()->json($rows);
    }

    public function liberarEmpleado(int $id)
    {
        return $this->captureAndRespond(request(), function () use ($id) {
            $req = request()->validate([
                'fecha_efectiva' => 'nullable|date',
                'motivo'         => 'nullable|string|max:30',
                'notas'          => 'nullable|string|max:500',
            ]);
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

            $fechaEf = !empty($req['fecha_efectiva']) ? \Carbon\Carbon::parse($req['fecha_efectiva']) : $now;
            app(\App\Services\RRHH\PlazaHistorialService::class)->liberar($id, $fechaEf, $req['motivo'] ?? 'traslado', $req['notas'] ?? null);
            DB::connection('pgsql')->table('plazas')->where('id', $id)->update(['estado' => 'vacante', 'updated_at' => now()]);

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
                'fecha_fin'       => 'nullable|date',
                'tipo_plaza'      => 'nullable|in:permanente,temporal,interina',
                'sucursal_unidad' => 'nullable|string|max:150',
            ]);
            $unidad = trim((string) ($data['sucursal_unidad'] ?? '')) ?: null;
            unset($data['sucursal_unidad']);

            if (!empty($data['fecha_fin']) && empty($data['tipo_plaza'])) $data['tipo_plaza'] = 'temporal';

            if (empty($data['codigo']) && ($data['tipo_plaza'] ?? null) === 'temporal') {
                $data['codigo'] = app(\App\Services\RRHH\PlazaCodigoService::class)
                    ->temporal((int) $data['cargo_id'], $data['departamento_id'] ?? null);
            }

            if (empty($data['codigo'])) {
                $cargo = \App\Models\Cargo::find($data['cargo_id']);

                // Prefijo del departamento (su propio código)
                $deptPrefix = '';
                if (!empty($data['departamento_id'])) {
                    $deptCodigo = DB::connection('pgsql')
                        ->table('departamentos')
                        ->where('id', $data['departamento_id'])
                        ->value('codigo');
                    $deptPrefix = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $deptCodigo ?? ''));
                }

                // Abreviatura del cargo: 1 palabra → 3 primeras letras; varias → inicial de cada una (máx 3)
                $skip = ['DE', 'DEL', 'LA', 'EL', 'Y', 'A', 'EN', 'POR', 'CON', 'LOS', 'LAS'];
                $palabras = array_values(array_filter(
                    explode(' ', strtoupper($cargo?->nombre ?? 'PLZ')),
                    fn($p) => !in_array($p, $skip) && strlen($p) > 0
                ));
                $cargoAbrev = count($palabras) === 1
                    ? substr($palabras[0], 0, 3)
                    : substr(implode('', array_map(fn($p) => $p[0], $palabras)), 0, 3);

                $año = date('y');
                $seq = Plaza::where('cargo_id', $data['cargo_id'])->count() + 1;
                $data['codigo'] = $deptPrefix . $cargoAbrev . str_pad($seq, 3, '0', STR_PAD_LEFT) . '-' . $año;
            }

            $data['activo']      = true;
            $data['aud_usuario'] = auth()->user()?->name ?? 'sistema';

            $plaza = Plaza::create($data);
            self::completarDatos($plaza, $unidad, true, true);
            $plaza->refresh();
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
                'fecha_fin'       => 'nullable|date',
                'tipo_plaza'      => 'nullable|in:permanente,temporal,interina',
                'sucursal_unidad' => 'nullable|string|max:150',
            ]);
            $unidad = $request->has('sucursal_unidad') ? (trim((string) ($data['sucursal_unidad'] ?? '')) ?: null) : null;
            unset($data['sucursal_unidad']);

            // Temporal ⇔ código TEMP-. Al pasar a temporal se antepone TEMP-; al volver a permanente se quita.
            if (!empty($data['fecha_fin']) && empty($data['tipo_plaza'])) $data['tipo_plaza'] = 'temporal';
            $esTemp = ($data['tipo_plaza'] ?? $plaza->tipo_plaza) === 'temporal';
            $cod = $data['codigo'] ?? $plaza->codigo;
            if ($esTemp && $cod && !str_starts_with(strtoupper($cod), 'TEMP-')) {
                $data['codigo'] = substr('TEMP-' . $cod, 0, 30);
            } elseif (!$esTemp && $cod && str_starts_with(strtoupper($cod), 'TEMP-')) {
                $data['codigo'] = substr($cod, 5);
            }
            if (!$esTemp) $data['fecha_fin'] = null;

            $dptoAntes = $plaza->departamento_id;
            $cargoAntes = $plaza->cargo_id;
            $antes = $plaza->only(['departamento_id', 'cargo_id', 'codigo', 'tipo_plaza', 'fecha_fin']);
            $antes['sucursal_unidad'] = $plaza->getAttribute('sucursal_unidad');
            $data['aud_usuario'] = auth()->user()?->name ?? 'sistema';
            $plaza->update($data);
            self::completarDatos($plaza, $unidad, (int) $dptoAntes !== (int) $plaza->departamento_id, (int) $cargoAntes !== (int) $plaza->cargo_id);
            $plaza->refresh();
            $hist = app(\App\Services\RRHH\PlazaHistorialService::class);
            foreach ($antes as $campo => $valor) {
                $nuevo = $plaza->$campo;
                if ($valor instanceof \DateTimeInterface) $valor = $valor->format('Y-m-d');
                if ($nuevo instanceof \DateTimeInterface) $nuevo = $nuevo->format('Y-m-d');
                $hist->registrarCambio($plaza->id, $campo, $valor, $nuevo, null, $request->input('notas'));
            }

            // Si la plaza cambió de departamento, su ocupante se mueve con ella
            if ((int) $dptoAntes !== (int) $plaza->departamento_id && $plaza->departamento_id) {
                $ocup = DB::connection('pgsql')->table('empleados')
                    ->where('plaza_id', $plaza->id)->where('activo', true)->pluck('id');
                foreach ($ocup as $eid) self::sincronizarDepartamento((int) $eid, (int) $plaza->departamento_id);
            }

            $plaza->load(['cargo:id,nombre,codigo', 'departamento:id,nombre']);

            return response()->json($plaza);
        });
    }

    /**
     * Mantiene los datos descriptivos de la plaza (los que trae el catálogo original):
     *  - puesto: nombre del cargo (si está vacío o cambió el cargo)
     *  - sucursal_unidad: la indicada; si no, la que ya usan las plazas del departamento
     *    (o el nombre del departamento) cuando está vacía o la plaza cambió de departamento
     *  - fecha_creacion: fecha en que se creó la plaza en el portal, si no tiene
     */
    private static function completarDatos(Plaza $plaza, ?string $unidad, bool $deptoCambio, bool $cargoCambio): void
    {
        $db = DB::connection('pgsql');
        $row = $db->table('plazas')->where('id', $plaza->id)->first(['puesto', 'sucursal_unidad', 'fecha_creacion', 'created_at']);
        $upd = [];

        if ($cargoCambio || !trim((string) $row->puesto)) {
            $nom = $db->table('cargos')->where('id', $plaza->cargo_id)->value('nombre');
            if ($nom && $nom !== $row->puesto) $upd['puesto'] = $nom;
        }

        if ($unidad !== null) {
            if ($unidad !== $row->sucursal_unidad) $upd['sucursal_unidad'] = $unidad;
        } elseif (($deptoCambio || !trim((string) $row->sucursal_unidad)) && $plaza->departamento_id) {
            $tipica = $db->table('plazas')->where('departamento_id', $plaza->departamento_id)->where('id', '!=', $plaza->id)
                ->where('activo', true)->whereNotNull('sucursal_unidad')->where('sucursal_unidad', '!=', '')
                ->groupBy('sucursal_unidad')->orderByRaw('COUNT(*) DESC')->value('sucursal_unidad');
            if (!$tipica) {
                $dn = $db->table('departamentos')->where('id', $plaza->departamento_id)->value('nombre');
                $tipica = $dn ? mb_convert_case(mb_strtolower($dn), MB_CASE_TITLE, 'UTF-8') : null;
            }
            if ($tipica && $tipica !== $row->sucursal_unidad) $upd['sucursal_unidad'] = $tipica;
        }

        if (!$row->fecha_creacion) $upd['fecha_creacion'] = substr((string) ($row->created_at ?: now()), 0, 10);

        if ($upd) $db->table('plazas')->where('id', $plaza->id)->update($upd);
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
            app(\App\Services\RRHH\PlazaHistorialService::class)->registrarCambio($plaza->id, 'activo', $plaza->activo ? 'No' : 'Si', $plaza->activo ? 'Si' : 'No');

            return response()->json($plaza);
        });
    }

    public function stats()
    {
        // Lógica unificada para todos los departamentos: plaza_id como fuente de verdad.
        // Vacante  = plaza activa sin empleado vinculado vía plaza_id.
        // Exceso   = empleado activo cuyo plaza_id no apunta a una plaza válida en su dept.
        $rows = DB::connection('pgsql')->select("
            WITH
            plazas_estado AS (
                SELECT p.departamento_id AS dpto_id, cg.nombre AS cargo,
                       (e.id IS NOT NULL) AS ocupada
                FROM plazas p
                JOIN cargos cg ON cg.id = p.cargo_id
                LEFT JOIN empleados e ON e.plaza_id = p.id AND e.activo = true
                WHERE p.activo = true
            ),
            plz_totals AS (
                SELECT dpto_id,
                       COUNT(*)::int                            AS total,
                       COUNT(*) FILTER (WHERE ocupada)::int    AS ocupadas,
                       COUNT(*) FILTER (WHERE NOT ocupada)::int AS vacantes
                FROM plazas_estado GROUP BY dpto_id
            ),
            vac_cargo AS (
                SELECT dpto_id, cargo, COUNT(*)::int AS cantidad
                FROM plazas_estado WHERE NOT ocupada GROUP BY dpto_id, cargo
            ),
            vac_agg AS (
                SELECT dpto_id,
                       json_agg(json_build_object('cargo', cargo, 'cantidad', cantidad)
                                ORDER BY cantidad DESC) AS cargos_vacantes_json
                FROM vac_cargo GROUP BY dpto_id
            ),
            exc_emp AS (
                SELECT e.departamento_id AS dpto_id, cg.nombre AS cargo
                FROM empleados e
                JOIN cargos cg ON cg.id = e.cargo_id
                WHERE e.activo = true AND e.departamento_id IS NOT NULL
                  AND (
                      e.plaza_id IS NULL
                      OR NOT EXISTS (
                          SELECT 1 FROM plazas p
                          WHERE p.id = e.plaza_id AND p.activo = true
                            AND p.departamento_id = e.departamento_id
                      )
                  )
            ),
            exc_cargo AS (
                SELECT dpto_id, cargo, COUNT(*)::int AS cantidad FROM exc_emp GROUP BY dpto_id, cargo
            ),
            exc_agg AS (
                SELECT dpto_id, SUM(cantidad)::int AS exceso,
                       json_agg(json_build_object('cargo', cargo, 'cantidad', cantidad)
                                ORDER BY cantidad DESC) AS cargos_exceso_json
                FROM exc_cargo GROUP BY dpto_id
            )

            SELECT pt.dpto_id, COALESCE(d.nombre, 'Sin departamento') AS departamento,
                   CASE WHEN d.nombre ILIKE 'RESTAURANTE%' THEN 'operaciones' ELSE 'administrativo' END AS tipo,
                   pt.total, pt.ocupadas, pt.vacantes,
                   COALESCE(ea.exceso, 0) AS exceso,
                   COALESCE(va.cargos_vacantes_json::text, '[]') AS cargos_vacantes_json,
                   COALESCE(ea.cargos_exceso_json::text,  '[]') AS cargos_exceso_json
            FROM plz_totals pt
            LEFT JOIN departamentos d ON d.id = pt.dpto_id
            LEFT JOIN vac_agg va ON va.dpto_id = pt.dpto_id
            LEFT JOIN exc_agg ea ON ea.dpto_id = pt.dpto_id

            UNION ALL

            SELECT ea.dpto_id, COALESCE(d.nombre, 'Sin departamento') AS departamento,
                   CASE WHEN d.nombre ILIKE 'RESTAURANTE%' THEN 'operaciones' ELSE 'administrativo' END AS tipo,
                   0, 0, 0, ea.exceso, '[]', ea.cargos_exceso_json::text
            FROM exc_agg ea
            LEFT JOIN departamentos d ON d.id = ea.dpto_id
            WHERE ea.dpto_id NOT IN (SELECT dpto_id FROM plz_totals)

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
        $ocupanteId = DB::connection('pgsql')->table('empleados')->where('plaza_id', $id)->where('activo', true)->value('id');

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
                'registrado_por' => $h->aud_usuario,
                'cerrado_por'    => $h->cerrado_por ?? null,
                'registrado_en'  => $h->created_at?->format('Y-m-d H:i'),
                // actual = sin fecha_fin Y la plaza efectivamente sigue con ese empleado
                'actual'         => is_null($h->fecha_fin) && (int) $ocupanteId === (int) $h->empleado_id,
                // huerfano = sin fecha_fin pero ya no está en la plaza (dato incompleto)
                'sin_fecha_fin'  => is_null($h->fecha_fin) && (int) $ocupanteId !== (int) $h->empleado_id,
            ]);

        $cambios = collect();
        try {
            $cambios = DB::connection('pgsql')->table('plaza_cambios')->where('plaza_id', $id)
                ->orderByDesc('created_at')->get(['campo', 'antes', 'despues', 'fecha_efectiva', 'usuario', 'notas', 'created_at']);
            $nombre = function ($campo, $v) {
                if ($v === null || $v === '') return $v;
                if ($campo === 'departamento_id') return DB::connection('pgsql')->table('departamentos')->where('id', $v)->value('nombre') ?? $v;
                if ($campo === 'cargo_id') return DB::connection('pgsql')->table('cargos')->where('id', $v)->value('nombre') ?? $v;
                return $v;
            };
            $etiq = ['departamento_id' => 'Departamento', 'cargo_id' => 'Puesto', 'sucursal_unidad' => 'Unidad', 'codigo' => 'Código', 'tipo_plaza' => 'Tipo', 'fecha_fin' => 'Fecha fin', 'activo' => 'Activa'];
            $cambios = $cambios->map(function ($c) use ($nombre, $etiq) {
                $c->antes = $nombre($c->campo, $c->antes);
                $c->despues = $nombre($c->campo, $c->despues);
                $c->campo = $etiq[$c->campo] ?? $c->campo;
                return $c;
            });
        } catch (\Throwable) {}

        return response()->json([
            'plaza'    => [
                'id'     => $plaza->id,
                'codigo' => $plaza->codigo,
                'puesto' => $plaza->puesto,
            ],
            'historial' => $historial,
            'cambios'   => $cambios,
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
