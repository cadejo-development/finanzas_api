<?php

namespace App\Http\Controllers\Api\RRHH;

use App\Models\RRHH\PropinaDetalle;
use App\Models\RRHH\PropinaPeriodo;
use App\Services\RRHH\PropinaCalculatorService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PropinasController extends RRHHBaseController
{
    public function __construct(private PropinaCalculatorService $calculator) {}

    // ─── Lista de períodos ────────────────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        $query = PropinaPeriodo::orderByDesc('anio')->orderByDesc('mes')->orderByDesc('quincena');

        if ($request->filled('sucursal_id')) $query->where('sucursal_id', $request->sucursal_id);
        if ($request->filled('anio'))        $query->where('anio', $request->anio);
        if ($request->filled('estado'))      $query->where('estado', $request->estado);

        $periodos = $query->paginate(30);

        $sucIds = collect($periodos->items())->pluck('sucursal_id')->unique();
        $sucs   = DB::connection('pgsql')->table('sucursales')->whereIn('id', $sucIds)->pluck('nombre', 'id');

        $data = collect($periodos->items())->map(fn($p) => array_merge($p->toArray(), [
            'sucursal_nombre' => $sucs[$p->sucursal_id] ?? null,
        ]));

        return response()->json([
            'success' => true,
            'data'    => $data,
            'meta'    => [
                'total'        => $periodos->total(),
                'per_page'     => $periodos->perPage(),
                'current_page' => $periodos->currentPage(),
                'last_page'    => $periodos->lastPage(),
            ],
        ]);
    }

    // ─── Detalle de un período ────────────────────────────────────────────────

    public function show(int $id): JsonResponse
    {
        $periodo = PropinaPeriodo::with('detalles')->findOrFail($id);

        $sucursal = DB::connection('pgsql')
            ->table('sucursales')->where('id', $periodo->sucursal_id)->first(['id', 'nombre']);

        // Enriquecer detalles con nombre y cargo
        $empIds = $periodo->detalles->pluck('empleado_id')->unique();
        $emps   = DB::connection('pgsql')
            ->table('empleados as e')
            ->join('cargos as c', 'c.id', '=', 'e.cargo_id')
            ->whereIn('e.id', $empIds)
            ->select('e.id', 'e.nombres', 'e.apellidos', 'c.nombre as cargo_nombre', 'e.cargo_id')
            ->get()->keyBy('id');

        $detalles = $periodo->detalles->sortBy(fn($d) => $emps[$d->empleado_id]?->apellidos ?? '')->map(fn($d) => array_merge($d->toArray(), [
            'nombre_completo' => isset($emps[$d->empleado_id])
                ? trim($emps[$d->empleado_id]->nombres . ' ' . $emps[$d->empleado_id]->apellidos)
                : 'N/D',
            'cargo_nombre' => $emps[$d->empleado_id]?->cargo_nombre,
        ]))->values();

        return response()->json([
            'success' => true,
            'data'    => array_merge($periodo->toArray(), [
                'sucursal_nombre' => $sucursal?->nombre,
                'detalles'        => $detalles,
            ]),
        ]);
    }

    // ─── Crear período ────────────────────────────────────────────────────────

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sucursal_id' => 'required|integer',
            'anio'        => 'required|integer|min:2024',
            'mes'         => 'required|integer|min:1|max:12',
            'quincena'    => 'required|integer|in:1,2',
        ]);

        // Calcular fechas del período
        $anio = $validated['anio'];
        $mes  = $validated['mes'];
        $q    = $validated['quincena'];

        [$fechaInicio, $fechaFin] = $this->rangoQuincena($anio, $mes, $q);

        // Obtener config para días quincena
        $config = DB::connection('rrhh')
            ->table('propina_config_sucursal')
            ->where('sucursal_id', $validated['sucursal_id'])
            ->first();

        $diasQ = $q === 1
            ? ($config?->dias_quincena_1 ?? 15)
            : ($config?->dias_quincena_2 ?? 15);

        $periodo = PropinaPeriodo::create([
            'sucursal_id'  => $validated['sucursal_id'],
            'anio'         => $anio,
            'mes'          => $mes,
            'quincena'     => $q,
            'fecha_inicio' => $fechaInicio,
            'fecha_fin'    => $fechaFin,
            'dias_quincena' => $diasQ,
            'estado'       => 'borrador',
            'elaborado_por' => auth()->id(),
        ]);

        return response()->json(['success' => true, 'data' => $periodo], 201);
    }

    // ─── Crear períodos para todas las sucursales configuradas ───────────────

    public function storeBulk(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'anio'     => 'required|integer|min:2024',
            'mes'      => 'required|integer|min:1|max:12',
            'quincena' => 'required|integer|in:1,2',
        ]);

        $anio = $validated['anio'];
        $mes  = $validated['mes'];
        $q    = $validated['quincena'];

        [$fechaInicio, $fechaFin] = $this->rangoQuincena($anio, $mes, $q);

        $configs = DB::connection('rrhh')
            ->table('propina_config_sucursal')
            ->get();

        if ($configs->isEmpty()) {
            return response()->json(['success' => false, 'message' => 'No hay sucursales con propinas configuradas.'], 422);
        }

        $creados   = [];
        $existentes = [];

        foreach ($configs as $config) {
            $existe = PropinaPeriodo::where('sucursal_id', $config->sucursal_id)
                ->where('anio', $anio)->where('mes', $mes)->where('quincena', $q)
                ->exists();

            if ($existe) {
                $existentes[] = $config->sucursal_id;
                continue;
            }

            $diasQ = $q === 1 ? ($config->dias_quincena_1 ?? 15) : ($config->dias_quincena_2 ?? 15);

            $periodo = PropinaPeriodo::create([
                'sucursal_id'   => $config->sucursal_id,
                'anio'          => $anio,
                'mes'           => $mes,
                'quincena'      => $q,
                'fecha_inicio'  => $fechaInicio,
                'fecha_fin'     => $fechaFin,
                'dias_quincena' => $diasQ,
                'estado'        => 'borrador',
                'elaborado_por' => auth()->id(),
            ]);

            $creados[] = $periodo->id;
        }

        return response()->json([
            'success'    => true,
            'creados'    => count($creados),
            'existentes' => count($existentes),
            'message'    => count($creados) . ' período(s) creado(s)' .
                            (count($existentes) ? ', ' . count($existentes) . ' ya existían.' : '.'),
        ], 201);
    }

    // ─── Carga masiva de ventas de la quincena (todos los restaurantes) ───────

    /** GET /rrhh/propinas/ventas?anio=&mes=&quincena= */
    public function ventasQuincena(Request $request): JsonResponse
    {
        $v = $request->validate([
            'anio' => 'required|integer|min:2024', 'mes' => 'required|integer|min:1|max:12', 'quincena' => 'required|integer|in:1,2',
        ]);
        $configs = DB::connection('rrhh')->table('propina_config_sucursal')->get();
        $sucs = DB::connection('pgsql')->table('sucursales')->whereIn('id', $configs->pluck('sucursal_id'))->pluck('nombre', 'id');
        $periodos = PropinaPeriodo::where('anio', $v['anio'])->where('mes', $v['mes'])->where('quincena', $v['quincena'])
            ->get()->keyBy('sucursal_id');

        $filas = $configs->map(function ($c) use ($sucs, $periodos) {
            $p = $periodos[$c->sucursal_id] ?? null;
            return [
                'sucursal_id'               => (int) $c->sucursal_id,
                'sucursal'                  => $sucs[$c->sucursal_id] ?? ('Sucursal ' . $c->sucursal_id),
                'fijo'                      => (float) ($c->monto_fijo_mensual ?? 0) > 0,
                'periodo_id'                => $p?->id,
                'estado'                    => $p?->estado,
                'venta_quincena'            => $p?->venta_quincena,
                'propina_total_recolectada' => $p?->propina_total_recolectada,
                'propina_repartida'         => $p?->propina_repartida,
            ];
        })->sortBy('sucursal')->values();

        return response()->json(['success' => true, 'data' => $filas]);
    }

    /** POST /rrhh/propinas/ventas  {anio, mes, quincena, filas:[{sucursal_id, venta_quincena, propina_total_recolectada}]} */
    public function guardarVentasQuincena(Request $request): JsonResponse
    {
        $v = $request->validate([
            'anio' => 'required|integer|min:2024', 'mes' => 'required|integer|min:1|max:12', 'quincena' => 'required|integer|in:1,2',
            'filas'                             => 'required|array|min:1',
            'filas.*.sucursal_id'               => 'required|integer',
            'filas.*.venta_quincena'            => 'nullable|numeric|min:0',
            'filas.*.propina_total_recolectada' => 'nullable|numeric|min:0',
        ]);
        [$fi, $ff] = $this->rangoQuincena($v['anio'], $v['mes'], $v['quincena']);
        $configs = DB::connection('rrhh')->table('propina_config_sucursal')->get()->keyBy('sucursal_id');

        $ok = 0; $omitidas = [];
        foreach ($v['filas'] as $f) {
            $cfg = $configs[$f['sucursal_id']] ?? null;
            if (!$cfg) { $omitidas[] = $f['sucursal_id'] . ' (sin configuración de propinas)'; continue; }
            $fijo = (float) ($cfg->monto_fijo_mensual ?? 0) > 0;
            if (!$fijo && ($f['venta_quincena'] === null || $f['venta_quincena'] === '')) continue; // fila vacía: no se toca

            $periodo = PropinaPeriodo::firstOrCreate(
                ['sucursal_id' => $f['sucursal_id'], 'anio' => $v['anio'], 'mes' => $v['mes'], 'quincena' => $v['quincena']],
                ['fecha_inicio' => $fi, 'fecha_fin' => $ff, 'estado' => 'borrador', 'elaborado_por' => auth()->id(),
                 'dias_quincena' => $v['quincena'] === 1 ? ($cfg->dias_quincena_1 ?? 15) : ($cfg->dias_quincena_2 ?? 15)]
            );
            if (in_array($periodo->estado, ['aprobado', 'integrado'], true)) { $omitidas[] = $f['sucursal_id'] . ' (ya aprobado)'; continue; }

            $periodo->update([
                'venta_quincena'            => (float) ($f['venta_quincena'] ?? 0),
                'propina_total_recolectada' => (float) ($f['propina_total_recolectada'] ?? 0),
            ]);
            $this->calculator->calcularPeriodo($periodo);
            $ok++;
        }

        return response()->json([
            'success' => true, 'calculados' => $ok, 'omitidas' => $omitidas,
            'message' => "$ok sucursal(es) guardadas y calculadas." . ($omitidas ? ' Omitidas: ' . implode(', ', $omitidas) . '.' : ''),
        ]);
    }

    // ─── Ingresar ventas y calcular ───────────────────────────────────────────

    public function calcular(Request $request, int $id): JsonResponse
    {
        $periodo = PropinaPeriodo::findOrFail($id);

        if ($periodo->estado === 'aprobado' || $periodo->estado === 'integrado') {
            return response()->json(['success' => false, 'message' => 'El período ya fue aprobado.'], 422);
        }

        // En sucursales con propina fija mensual la venta no es necesaria
        $fijo = (float) (\App\Models\RRHH\PropinaConfigSucursal::where('sucursal_id', $periodo->sucursal_id)->value('monto_fijo_mensual') ?? 0) > 0;
        $req  = $fijo ? 'nullable' : 'required';
        $validated = $request->validate([
            'venta_quincena'            => "$req|numeric|min:0",
            'propina_total_recolectada' => "$req|numeric|min:0",
            'dias_quincena'             => 'sometimes|integer|min:1|max:16',
        ]);

        if ($fijo) {
            $validated['venta_quincena'] ??= 0;
            $validated['propina_total_recolectada'] ??= 0;
        }
        $periodo->update($validated);

        $periodo = $this->calculator->calcularPeriodo($periodo);

        return response()->json(['success' => true, 'data' => $periodo->load('detalles')]);
    }

    // ─── Editar detalle individual (override manual) ──────────────────────────

    public function updateDetalle(Request $request, int $periodoId, int $detalleId): JsonResponse
    {
        $periodo = PropinaPeriodo::findOrFail($periodoId);
        if ($periodo->estado === 'aprobado' || $periodo->estado === 'integrado') {
            return response()->json(['success' => false, 'message' => 'Período ya aprobado.'], 422);
        }

        $detalle = PropinaDetalle::where('periodo_id', $periodoId)->findOrFail($detalleId);

        $validated = $request->validate([
            'dias_laborados'    => 'sometimes|numeric|min:0|max:16',
            'override_dias'     => 'sometimes|boolean',
            'propina_adicional' => 'sometimes|numeric|min:0',
            'sobrante_aplicado' => 'sometimes|numeric|min:0',
            'incluido'          => 'sometimes|boolean',
            'notas'             => 'nullable|string',
        ]);

        // Si cambia días laborados, recalcular propina quincena
        if (isset($validated['dias_laborados'])) {
            $validated['override_dias'] = true;
            $diasLab = (float) $validated['dias_laborados'];
            $propDiaria = (float) $detalle->propina_diaria;
            $validated['propina_quincena'] = round($propDiaria * $diasLab, 2);
        }

        $detalle->update($validated);

        if (array_key_exists('propina_adicional', $validated)) {
            $this->guardarAdicionalPersona((int) $periodo->anio, (int) $periodo->mes, (int) $periodo->quincena,
                (int) $detalle->empleado_id, (float) $validated['propina_adicional'], 'Editado en el detalle');
        }

        // Recalcular total del detalle
        $detalle->update([
            'total_propina' => round(
                (float) $detalle->fresh()->propina_quincena
                + (float) $detalle->fresh()->sobrante_aplicado
                + (float) $detalle->fresh()->propina_adicional,
                2
            ),
        ]);

        // Recalcular totales del período
        $this->recalcularTotalesPeriodo($periodo);

        return response()->json(['success' => true, 'data' => $detalle->fresh()]);
    }

    // ─── Aprobar período ──────────────────────────────────────────────────────

    public function aprobar(int $id): JsonResponse
    {
        $periodo = PropinaPeriodo::findOrFail($id);

        if ($periodo->estado !== 'calculado') {
            return response()->json(['success' => false, 'message' => 'El período debe estar calculado antes de aprobarse.'], 422);
        }

        $periodo = $this->calculator->aprobarPeriodo($periodo, auth()->id());

        return response()->json(['success' => true, 'data' => $periodo]);
    }

    // ─── Integrar a planilla ──────────────────────────────────────────────────

    public function integrarAPlanilla(Request $request, int $id): JsonResponse
    {
        $periodo = PropinaPeriodo::findOrFail($id);

        if ($periodo->estado !== 'aprobado') {
            return response()->json(['success' => false, 'message' => 'El período debe estar aprobado.'], 422);
        }

        $validated = $request->validate([
            'planilla_id' => 'required|integer',
        ]);

        // Verificar que la planilla existe
        $planilla = DB::connection('rrhh')
            ->table('planillas')
            ->where('id', $validated['planilla_id'])
            ->first();

        if (!$planilla) {
            return response()->json(['success' => false, 'message' => 'Planilla no encontrada.'], 404);
        }

        $integrados = $this->calculator->integrarAPlanilla($periodo, $validated['planilla_id']);

        return response()->json([
            'success' => true,
            'message' => "Propinas integradas a {$integrados} empleado(s) en la planilla.",
            'data'    => $periodo->fresh(),
        ]);
    }

    // ─── Sobrantes ────────────────────────────────────────────────────────────

    public function getSobrantes(Request $request): JsonResponse
    {
        $query = DB::connection('rrhh')
            ->table('propina_sobrantes as s')
            ->orderByDesc('s.created_at');

        if ($request->filled('sucursal_id')) $query->where('s.sucursal_id', $request->sucursal_id);
        if ($request->filled('estado'))      $query->where('s.estado', $request->estado);

        $sobrantes = $query->get();

        $sucIds = $sobrantes->pluck('sucursal_id')->unique();
        $sucs   = DB::connection('pgsql')->table('sucursales')->whereIn('id', $sucIds)->pluck('nombre', 'id');

        $data = $sobrantes->map(fn($s) => (array) $s + [
            'sucursal_nombre' => $sucs[$s->sucursal_id] ?? null,
        ]);

        return response()->json(['success' => true, 'data' => $data]);
    }

    // ─── Helpers ──────────────────────────────────────────────────────────────

    private function rangoQuincena(int $anio, int $mes, int $q): array
    {
        if ($q === 1) {
            $inicio = Carbon::create($anio, $mes, 1);
            $fin    = Carbon::create($anio, $mes, 15);
        } else {
            $inicio = Carbon::create($anio, $mes, 16);
            $fin    = Carbon::create($anio, $mes)->endOfMonth()->startOfDay();
        }
        return [$inicio->toDateString(), $fin->toDateString()];
    }

    // ─── Propina adicional por persona (carga masiva con plantilla) ─────────────

    /** GET /rrhh/propinas/adicionales?anio&mes&quincena — adicionales cargados para la quincena de ventas */
    public function adicionalesQuincena(Request $request): JsonResponse
    {
        $v = $request->validate(['anio' => 'required|integer', 'mes' => 'required|integer|min:1|max:12', 'quincena' => 'required|integer|in:1,2']);
        return response()->json(['success' => true, 'data' => $this->listaAdicionales($v['anio'], $v['mes'], $v['quincena'])]);
    }

    /** GET /rrhh/propinas/adicionales/plantilla — Excel con Código, Nombre, Sucursal, Cargo, Monto, Descripción */
    public function plantillaAdicionales(Request $request)
    {
        $v = $request->validate(['anio' => 'required|integer', 'mes' => 'required|integer|min:1|max:12', 'quincena' => 'required|integer|in:1,2']);
        $filas = $this->listaAdicionales($v['anio'], $v['mes'], $v['quincena']);

        $book  = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Adicionales');
        $sheet->fromArray(['Código', 'Nombre', 'Sucursal', 'Cargo', 'Monto', 'Descripción'], null, 'A1');
        $i = 2;
        foreach ($filas as $f) {
            $sheet->fromArray([$f['codigo'], $f['nombre'], $f['sucursal'], $f['cargo'], (float) $f['monto'], $f['descripcion']], null, 'A' . $i++);
        }
        $sheet->getStyle('A1:F1')->getFont()->setBold(true);
        $sheet->getStyle('E2:E1000')->getNumberFormat()->setFormatCode('#,##0.00');
        foreach (['A' => 10, 'B' => 38, 'C' => 22, 'D' => 26, 'E' => 12, 'F' => 40] as $col => $w) {
            $sheet->getColumnDimension($col)->setWidth($w);
        }
        $nota = $book->createSheet();
        $nota->setTitle('Instrucciones');
        $nota->fromArray([
            ['Propina adicional por persona — quincena de VENTAS ' . $v['quincena'] . 'Q ' . str_pad($v['mes'], 2, '0', STR_PAD_LEFT) . '/' . $v['anio']],
            ['Llene una fila por persona: Código del colaborador y Monto. Nombre, Sucursal y Cargo son solo de referencia.'],
            ['Si la persona ya tiene un adicional cargado en esa quincena, se reemplaza por el del archivo.'],
            ['Monto 0 o vacío quita el adicional de esa persona.'],
            ['Se aplica a los períodos de propinas que no estén aprobados, sin recalcular el resto del período.'],
        ], null, 'A1');
        $nota->getColumnDimension('A')->setWidth(110);

        $nombre = 'Plantilla propina adicional ' . $v['quincena'] . 'Q ' . str_pad($v['mes'], 2, '0', STR_PAD_LEFT) . '-' . $v['anio'] . '.xlsx';
        $tmp = tempnam(sys_get_temp_dir(), 'padic');
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($tmp);
        return response()->download($tmp, $nombre, [
            'Content-Type'                  => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'X-Archivo'                     => rawurlencode($nombre),
            'Access-Control-Expose-Headers' => 'X-Archivo',
        ])->deleteFileAfterSend(true);
    }

    /** POST /rrhh/propinas/adicionales/cargar (archivo .xlsx/.csv + anio, mes, quincena) */
    public function cargarAdicionales(Request $request): JsonResponse
    {
        $v = $request->validate([
            'anio' => 'required|integer|min:2024', 'mes' => 'required|integer|min:1|max:12', 'quincena' => 'required|integer|in:1,2',
            'archivo' => 'required|file|max:5120',
        ]);
        $ext = strtolower($request->file('archivo')->getClientOriginalExtension());
        if (!in_array($ext, ['xlsx', 'xls', 'csv'], true)) {
            return response()->json(['success' => false, 'message' => 'El archivo debe ser Excel (.xlsx) o CSV.'], 422);
        }

        try {
            $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($request->file('archivo')->getRealPath());
            if ($reader instanceof \PhpOffice\PhpSpreadsheet\Reader\Csv) {
                $primera = (string) fgets(fopen($request->file('archivo')->getRealPath(), 'r'));
                $reader->setDelimiter(substr_count($primera, ';') > substr_count($primera, ',') ? ';' : ',');
                $reader->setInputEncoding(\PhpOffice\PhpSpreadsheet\Reader\Csv::GUESS_ENCODING);
            }
            $reader->setReadDataOnly(true);
            $rows = $reader->load($request->file('archivo')->getRealPath())->getSheet(0)->toArray(null, true, false, false);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'No se pudo leer el archivo: ' . $e->getMessage()], 422);
        }

        // Encabezados: busca las columnas Código y Monto (y Descripción si existe)
        $norm = fn ($s) => strtolower(trim(strtr((string) $s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u'])));
        $colCod = $colMonto = $colDesc = null; $filaEnc = null;
        foreach (array_slice($rows, 0, 10, true) as $idx => $r) {
            foreach ($r as $c => $val) {
                $h = $norm($val);
                if ($colCod === null && in_array($h, ['codigo', 'cod', 'codigo empleado', 'código'], true)) $colCod = $c;
                if ($colMonto === null && in_array($h, ['monto', 'adicional', 'propina adicional', 'valor'], true)) $colMonto = $c;
                if ($colDesc === null && in_array($h, ['descripcion', 'concepto', 'motivo'], true)) $colDesc = $c;
            }
            if ($colCod !== null && $colMonto !== null) { $filaEnc = $idx; break; }
            $colCod = $colMonto = $colDesc = null;
        }
        if ($filaEnc === null) {
            return response()->json(['success' => false, 'message' => 'No encontré las columnas "Código" y "Monto". Usa la plantilla.'], 422);
        }

        $empleados = DB::connection('pgsql')->table('empleados')->whereNotNull('codigo')->get(['id', 'codigo'])
            ->keyBy(fn ($e) => ltrim(trim((string) $e->codigo), '0'));

        $cargados = 0; $quitados = 0; $errores = []; $vistos = [];
        foreach (array_slice($rows, $filaEnc + 1, null, true) as $idx => $r) {
            $codRaw = trim((string) ($r[$colCod] ?? ''));
            $montoRaw = trim((string) ($r[$colMonto] ?? ''));
            if ($codRaw === '' && $montoRaw === '') continue;
            $fila = $idx + 1;
            $cod = ltrim(preg_replace('/\.0+$/', '', $codRaw), '0');
            $emp = $empleados[$cod] ?? null;
            if (!$emp) { $errores[] = ['fila' => $fila, 'codigo' => $codRaw, 'motivo' => 'Código no existe']; continue; }
            if (isset($vistos[$emp->id])) { $errores[] = ['fila' => $fila, 'codigo' => $codRaw, 'motivo' => 'Código repetido en el archivo (se usó la primera fila)']; continue; }
            $vistos[$emp->id] = true;
            $montoTxt = str_replace(['$', ' '], '', $montoRaw);
            if (substr_count($montoTxt, ',') === 1 && !str_contains($montoTxt, '.')) $montoTxt = str_replace(',', '.', $montoTxt);
            $montoTxt = str_replace(',', '', $montoTxt);
            if ($montoTxt !== '' && !is_numeric($montoTxt)) { $errores[] = ['fila' => $fila, 'codigo' => $codRaw, 'motivo' => 'Monto no es un número']; continue; }
            $monto = round((float) $montoTxt, 2);
            if ($monto < 0) { $errores[] = ['fila' => $fila, 'codigo' => $codRaw, 'motivo' => 'Monto negativo']; continue; }

            $desc = $colDesc !== null ? mb_substr(trim((string) ($r[$colDesc] ?? '')), 0, 200) : null;
            $this->guardarAdicionalPersona($v['anio'], $v['mes'], $v['quincena'], (int) $emp->id, $monto, $desc ?: null);
            $monto > 0 ? $cargados++ : $quitados++;
        }

        $aplicados = $this->aplicarAdicionalesAPeriodos($v['anio'], $v['mes'], $v['quincena'], array_keys($vistos));

        $msg = "$cargados adicional(es) cargado(s)" . ($quitados ? ", $quitados quitado(s)" : '') . ". Aplicado(s) en $aplicados[aplicados] persona(s) de períodos sin aprobar.";
        return response()->json([
            'success' => true, 'message' => $msg,
            'cargados' => $cargados, 'quitados' => $quitados, 'errores' => $errores,
            'sin_periodo' => $aplicados['sin_periodo'], 'bloqueados' => $aplicados['bloqueados'],
            'data' => $this->listaAdicionales($v['anio'], $v['mes'], $v['quincena']),
        ]);
    }

    /** DELETE /rrhh/propinas/adicionales/{adicionalId} */
    public function eliminarAdicional(int $adicionalId): JsonResponse
    {
        $a = DB::connection('rrhh')->table('propina_adicional_empleado')->where('id', $adicionalId)->first();
        if (!$a) return response()->json(['success' => false, 'message' => 'No encontrado.'], 404);
        $this->guardarAdicionalPersona((int) $a->anio, (int) $a->mes, (int) $a->quincena, (int) $a->empleado_id, 0, null);
        $this->aplicarAdicionalesAPeriodos((int) $a->anio, (int) $a->mes, (int) $a->quincena, [(int) $a->empleado_id]);
        return response()->json(['success' => true, 'data' => $this->listaAdicionales((int) $a->anio, (int) $a->mes, (int) $a->quincena)]);
    }

    private function guardarAdicionalPersona(int $anio, int $mes, int $q, int $empleadoId, float $monto, ?string $desc): void
    {
        $key = ['anio' => $anio, 'mes' => $mes, 'quincena' => $q, 'empleado_id' => $empleadoId];
        if ($monto <= 0) {
            DB::connection('rrhh')->table('propina_adicional_empleado')->where($key)->delete();
            return;
        }
        $existe = DB::connection('rrhh')->table('propina_adicional_empleado')->where($key)->exists();
        DB::connection('rrhh')->table('propina_adicional_empleado')->updateOrInsert($key, array_filter([
            'monto' => round($monto, 2), 'descripcion' => $desc,
            'cargado_por' => auth()->user()?->name, 'updated_at' => now(),
            'created_at' => $existe ? null : now(),
        ], fn ($x) => $x !== null));
    }

    /**
     * Lleva el adicional (por persona o, si no tiene, el de cargo/sucursal) a los detalles de los períodos
     * de la quincena que no estén aprobados, sin recalcular días ni reparto.
     */
    private function aplicarAdicionalesAPeriodos(int $anio, int $mes, int $q, array $empIds): array
    {
        $res = ['aplicados' => 0, 'sin_periodo' => [], 'bloqueados' => []];
        if (!$empIds) return $res;
        $porPersona = DB::connection('rrhh')->table('propina_adicional_empleado')
            ->where(['anio' => $anio, 'mes' => $mes, 'quincena' => $q])->pluck('monto', 'empleado_id');
        $periodos = PropinaPeriodo::where(['anio' => $anio, 'mes' => $mes, 'quincena' => $q])->get()->keyBy('id');
        $detalles = PropinaDetalle::whereIn('periodo_id', $periodos->keys())->whereIn('empleado_id', $empIds)->get();
        $cargos = DB::connection('pgsql')->table('empleados')->whereIn('id', $empIds)->pluck('cargo_id', 'id');
        $codigos = DB::connection('pgsql')->table('empleados')->whereIn('id', $empIds)->pluck('codigo', 'id');

        $tocados = [];
        foreach ($detalles as $d) {
            $p = $periodos[$d->periodo_id];
            if (in_array($p->estado, ['aprobado', 'integrado'], true)) { $res['bloqueados'][] = (string) ($codigos[$d->empleado_id] ?? $d->empleado_id); continue; }
            $adic = isset($porPersona[$d->empleado_id])
                ? (float) $porPersona[$d->empleado_id]
                : $this->calculator->resolverAdicional((int) ($cargos[$d->empleado_id] ?? 0), (int) $p->sucursal_id);
            $d->update([
                'propina_adicional' => $adic,
                'total_propina'     => round((float) $d->propina_quincena + (float) $d->sobrante_aplicado + $adic, 2),
            ]);
            $tocados[$p->id] = $p;
            $res['aplicados']++;
        }
        foreach ($tocados as $p) $this->recalcularTotalesPeriodo($p);

        $conDetalle = $detalles->pluck('empleado_id')->map(fn ($x) => (int) $x)->all();
        foreach ($empIds as $id) {
            if (isset($porPersona[$id]) && !in_array((int) $id, $conDetalle, true)) $res['sin_periodo'][] = (string) ($codigos[$id] ?? $id);
        }
        return $res;
    }

    private function listaAdicionales(int $anio, int $mes, int $q): array
    {
        $rows = DB::connection('rrhh')->table('propina_adicional_empleado')
            ->where(['anio' => $anio, 'mes' => $mes, 'quincena' => $q])->orderBy('empleado_id')->get();
        if ($rows->isEmpty()) return [];
        $emps = DB::connection('pgsql')->table('empleados as e')
            ->leftJoin('sucursales as s', 's.id', '=', 'e.sucursal_id')
            ->leftJoin('cargos as c', 'c.id', '=', 'e.cargo_id')
            ->whereIn('e.id', $rows->pluck('empleado_id'))
            ->get(['e.id', 'e.codigo', 'e.nombres', 'e.apellidos', 's.nombre as sucursal', 'c.nombre as cargo'])->keyBy('id');
        return $rows->map(fn ($r) => [
            'id' => $r->id, 'empleado_id' => $r->empleado_id,
            'codigo' => $emps[$r->empleado_id]->codigo ?? null,
            'nombre' => isset($emps[$r->empleado_id]) ? trim($emps[$r->empleado_id]->nombres . ' ' . $emps[$r->empleado_id]->apellidos) : null,
            'sucursal' => $emps[$r->empleado_id]->sucursal ?? null,
            'cargo' => $emps[$r->empleado_id]->cargo ?? null,
            'monto' => (float) $r->monto, 'descripcion' => $r->descripcion, 'cargado_por' => $r->cargado_por,
        ])->sortBy(fn ($x) => (int) $x['codigo'])->values()->all();
    }

    private function recalcularTotalesPeriodo(PropinaPeriodo $periodo): void
    {
        $detalles = PropinaDetalle::where('periodo_id', $periodo->id)->where('incluido', true)->get();

        $totalRepartido = $detalles->sum(fn($d) => (float) $d->total_propina);
        $propinaTabla   = (float) $periodo->propina_tabla;
        $recolectada    = (float) $periodo->propina_total_recolectada;
        $retencion      = max(0.0, round($recolectada - $totalRepartido, 2));
        $excedente      = round($totalRepartido - $propinaTabla, 2);

        $extra = ['sobrante_aplicado_monto' => round($detalles->sum(fn($d) => (float) $d->sobrante_aplicado), 2)];
        // Modo híbrido: lo que no se paga de la bolsa (incluye ajustes manuales de días) va al fondo
        $cfg = \App\Models\RRHH\PropinaConfigSucursal::where('sucursal_id', $periodo->sucursal_id)->first();
        if ($periodo->venta_sin_iva !== null && !($cfg && (float) ($cfg->monto_fijo_mensual ?? 0) > 0)) {
            $bolsa = (float) $periodo->venta_sin_iva * ($cfg ? (float) $cfg->pct_propina_sobre_venta : 0.10) * ($cfg ? (float) $cfg->pct_distribucion_empleados : 0.65);
            $extra['sobrante_generado'] = max(0.0, round($bolsa - $detalles->sum(fn($d) => (float) $d->propina_quincena), 2));
        }

        $periodo->update($extra + [
            'propina_repartida' => round($totalRepartido, 2),
            'retencion_monto'   => $retencion,
            'retencion_pct'     => $recolectada > 0 ? round($retencion / $recolectada, 4) : 0,
            'excedente_vs_tabla' => $excedente,
        ]);
    }
}
