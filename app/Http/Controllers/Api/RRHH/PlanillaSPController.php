<?php

namespace App\Http\Controllers\Api\RRHH;

use App\Models\RRHH\PlanillaSP;
use App\Models\RRHH\PlanillaSPLinea;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class PlanillaSPController extends RRHHBaseController
{
    use \App\Http\Controllers\Api\RRHH\Traits\RRHHCapturesExceptions;

    // Retención ISR fija para servicios profesionales (Art. 156 Ley ISR El Salvador)
    private const RETENCION_ISR_PCT = 0.10;

    // Factores CT para horas extras sobre la tarifa horaria (salario/30/8)
    // Ext diurnas: doble tiempo (CT Art. 169)
    // Nocturnas: recargo 25% sobre tarifa ordinaria (CT Art. 161)
    // Feriadas: pago adicional igual a la tarifa ordinaria (CT Art. 192)
    private const FACTOR_EXT_DIURNA = 2.00;
    private const FACTOR_NOCTURNAS  = 0.25;
    private const FACTOR_FERIADAS   = 1.00;

    /**
     * Calcular los montos de una línea SP dado el honorario base y las horas extras.
     * Devuelve array listo para create/update en planilla_sp_lineas.
     */
    private function calcularMontos(float $salarioBase, float $diasTrabajados, float $hrsExt, float $hrsNoc, float $hrsFer): array
    {
        $tarifa = $diasTrabajados > 0 ? $salarioBase / 30.0 : 0;
        $tarifaHora = $salarioBase / 30.0 / 8.0;

        $montoHonorario = round($tarifa * $diasTrabajados, 2);
        $montoExt = round($tarifaHora * self::FACTOR_EXT_DIURNA * $hrsExt, 2);
        $montoNoc = round($tarifaHora * self::FACTOR_NOCTURNAS  * $hrsNoc, 2);
        $montoFer = round($tarifaHora * self::FACTOR_FERIADAS   * $hrsFer, 2);

        $totalIngresos = round($montoHonorario + $montoExt + $montoNoc + $montoFer, 2);
        $retencion     = round($totalIngresos * self::RETENCION_ISR_PCT, 2);
        $liquido       = round($totalIngresos - $retencion, 2);

        return compact('montoHonorario', 'montoExt', 'montoNoc', 'montoFer', 'totalIngresos', 'retencion', 'liquido');
    }

    // ─── Listado ─────────────────────────────────────────────────────────────

    /**
     * GET /api/rrhh/planillas-sp
     */
    public function index(Request $request): JsonResponse
    {
        $query = PlanillaSP::query();

        if ($anio = $request->input('anio'))   $query->where('anio', (int) $anio);
        if ($mes  = $request->input('mes'))    $query->where('mes',  (int) $mes);

        $planillas = $query->with('lineas')->orderByDesc('anio')->orderByDesc('mes')->orderByDesc('id')->get();

        $data = $planillas->map(function ($p) {
            $arr = $p->toArray();
            unset($arr['lineas']);
            $arr['lineas_count']      = $p->lineas->count();
            $arr['total_honorarios']  = round((float) $p->lineas->sum('monto_honorario'), 2);
            $arr['total_neto']        = round((float) $p->lineas->sum('liquido'), 2);
            return $arr;
        });

        return response()->json(['success' => true, 'data' => $data]);
    }

    // ─── Detalle ─────────────────────────────────────────────────────────────

    /**
     * GET /api/rrhh/planillas-sp/{id}
     */
    public function show(int $id): JsonResponse
    {
        $planilla = PlanillaSP::with('lineas')->findOrFail($id);
        return response()->json(['success' => true, 'data' => $planilla]);
    }

    // ─── Crear planilla ───────────────────────────────────────────────────────

    /**
     * POST /api/rrhh/planillas-sp
     */
    public function store(Request $request): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request) {
            $validated = $request->validate([
                'anio'        => 'required|integer|min:2020|max:2099',
                'mes'         => 'required|integer|min:1|max:12',
                'quincena'    => 'nullable|integer|in:1,2',
                'descripcion' => 'nullable|string|max:200',
                'sucursal_id' => 'nullable|integer',
            ]);

            $planilla = PlanillaSP::create([
                'anio'        => (int) $validated['anio'],
                'mes'         => (int) $validated['mes'],
                'quincena'    => isset($validated['quincena']) ? (int) $validated['quincena'] : null,
                'descripcion' => $validated['descripcion'] ?? null,
                'sucursal_id' => isset($validated['sucursal_id']) ? (int) $validated['sucursal_id'] : null,
                'estado'      => 'borrador',
                'creado_por'  => Auth::id(),
            ]);

            return response()->json(['success' => true, 'data' => $planilla], 201);
        });
    }

    // ─── Cargar nuevo ingreso ─────────────────────────────────────────────────

    /**
     * POST /api/rrhh/planillas-sp/{id}/cargar-nuevo-ingreso
     *
     * Busca empleados con confirmacion='se_presento' en ingresos_personal cuya
     * fecha_ingreso cae dentro del período de 30 días de SP que toca esta quincena,
     * Recalcula las líneas de nuevo ingreso: elimina las existentes cargadas automáticamente
     * y las recrea con monto proporcional: salario_base/30 × días trabajados en la quincena.
     * Empleados ya presentes en la planilla se omiten.
     */
    public function cargarNuevoIngreso(int $id): JsonResponse
    {
        return $this->captureAndRespond(request(), function () use ($id) {
            $planilla = PlanillaSP::findOrFail($id);

            if ($planilla->estado !== 'borrador') {
                return response()->json(['success' => false, 'message' => 'Solo se puede cargar en planillas en borrador.'], 422);
            }

            if (!$planilla->quincena) {
                return response()->json(['success' => false, 'message' => 'La planilla no tiene quincena definida. Elimínala y crea una nueva con quincena.'], 422);
            }

            [$fechaInicioQ, $fechaFinQ] = $this->rangoQuincena(
                (int) $planilla->anio,
                (int) $planilla->mes,
                (int) $planilla->quincena
            );

            // Un empleado en SP de 30 días cae en esta quincena si:
            //   fecha_ingreso ≤ fin quincena  (ya empezó)
            //   fecha_ingreso ≥ inicio quincena - 30 días  (el período aún no terminó)
            $cutoff = Carbon::parse($fechaInicioQ)->subDays(30)->toDateString();

            $query = DB::connection('rrhh')
                ->table('ingresos_personal as ip')
                ->where('ip.confirmacion', 'se_presento')
                ->where('ip.fecha_ingreso', '>=', $cutoff)
                ->where('ip.fecha_ingreso', '<=', $fechaFinQ)
                ->select('ip.empleado_id', 'ip.fecha_ingreso',
                         'ip.empleado_nombre', 'ip.cargo_nombre', 'ip.sucursal_nombre')
                ->groupBy('ip.empleado_id', 'ip.fecha_ingreso',
                          'ip.empleado_nombre', 'ip.cargo_nombre', 'ip.sucursal_nombre');

            // Filtrar por sucursal si la planilla tiene una
            if ($planilla->sucursal_id) {
                $empIds = DB::connection('pgsql')
                    ->table('empleados')
                    ->where('sucursal_id', $planilla->sucursal_id)
                    ->pluck('id');
                $query->whereIn('ip.empleado_id', $empIds);
            }

            $ingresos = $query->get();
            // Quien ya pasó a Salarios en esta quincena no se paga por honorarios
            $conSal = $this->conSalariosEnPeriodo($fechaInicioQ, $fechaFinQ);
            $ingresos = $ingresos->reject(fn ($i) => in_array((int) $i->empleado_id, $conSal, true))->values();

            // No cargar a quien salió (renuncia, despido o abandono) antes de iniciar la quincena
            if ($ingresos->isNotEmpty()) {
                $salieronAntes = DB::connection('rrhh')->table('desvinculaciones')
                    ->whereIn('empleado_id', $ingresos->pluck('empleado_id')->map(fn ($v) => (string) $v)->all())
                    ->whereNotIn('estado', ['pendiente_gerencia_ops', 'pendiente_rrhh', 'retractada', 'rechazado'])
                    ->where('fecha_efectiva', '<', $fechaInicioQ)
                    ->pluck('empleado_id')->map(fn ($v) => (int) $v)->all();
                $ingresos = $ingresos->reject(fn ($i) => in_array((int) $i->empleado_id, $salieronAntes, true))->values();
            }

            if ($ingresos->isEmpty()) {
                return response()->json([
                    'success' => true,
                    'message' => 'No se encontraron empleados de nuevo ingreso para este período.',
                    'agregados' => 0,
                ]);
            }

            // Obtener salario_base de cada empleado
            $empIds = $ingresos->pluck('empleado_id')->unique()->values()->all();

            // fecha_fin_estimada de periodos_prueba para capear los días SP correctamente
            // (el empleado solo cobra SP hasta que termina su periodo, no hasta fin quincena)
            $fechaFinPruebaMap = DB::connection('rrhh')
                ->table('periodos_prueba')
                ->whereIn('empleado_id', $empIds)
                ->pluck('fecha_fin_estimada', 'empleado_id');

            // Desvinculaciones aprobadas en o antes del fin de quincena (capean finEfectiva)
            $desvinculacionMap = DB::connection('rrhh')
                ->table('desvinculaciones')
                ->whereIn('empleado_id', $empIds)
                ->where('estado', 'aprobado')
                ->where('fecha_efectiva', '<=', $fechaFinQ)
                ->orderBy('fecha_efectiva')
                ->pluck('fecha_efectiva', 'empleado_id');

            $empleados = DB::connection('pgsql')
                ->table('empleados')
                ->whereIn('id', $empIds)
                ->select('id', 'salario_base', 'nombres', 'apellidos')
                ->get()
                ->keyBy('id');

            $inicioQ = Carbon::parse($fechaInicioQ);
            $finQ    = Carbon::parse($fechaFinQ);
            $diasQ   = $this->dias30($inicioQ, $finQ); // 15 para Q1, variable para Q2

            // Permisos e incapacidades del período de pago
            $diasPermisoMap     = $this->getPermisosMapSP($empIds, $inicioQ, $finQ);
            $diasIncapacidadMap = $this->getIncapacidadesMapSP($empIds, $inicioQ, $finQ);

            // Control de horarios: período de trabajo para extras/nocturnas/feriadas
            [$trabDesdeNI, $trabHastaNI] = $this->periodoTrabajo(
                (int) $planilla->anio, (int) $planilla->mes, (int) $planilla->quincena
            );
            $horasExtrasNI   = $this->getHorasExtrasMapSP($empIds, $trabDesdeNI, $trabHastaNI);
            $nocturnidadesNI = $this->getNocturnidadesMapSP($empIds, $trabDesdeNI, $trabHastaNI);
            $feriadasNI      = $this->getFeriadasMapSP($empIds, $trabDesdeNI, $trabHastaNI);

            // IDs de empleados de nuevo ingreso en el período (para borrar solo esas líneas al recalcular)
            $empIdsIngreso = DB::connection('rrhh')
                ->table('ingresos_personal')
                ->where('confirmacion', 'se_presento')
                ->where('fecha_ingreso', '>=', $cutoff)
                ->where('fecha_ingreso', '<=', $fechaFinQ)
                ->pluck('empleado_id')
                ->toArray();

            DB::connection('rrhh')->beginTransaction();
            try {
                // Solo eliminar líneas de nuevo ingreso previas para recalcular
                // sin afectar las líneas de honorarios regulares cargadas via cargarHonorarios
                // Solo las de quienes se vuelven a agregar: a quien ya no califica (p. ej. dado de baja)
                // no se le borra la línea que ya tenía.
                $aReagregar = array_values(array_intersect($empIdsIngreso, $ingresos->pluck('empleado_id')->all()));
                if (!empty($aReagregar)) {
                    PlanillaSPLinea::where('planilla_sp_id', $id)
                        ->whereIn('empleado_id', $aReagregar)
                        ->delete();
                }

                $agregados = 0;
                foreach ($ingresos as $ing) {
                    $emp = $empleados[$ing->empleado_id] ?? null;
                    $salarioBase = $emp ? (float) $emp->salario_base : 0;

                    // Días del período: desde la fecha de ingreso (o inicio Q si ingresó antes)
                    // hasta el fin del periodo de prueba (o fin Q si termina después)
                    $fechaIng        = Carbon::parse($ing->fecha_ingreso);
                    $inicioEfectiva  = $fechaIng->gt($inicioQ) ? $fechaIng->copy() : $inicioQ->copy();
                    if ($this->noPagadoEnAnterior($planilla, (int) $ing->empleado_id, $fechaIng)) {
                        $inicioEfectiva = $fechaIng->copy(); // ingresó en la quincena anterior y no se le pagó
                    }
                    $fechaFinPrueba  = isset($fechaFinPruebaMap[$ing->empleado_id])
                        ? Carbon::parse($fechaFinPruebaMap[$ing->empleado_id])
                        : $finQ;
                    $finEfectiva     = $fechaFinPrueba->lt($finQ) ? $fechaFinPrueba : $finQ;

                    // Capear por desvinculación si el empleado fue desvinculado en el período
                    if (isset($desvinculacionMap[$ing->empleado_id])) {
                        $fechaDesv = Carbon::parse($desvinculacionMap[$ing->empleado_id]);
                        if ($fechaDesv->lt($finEfectiva)) {
                            $finEfectiva = $fechaDesv->copy();
                        }
                    }

                    $diasPeriodo     = $this->dias30($inicioEfectiva, $finEfectiva);

                    if ($diasPeriodo <= 0) continue; // salió antes de trabajar en esta quincena

                    // Descontar permisos e incapacidades
                    $diasPermiso      = min($diasPermisoMap[$ing->empleado_id] ?? 0, $diasPeriodo);
                    $diasIncapacidad  = min($diasIncapacidadMap[$ing->empleado_id] ?? 0, $diasPeriodo - $diasPermiso);
                    $diasTrabajados   = max(0, $diasPeriodo - $diasPermiso - $diasIncapacidad);

                    $diferir = \App\Services\RRHH\PlanillaSalariosService::difiereHorasPrueba($ing->fecha_ingreso ?? null);
                    $hrsExt = $diferir ? 0.0 : (float) ($horasExtrasNI[$ing->empleado_id] ?? 0);
                    $hrsNoc = $diferir ? 0.0 : (float) ($nocturnidadesNI[$ing->empleado_id] ?? 0);
                    $hrsFer = (float) ($feriadasNI[$ing->empleado_id] ?? 0);
                    $montos = $this->calcularMontos($salarioBase, $diasTrabajados, $hrsExt, $hrsNoc, $hrsFer);

                    $nombre = $emp
                        ? trim($emp->nombres . ' ' . $emp->apellidos)
                        : $ing->empleado_nombre;

                    $desc = 'Honorarios SP - ' . $ing->cargo_nombre . ' (' . $ing->fecha_ingreso . ')';
                    if ($diasPeriodo < $diasQ) {
                        $desc .= " — {$diasPeriodo} días en período";
                    }
                    if ($diasPermiso > 0 || $diasIncapacidad > 0) {
                        $desc .= " ({$diasTrabajados} trabajados)";
                    }

                    PlanillaSPLinea::create([
                        'planilla_sp_id'       => $id,
                        'empleado_id'          => $ing->empleado_id,
                        'nombre'               => $nombre,
                        'descripcion_servicio' => $desc,
                        'dias_periodo'         => $diasPeriodo,
                        'dias_permiso'         => $diasPermiso,
                        'dias_incapacidad'     => $diasIncapacidad,
                        'dias_trabajados'      => $diasTrabajados,
                        'salario_base'         => $salarioBase,
                        'monto_honorario'      => $montos['montoHonorario'],
                        'hrs_ext_diurnas'      => $hrsExt,
                        'hrs_nocturnas'        => $hrsNoc,
                        'hrs_feriadas'         => $hrsFer,
                        'monto_hrs_ext'        => $montos['montoExt'],
                        'monto_hrs_noc'        => $montos['montoNoc'],
                        'monto_hrs_fer'        => $montos['montoFer'],
                        'total_ingresos'       => $montos['totalIngresos'],
                        'retencion_isr'        => $montos['retencion'],
                        'liquido'              => $montos['liquido'],
                    ]);
                    $agregados++;
                }

                $this->recalcularTotales($planilla);
                DB::connection('rrhh')->commit();
            } catch (\Throwable $e) {
                DB::connection('rrhh')->rollBack();
                throw $e;
            }

            return response()->json([
                'success'  => true,
                'message'  => "Se agregaron {$agregados} empleado(s) de nuevo ingreso.",
                'agregados' => $agregados,
                'data'     => $planilla->fresh()->load('lineas'),
            ]);
        });
    }

    // ─── Cerrar ───────────────────────────────────────────────────────────────

    /**
     * PUT /api/rrhh/planillas-sp/{id}/cerrar
     */
    public function cerrar(int $id): JsonResponse
    {
        return $this->captureAndRespond(request(), function () use ($id) {
            $planilla = PlanillaSP::findOrFail($id);

            if ($planilla->estado !== 'borrador') {
                return response()->json(['success' => false, 'message' => 'Solo se puede cerrar una planilla SP en borrador.'], 422);
            }

            $planilla->update(['estado' => 'cerrada']);

            return response()->json(['success' => true, 'message' => 'Planilla SP cerrada.', 'data' => $planilla->fresh()]);
        });
    }

    // ─── Eliminar planilla ────────────────────────────────────────────────────

    /**
     * DELETE /api/rrhh/planillas-sp/{id}
     */
    public function destroy(int $id): JsonResponse
    {
        return $this->captureAndRespond(request(), function () use ($id) {
            $planilla = PlanillaSP::findOrFail($id);

            if ($planilla->estado !== 'borrador') {
                return response()->json(['success' => false, 'message' => 'Solo se pueden eliminar planillas SP en borrador.'], 422);
            }

            $planilla->delete();
            return response()->json(['success' => true, 'message' => 'Planilla SP eliminada.']);
        });
    }

    // ─── Líneas CRUD ─────────────────────────────────────────────────────────

    /**
     * POST /api/rrhh/planillas-sp/{id}/lineas
     * Agrega un prestador de servicios a la planilla.
     */
    public function storeLinea(int $id, Request $request): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($id, $request) {
            $planilla = PlanillaSP::findOrFail($id);

            if ($planilla->estado !== 'borrador') {
                return response()->json(['success' => false, 'message' => 'Solo se pueden agregar líneas a planillas SP en borrador.'], 422);
            }

            if ($request->filled('empleado_id')) {
                return $this->storeLineaEmpleado($planilla, $request);
            }

            $validated = $request->validate([
                'nombre'              => 'required|string|max:150',
                'nit'                 => 'nullable|string|max:20',
                'descripcion_servicio'=> 'nullable|string|max:200',
                'monto_honorario'     => 'required|numeric|min:0.01',
                'notas'               => 'nullable|string',
            ]);

            $monto     = round((float) $validated['monto_honorario'], 2);
            $retencion = round($monto * self::RETENCION_ISR_PCT, 2);
            $liquido   = round($monto - $retencion, 2);

            DB::connection('rrhh')->beginTransaction();
            try {
                $linea = PlanillaSPLinea::create([
                    'planilla_sp_id'       => $id,
                    'nombre'               => $validated['nombre'],
                    'nit'                  => $validated['nit'] ?? null,
                    'descripcion_servicio' => $validated['descripcion_servicio'] ?? null,
                    'monto_honorario'      => $monto,
                    'retencion_isr'        => $retencion,
                    'liquido'              => $liquido,
                    'notas'                => $validated['notas'] ?? null,
                ]);

                $this->recalcularTotales($planilla);
                DB::connection('rrhh')->commit();
            } catch (\Throwable $e) {
                DB::connection('rrhh')->rollBack();
                throw $e;
            }

            return response()->json(['success' => true, 'data' => $linea], 201);
        });
    }

    /**
     * Agrega a un empleado del portal (activo o dado de baja) con sus días y horas,
     * calculado con su salario base. Para casos que la carga automática no trae.
     */
    private function storeLineaEmpleado(PlanillaSP $planilla, Request $request): JsonResponse
    {
        $v = $request->validate([
            'empleado_id'     => 'required|integer',
            'dias_trabajados' => 'required|numeric|min:0|max:31',
            'hrs_ext_diurnas' => 'nullable|numeric|min:0',
            'hrs_nocturnas'   => 'nullable|numeric|min:0',
            'hrs_feriadas'    => 'nullable|numeric|min:0',
            'notas'           => 'nullable|string',
        ]);

        if (PlanillaSPLinea::where('planilla_sp_id', $planilla->id)->where('empleado_id', $v['empleado_id'])->exists()) {
            return response()->json(['success' => false, 'message' => 'El empleado ya está en esta planilla.'], 422);
        }

        $emp = DB::connection('pgsql')->table('empleados as e')
            ->leftJoin('cargos as c', 'c.id', '=', 'e.cargo_id')
            ->where('e.id', $v['empleado_id'])
            ->first(['e.id', 'e.nombres', 'e.apellidos', 'e.salario_base', 'c.nombre as cargo_nombre']);
        if (!$emp) {
            return response()->json(['success' => false, 'message' => 'Empleado no encontrado.'], 404);
        }

        $dias = (float) $v['dias_trabajados'];
        $he = (float) ($v['hrs_ext_diurnas'] ?? 0);
        $hn = (float) ($v['hrs_nocturnas'] ?? 0);
        $hf = (float) ($v['hrs_feriadas'] ?? 0);
        $m = $this->calcularMontos((float) $emp->salario_base, $dias, $he, $hn, $hf);

        DB::connection('rrhh')->beginTransaction();
        try {
            $linea = PlanillaSPLinea::create([
                'planilla_sp_id'       => $planilla->id,
                'empleado_id'          => $emp->id,
                'nombre'               => trim($emp->apellidos . ', ' . $emp->nombres),
                'descripcion_servicio' => $emp->cargo_nombre ? 'Honorarios SP — ' . $emp->cargo_nombre : 'Honorarios',
                'dias_periodo'         => $dias,
                'dias_permiso'         => 0,
                'dias_incapacidad'     => 0,
                'dias_trabajados'      => $dias,
                'salario_base'         => $emp->salario_base,
                'monto_honorario'      => $m['montoHonorario'],
                'hrs_ext_diurnas'      => $he,
                'hrs_nocturnas'        => $hn,
                'hrs_feriadas'         => $hf,
                'monto_hrs_ext'        => $m['montoExt'],
                'monto_hrs_noc'        => $m['montoNoc'],
                'monto_hrs_fer'        => $m['montoFer'],
                'total_ingresos'       => $m['totalIngresos'],
                'retencion_isr'        => $m['retencion'],
                'liquido'              => $m['liquido'],
                'notas'                => $v['notas'] ?? 'Agregado manualmente',
            ]);
            $this->recalcularTotales($planilla);
            DB::connection('rrhh')->commit();
        } catch (\Throwable $e) {
            DB::connection('rrhh')->rollBack();
            throw $e;
        }

        return response()->json(['success' => true, 'data' => $linea], 201);
    }

    /**
     * PUT /api/rrhh/planillas-sp/{id}/lineas/{lineaId}
     */
    public function updateLinea(int $id, int $lineaId, Request $request): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($id, $lineaId, $request) {
            $planilla = PlanillaSP::findOrFail($id);

            if ($planilla->estado !== 'borrador') {
                return response()->json(['success' => false, 'message' => 'No se puede editar una planilla SP cerrada.'], 422);
            }

            $linea = PlanillaSPLinea::where('planilla_sp_id', $id)->findOrFail($lineaId);

            $validated = $request->validate([
                'nombre'              => 'sometimes|string|max:150',
                'nit'                 => 'nullable|string|max:20',
                'descripcion_servicio'=> 'nullable|string|max:200',
                'monto_honorario'     => 'sometimes|numeric|min:0',
                'dias_trabajados'     => 'nullable|integer|min:0',
                'hrs_ext_diurnas'     => 'nullable|numeric|min:0',
                'hrs_nocturnas'       => 'nullable|numeric|min:0',
                'hrs_feriadas'        => 'nullable|numeric|min:0',
                'notas'               => 'nullable|string',
            ]);

            // Recalcular montos si cambia el honorario o algún tipo de horas
            $recalcHoras = isset($validated['monto_honorario'])
                || isset($validated['hrs_ext_diurnas'])
                || isset($validated['hrs_nocturnas'])
                || isset($validated['hrs_feriadas']);

            if ($recalcHoras) {
                $salarioBase = (float) ($linea->salario_base ?? 0);
                $hrsExt = (float) ($validated['hrs_ext_diurnas'] ?? $linea->hrs_ext_diurnas ?? 0);
                $hrsNoc = (float) ($validated['hrs_nocturnas']   ?? $linea->hrs_nocturnas   ?? 0);
                $hrsFer = (float) ($validated['hrs_feriadas']    ?? $linea->hrs_feriadas    ?? 0);
                $dias   = (int)   ($validated['dias_trabajados'] ?? $linea->dias_trabajados ?? 0);

                // Si viene monto_honorario explícito, usarlo directamente sin recalcular base
                if (isset($validated['monto_honorario'])) {
                    $montoHon = round((float) $validated['monto_honorario'], 2);
                    $tarifaHora = $salarioBase > 0 ? $salarioBase / 30.0 / 8.0 : 0;
                    $montoExt = round($tarifaHora * self::FACTOR_EXT_DIURNA * $hrsExt, 2);
                    $montoNoc = round($tarifaHora * self::FACTOR_NOCTURNAS  * $hrsNoc, 2);
                    $montoFer = round($tarifaHora * self::FACTOR_FERIADAS   * $hrsFer, 2);
                    $total    = round($montoHon + $montoExt + $montoNoc + $montoFer, 2);
                } else {
                    $montos   = $this->calcularMontos($salarioBase, $dias, $hrsExt, $hrsNoc, $hrsFer);
                    $montoHon = $montos['montoHonorario'];
                    $montoExt = $montos['montoExt'];
                    $montoNoc = $montos['montoNoc'];
                    $montoFer = $montos['montoFer'];
                    $total    = $montos['totalIngresos'];
                }
                $validated['monto_honorario'] = $montoHon;
                $validated['hrs_ext_diurnas'] = $hrsExt;
                $validated['hrs_nocturnas']   = $hrsNoc;
                $validated['hrs_feriadas']    = $hrsFer;
                $validated['monto_hrs_ext']   = $montoExt;
                $validated['monto_hrs_noc']   = $montoNoc;
                $validated['monto_hrs_fer']   = $montoFer;
                $validated['total_ingresos']  = $total;
                $validated['retencion_isr']   = round($total * self::RETENCION_ISR_PCT, 2);
                $validated['liquido']         = round($total - $validated['retencion_isr'], 2);
            }

            DB::connection('rrhh')->beginTransaction();
            try {
                $linea->update($validated);
                $this->recalcularTotales($planilla);
                DB::connection('rrhh')->commit();
            } catch (\Throwable $e) {
                DB::connection('rrhh')->rollBack();
                throw $e;
            }

            return response()->json(['success' => true, 'data' => $linea->fresh()]);
        });
    }

    /**
     * DELETE /api/rrhh/planillas-sp/{id}/lineas/{lineaId}
     */
    public function destroyLinea(int $id, int $lineaId): JsonResponse
    {
        return $this->captureAndRespond(request(), function () use ($id, $lineaId) {
            $planilla = PlanillaSP::findOrFail($id);

            if ($planilla->estado !== 'borrador') {
                return response()->json(['success' => false, 'message' => 'No se puede eliminar líneas de una planilla SP cerrada.'], 422);
            }

            $deleted = PlanillaSPLinea::where('planilla_sp_id', $id)->where('id', $lineaId)->delete();

            if (!$deleted) {
                return response()->json(['success' => false, 'message' => 'Línea no encontrada.'], 404);
            }

            $this->recalcularTotales($planilla);

            return response()->json(['success' => true, 'message' => 'Línea eliminada.']);
        });
    }

    /**
     * POST /rrhh/planillas-sp/{id}/horas-brilo — horas extras y nocturnas desde el reporte de BRILO.
     * Los días siguen siendo los del portal; la línea queda marcada y el recálculo conserva estas horas.
     */
    public function horasBrilo(Request $request, int $id): JsonResponse
    {
        $request->validate(['archivo' => 'required|file|max:10240']);
        $planilla = PlanillaSP::findOrFail($id);
        if ($planilla->estado !== 'borrador') {
            return response()->json(['success' => false, 'message' => 'Solo se puede en planillas SP en borrador.'], 422);
        }
        [$brilo, $error] = \App\Services\RRHH\HorasBriloParser::leer($request->file('archivo'));
        if ($error) return response()->json(['success' => false, 'message' => $error], 422);

        $lineas  = PlanillaSPLinea::where('planilla_sp_id', $id)->whereNotNull('empleado_id')->get();
        $codigos = DB::connection('pgsql')->table('empleados')->whereIn('id', $lineas->pluck('empleado_id'))->pluck('codigo', 'id');

        $aplicadas = 0; $cambiaron = []; $vistos = [];
        DB::connection('rrhh')->transaction(function () use ($lineas, $codigos, $brilo, &$aplicadas, &$cambiaron, &$vistos) {
            foreach ($lineas as $l) {
                $cod = ltrim((string) ($codigos[$l->empleado_id] ?? ''), '0');
                if ($cod === '' || !isset($brilo[$cod])) continue;
                $vistos[$cod] = true;
                $ext = $brilo[$cod]['ext']; $noct = $brilo[$cod]['noct'];
                if (abs((float) $l->hrs_ext_diurnas - $ext) > 0.001 || abs((float) $l->hrs_nocturnas - $noct) > 0.001) {
                    $cambiaron[] = ['codigo' => $cod, 'extras_portal' => (float) $l->hrs_ext_diurnas, 'extras_brilo' => $ext,
                                    'nocturnas_portal' => (float) $l->hrs_nocturnas, 'nocturnas_brilo' => $noct];
                }
                $this->aplicarHorasLineaSP($l, $ext, $noct);
                $aplicadas++;
            }
        });
        $this->recalcularTotales($planilla);

        $portal = $lineas->map(fn ($l) => ltrim((string) ($codigos[$l->empleado_id] ?? ''), '0'))->filter()->all();
        $soloBrilo  = array_values(array_diff(array_keys($brilo), $portal));
        $soloPortal = array_values(array_diff($portal, array_keys($vistos)));
        sort($soloBrilo); sort($soloPortal);

        return response()->json([
            'success'     => true,
            'message'     => "Horas de BRILO aplicadas a $aplicadas prestador(es); " . count($cambiaron) . ' con horas distintas a las de horarios.',
            'aplicadas'   => $aplicadas,
            'cambiaron'   => $cambiaron,
            'solo_brilo'  => $soloBrilo,
            'solo_portal' => $soloPortal,
        ]);
    }

    /** Pone horas extras/nocturnas en una línea SP conservando su honorario (días) y las feriadas. */
    private function aplicarHorasLineaSP(PlanillaSPLinea $l, float $ext, float $noct): void
    {
        $tarifaHora = (float) $l->salario_base > 0 ? (float) $l->salario_base / 30.0 / 8.0 : 0;
        $montoExt = round($tarifaHora * self::FACTOR_EXT_DIURNA * $ext, 2);
        $montoNoc = round($tarifaHora * self::FACTOR_NOCTURNAS * $noct, 2);
        $total    = round((float) $l->monto_honorario + $montoExt + $montoNoc + (float) $l->monto_hrs_fer, 2);
        $ret      = round($total * self::RETENCION_ISR_PCT, 2);
        $l->update([
            'hrs_ext_diurnas' => $ext, 'hrs_nocturnas' => $noct,
            'monto_hrs_ext' => $montoExt, 'monto_hrs_noc' => $montoNoc,
            'total_ingresos' => $total, 'retencion_isr' => $ret, 'liquido' => round($total - $ret, 2),
            'horas_brilo' => true,
        ]);
    }

    // ─── Recalcular SP (honorarios + nuevo ingreso + totales) ────────────────

    /**
     * POST /api/rrhh/planillas-sp/{id}/recalcular
     *
     * Elimina todas las líneas autogeneradas (con empleado_id), luego recarga:
     *   1. Empleados con tipo_planilla = 'honorarios'
     *   2. Empleados de nuevo ingreso (ingresos_personal + periodos_prueba)
     * Las líneas manuales (sin empleado_id) se conservan.
     */
    public function recalcular(int $id): JsonResponse
    {
        return $this->captureAndRespond(request(), function () use ($id) {
            $planilla = PlanillaSP::findOrFail($id);

            if ($planilla->estado !== 'borrador') {
                return response()->json(['success' => false, 'message' => 'Solo se puede recalcular en planillas en borrador.'], 422);
            }

            if (!$planilla->quincena) {
                return response()->json(['success' => false, 'message' => 'La planilla no tiene quincena definida. Elimínala y crea una nueva con quincena.'], 422);
            }

            [$fechaInicioQ, $fechaFinQ] = $this->rangoQuincena(
                (int) $planilla->anio,
                (int) $planilla->mes,
                (int) $planilla->quincena
            );

            $inicioQ = Carbon::parse($fechaInicioQ);
            $finQ    = Carbon::parse($fechaFinQ);
            $diasQ   = $this->dias30($inicioQ, $finQ);
            [$trabDesde, $trabHasta] = $this->periodoTrabajo((int) $planilla->anio, (int) $planilla->mes, (int) $planilla->quincena);

            DB::connection('rrhh')->beginTransaction();
            try {
                // Horas tomadas del reporte de BRILO: se conservan tras el recálculo
                $horasBrilo = PlanillaSPLinea::where('planilla_sp_id', $id)->whereNotNull('empleado_id')->where('horas_brilo', true)
                    ->get(['empleado_id', 'hrs_ext_diurnas', 'hrs_nocturnas'])->keyBy('empleado_id');

                // ── 1. Borrar todas las líneas autogeneradas ──────────────────
                PlanillaSPLinea::where('planilla_sp_id', $id)
                    ->whereNotNull('empleado_id')
                    ->delete();

                $agregadosHonorarios = 0;
                $agregadosIngreso    = 0;

                // ── 2. Cargar empleados tipo Honorarios ───────────────────────
                $honorariosIds = DB::table('empleado_tipo_planilla as etp')
                    ->join('tipo_planilla as tp', 'tp.id', '=', 'etp.tipo_planilla_id')
                    ->where('tp.slug', 'honorarios')
                    ->where('etp.fecha_inicio', '<=', $fechaFinQ)
                    ->where(function ($q) use ($fechaInicioQ) {
                        $q->whereNull('etp.fecha_fin')
                          ->orWhere('etp.fecha_fin', '>=', $fechaInicioQ);
                    })
                    ->pluck('etp.empleado_id')
                    // Quien pasa a Salarios en esta quincena cobra la quincena completa allá: no va en honorarios
                    ->diff($this->conSalariosEnPeriodo($fechaInicioQ, $fechaFinQ))->values();

                $empleadosHon = DB::connection('pgsql')
                    ->table('empleados as e')
                    ->leftJoin('cargos as c', 'c.id', '=', 'e.cargo_id')
                    ->whereIn('e.id', $honorariosIds)
                    // Activos, o dados de baja dentro de la quincena (es su última planilla)
                    ->where(fn ($q) => $q->where('e.activo', true)->orWhereIn('e.id', $this->salieronEnPeriodo($fechaInicioQ, $fechaFinQ)))
                    ->where('e.estado_contrato', '!=', 'suspendido')
                    ->when($planilla->sucursal_id, fn($q) => $q->where('e.sucursal_id', $planilla->sucursal_id))
                    ->select('e.id', 'e.nombres', 'e.apellidos', 'e.salario_base', 'e.fecha_ingreso', 'c.nombre as cargo_nombre')
                    ->get();

                // Desvinculaciones mid-período para honorarios regulares (proration)
                $empIdsHon = $empleadosHon->pluck('id')->all();
                $desvinculacionMapHon = $empIdsHon ? DB::connection('rrhh')
                    ->table('desvinculaciones')
                    ->whereIn('empleado_id', $empIdsHon)
                    ->where('estado', 'aprobado')
                    ->where('fecha_efectiva', '>=', $fechaInicioQ)
                    ->where('fecha_efectiva', '<=', $fechaFinQ)
                    ->orderBy('fecha_efectiva')
                    ->pluck('fecha_efectiva', 'empleado_id') : collect();

                // Control de horarios: extras, nocturnas, feriadas del período de trabajo
                $horasExtrasMapHon   = $empIdsHon ? $this->getHorasExtrasMapSP($empIdsHon, $trabDesde, $trabHasta) : [];
                $nocturnidadesMapHon = $empIdsHon ? $this->getNocturnidadesMapSP($empIdsHon, $trabDesde, $trabHasta) : [];
                $feriadasMapHon      = $empIdsHon ? $this->getFeriadasMapSP($empIdsHon, $trabDesde, $trabHasta) : [];
                // Permisos e incapacidades del período de pago
                $permisosMapHon      = $empIdsHon ? $this->getPermisosMapSP($empIdsHon, $inicioQ, $finQ) : [];
                $incapacidadesMapHon = $empIdsHon ? $this->getIncapacidadesMapSP($empIdsHon, $inicioQ, $finQ) : [];

                foreach ($empleadosHon as $emp) {
                    $nombre   = trim($emp->apellidos . ', ' . $emp->nombres);
                    $descServ = $emp->cargo_nombre ? 'Honorarios SP — ' . $emp->cargo_nombre : 'Honorarios';

                    // Inicio efectivo: fecha_ingreso si es posterior al inicio de la quincena
                    $inicioEfectiva = $inicioQ->copy();
                    if ($emp->fecha_ingreso) {
                        $fechaIng = Carbon::parse($emp->fecha_ingreso);
                        if ($fechaIng->gt($inicioQ)) {
                            $inicioEfectiva = $fechaIng->copy();
                        }
                    }

                    // Fin efectivo: fin de quincena o fecha de desvinculación
                    $finEfectiva = $finQ->copy();
                    if (isset($desvinculacionMapHon[$emp->id])) {
                        $fechaDesv = Carbon::parse($desvinculacionMapHon[$emp->id]);
                        if ($fechaDesv->lt($finEfectiva)) {
                            $finEfectiva = $fechaDesv->copy();
                        }
                    }

                    $diasPeriodo = $this->dias30($inicioEfectiva, $finEfectiva);

                    if ($diasPeriodo <= 0) continue; // salió antes de trabajar en esta quincena

                    if ($diasPeriodo < $diasQ) {
                        $descServ .= " — {$diasPeriodo} días en período";
                    }

                    $diasPermiso      = min($permisosMapHon[$emp->id] ?? 0, $diasPeriodo);
                    $diasIncapacidad  = min($incapacidadesMapHon[$emp->id] ?? 0, $diasPeriodo - $diasPermiso);
                    $diasTrabajados   = max(0, $diasPeriodo - $diasPermiso - $diasIncapacidad);

                    $hrsExt = (float) ($horasExtrasMapHon[$emp->id] ?? 0);
                    $hrsNoc = (float) ($nocturnidadesMapHon[$emp->id] ?? 0);
                    $hrsFer = (float) ($feriadasMapHon[$emp->id] ?? 0);
                    $montos = $this->calcularMontos((float) $emp->salario_base, $diasTrabajados, $hrsExt, $hrsNoc, $hrsFer);

                    PlanillaSPLinea::create([
                        'planilla_sp_id'       => $id,
                        'empleado_id'          => $emp->id,
                        'nombre'               => $nombre,
                        'descripcion_servicio' => $descServ,
                        'dias_periodo'         => $diasPeriodo,
                        'dias_permiso'         => $diasPermiso,
                        'dias_incapacidad'     => $diasIncapacidad,
                        'dias_trabajados'      => $diasTrabajados,
                        'salario_base'         => (float) $emp->salario_base,
                        'monto_honorario'      => $montos['montoHonorario'],
                        'hrs_ext_diurnas'      => $hrsExt,
                        'hrs_nocturnas'        => $hrsNoc,
                        'hrs_feriadas'         => $hrsFer,
                        'monto_hrs_ext'        => $montos['montoExt'],
                        'monto_hrs_noc'        => $montos['montoNoc'],
                        'monto_hrs_fer'        => $montos['montoFer'],
                        'total_ingresos'       => $montos['totalIngresos'],
                        'retencion_isr'        => $montos['retencion'],
                        'liquido'              => $montos['liquido'],
                    ]);
                    $agregadosHonorarios++;
                }

                // ── 3. Cargar empleados de nuevo ingreso ──────────────────────
                $cutoff = $inicioQ->copy()->subDays(30)->toDateString();

                // IDs de honorarios ya cargados (para no duplicar si alguien está en ambas fuentes)
                $yaPresentes = PlanillaSPLinea::where('planilla_sp_id', $id)
                    ->whereNotNull('empleado_id')
                    ->pluck('empleado_id')
                    ->all();

                $queryIng = DB::connection('rrhh')
                    ->table('ingresos_personal as ip')
                    ->where('ip.confirmacion', 'se_presento')
                    ->where('ip.fecha_ingreso', '>=', $cutoff)
                    ->where('ip.fecha_ingreso', '<=', $fechaFinQ)
                    ->whereNotIn('ip.empleado_id', $yaPresentes)
                    ->select('ip.empleado_id', 'ip.fecha_ingreso',
                             'ip.empleado_nombre', 'ip.cargo_nombre', 'ip.sucursal_nombre')
                    ->groupBy('ip.empleado_id', 'ip.fecha_ingreso',
                              'ip.empleado_nombre', 'ip.cargo_nombre', 'ip.sucursal_nombre');

                if ($planilla->sucursal_id) {
                    $empIdsSuc = DB::connection('pgsql')
                        ->table('empleados')
                        ->where('sucursal_id', $planilla->sucursal_id)
                        ->pluck('id');
                    $queryIng->whereIn('ip.empleado_id', $empIdsSuc);
                }

                $ingresos = $queryIng->get();
                // Quien ya pasó a Salarios en esta quincena no se paga por honorarios
                $conSalR = $this->conSalariosEnPeriodo($fechaInicioQ, $fechaFinQ);
                $ingresos = $ingresos->reject(fn ($i) => in_array((int) $i->empleado_id, $conSalR, true))->values();

                // No cargar a quien salió (renuncia, despido o abandono) antes de iniciar la quincena
                if ($ingresos->isNotEmpty()) {
                    $salieronAntesR = DB::connection('rrhh')->table('desvinculaciones')
                        ->whereIn('empleado_id', $ingresos->pluck('empleado_id')->map(fn ($v) => (string) $v)->all())
                        ->where(fn ($w) => $w->whereNull('estado')->orWhereNotIn('estado', ['pendiente_gerencia_ops', 'pendiente_rrhh', 'retractada', 'rechazado']))
                        ->where('fecha_efectiva', '<', $fechaInicioQ)
                        ->pluck('empleado_id')->map(fn ($v) => (int) $v)->all();
                    $ingresos = $ingresos->reject(fn ($i) => in_array((int) $i->empleado_id, $salieronAntesR, true))->values();
                }

                if ($ingresos->isNotEmpty()) {
                    $empIdsIng = $ingresos->pluck('empleado_id')->unique()->values()->all();

                    $fechaFinPruebaMap = DB::connection('rrhh')
                        ->table('periodos_prueba')
                        ->whereIn('empleado_id', $empIdsIng)
                        ->pluck('fecha_fin_estimada', 'empleado_id');

                    // Desvinculaciones aprobadas en o antes del fin de quincena (capean finEfectiva)
                    $desvinculacionMapIng = DB::connection('rrhh')
                        ->table('desvinculaciones')
                        ->whereIn('empleado_id', $empIdsIng)
                        ->where('estado', 'aprobado')
                        ->where('fecha_efectiva', '<=', $fechaFinQ)
                        ->orderBy('fecha_efectiva')
                        ->pluck('fecha_efectiva', 'empleado_id');

                    $empleadosIng = DB::connection('pgsql')
                        ->table('empleados')
                        ->whereIn('id', $empIdsIng)
                        ->select('id', 'salario_base', 'nombres', 'apellidos')
                        ->get()
                        ->keyBy('id');

                    // Permisos e incapacidades del período de pago
                    $diasPermisoMap     = $this->getPermisosMapSP($empIdsIng, $inicioQ, $finQ);
                    $diasIncapacidadMap = $this->getIncapacidadesMapSP($empIdsIng, $inicioQ, $finQ);

                    // Control de horarios: extras, nocturnas, feriadas del período de trabajo
                    $horasExtrasMapIng   = $this->getHorasExtrasMapSP($empIdsIng, $trabDesde, $trabHasta);
                    $nocturnidadesMapIng = $this->getNocturnidadesMapSP($empIdsIng, $trabDesde, $trabHasta);
                    $feriadasMapIng      = $this->getFeriadasMapSP($empIdsIng, $trabDesde, $trabHasta);

                    foreach ($ingresos as $ing) {
                        $emp         = $empleadosIng[$ing->empleado_id] ?? null;
                        $salarioBase = $emp ? (float) $emp->salario_base : 0;

                        $fechaIng       = Carbon::parse($ing->fecha_ingreso);
                        $inicioEfectiva = $fechaIng->gt($inicioQ) ? $fechaIng->copy() : $inicioQ->copy();
                        if ($this->noPagadoEnAnterior($planilla, (int) $ing->empleado_id, $fechaIng)) {
                            $inicioEfectiva = $fechaIng->copy(); // ingresó en la quincena anterior y no se le pagó
                        }
                        $fechaFinPrueba = isset($fechaFinPruebaMap[$ing->empleado_id])
                            ? Carbon::parse($fechaFinPruebaMap[$ing->empleado_id])
                            : $finQ;
                        $finEfectiva    = $fechaFinPrueba->lt($finQ) ? $fechaFinPrueba : $finQ;

                        if (isset($desvinculacionMapIng[$ing->empleado_id])) {
                            $fechaDesv = Carbon::parse($desvinculacionMapIng[$ing->empleado_id]);
                            if ($fechaDesv->lt($finEfectiva)) {
                                $finEfectiva = $fechaDesv->copy();
                            }
                        }

                        $diasPeriodo     = $this->dias30($inicioEfectiva, $finEfectiva);

                        if ($diasPeriodo <= 0) continue; // salió antes de trabajar en esta quincena
                        $diasPermiso     = min($diasPermisoMap[$ing->empleado_id] ?? 0, $diasPeriodo);
                        $diasIncapacidad = min($diasIncapacidadMap[$ing->empleado_id] ?? 0, $diasPeriodo - $diasPermiso);
                        $diasTrabajados  = max(0, $diasPeriodo - $diasPermiso - $diasIncapacidad);

                        $diferir = \App\Services\RRHH\PlanillaSalariosService::difiereHorasPrueba($ing->fecha_ingreso ?? null);
                        $hrsExt = $diferir ? 0.0 : (float) ($horasExtrasMapIng[$ing->empleado_id] ?? 0);
                        $hrsNoc = $diferir ? 0.0 : (float) ($nocturnidadesMapIng[$ing->empleado_id] ?? 0);
                        $hrsFer = (float) ($feriadasMapIng[$ing->empleado_id] ?? 0);
                        $montos = $this->calcularMontos($salarioBase, $diasTrabajados, $hrsExt, $hrsNoc, $hrsFer);

                        $nombre = $emp
                            ? trim($emp->nombres . ' ' . $emp->apellidos)
                            : $ing->empleado_nombre;

                        $desc = 'Honorarios SP - ' . $ing->cargo_nombre . ' (' . $ing->fecha_ingreso . ')';
                        if ($diasPeriodo < $diasQ) {
                            $desc .= " — {$diasPeriodo} días en período";
                        }
                        if ($diasPermiso > 0 || $diasIncapacidad > 0) {
                            $desc .= " ({$diasTrabajados} trabajados)";
                        }

                        PlanillaSPLinea::create([
                            'planilla_sp_id'       => $id,
                            'empleado_id'          => $ing->empleado_id,
                            'nombre'               => $nombre,
                            'descripcion_servicio' => $desc,
                            'dias_periodo'         => $diasPeriodo,
                            'dias_permiso'         => $diasPermiso,
                            'dias_incapacidad'     => $diasIncapacidad,
                            'dias_trabajados'      => $diasTrabajados,
                            'salario_base'         => $salarioBase,
                            'monto_honorario'      => $montos['montoHonorario'],
                            'hrs_ext_diurnas'      => $hrsExt,
                            'hrs_nocturnas'        => $hrsNoc,
                            'hrs_feriadas'         => $hrsFer,
                            'monto_hrs_ext'        => $montos['montoExt'],
                            'monto_hrs_noc'        => $montos['montoNoc'],
                            'monto_hrs_fer'        => $montos['montoFer'],
                            'total_ingresos'       => $montos['totalIngresos'],
                            'retencion_isr'        => $montos['retencion'],
                            'liquido'              => $montos['liquido'],
                        ]);
                        $agregadosIngreso++;
                    }
                }

                // Reaplicar horas de BRILO a quienes las tenían
                if ($horasBrilo->isNotEmpty()) {
                    PlanillaSPLinea::where('planilla_sp_id', $id)->whereIn('empleado_id', $horasBrilo->keys())->get()
                        ->each(fn ($l) => $this->aplicarHorasLineaSP($l, (float) $horasBrilo[$l->empleado_id]->hrs_ext_diurnas, (float) $horasBrilo[$l->empleado_id]->hrs_nocturnas));
                }

                // ── 4. Recalcular totales ─────────────────────────────────────
                $this->recalcularTotales($planilla);
                DB::connection('rrhh')->commit();
            } catch (\Throwable $e) {
                DB::connection('rrhh')->rollBack();
                throw $e;
            }

            return response()->json([
                'success'             => true,
                'message'             => "Recalculado: {$agregadosHonorarios} honorario(s), {$agregadosIngreso} nuevo(s) ingreso.",
                'agregados_honorarios' => $agregadosHonorarios,
                'agregados_ingreso'   => $agregadosIngreso,
                'data'                => $planilla->fresh()->load('lineas'),
            ]);
        });
    }

    // ─── Cargar honorarios marcados ───────────────────────────────────────────

    /**
     * POST /api/rrhh/planillas-sp/{id}/cargar-honorarios
     *
     * Busca empleados activos con tipo_planilla = 'honorarios' (asignados
     * explícitamente en empleado_tipo_planilla) que aún NO están en esta
     * planilla SP, y los agrega con monto_honorario = salario_base.
     */
    public function cargarHonorarios(int $id): JsonResponse
    {
        return $this->captureAndRespond(request(), function () use ($id) {
            $planilla = PlanillaSP::findOrFail($id);

            if ($planilla->estado !== 'borrador') {
                return response()->json(['success' => false, 'message' => 'Solo se pueden agregar líneas a planillas SP en borrador.'], 422);
            }

            // IDs ya presentes en la planilla (evitar duplicar)
            $yaPresentes = PlanillaSPLinea::where('planilla_sp_id', $id)
                ->whereNotNull('empleado_id')
                ->pluck('empleado_id')
                ->all();

            // Rango de la planilla SP para filtrar vigencia del tipo
            [$fechaInicioQ, $fechaFinQ] = $planilla->quincena
                ? $this->rangoQuincena($planilla->anio, $planilla->mes, $planilla->quincena)
                : [Carbon::create($planilla->anio, $planilla->mes, 1)->toDateString(),
                   Carbon::create($planilla->anio, $planilla->mes)->endOfMonth()->toDateString()];

            // Empleados activos marcados con tipo 'honorarios' vigentes en el período
            $honorariosIds = DB::table('empleado_tipo_planilla as etp')
                ->join('tipo_planilla as tp', 'tp.id', '=', 'etp.tipo_planilla_id')
                ->where('tp.slug', 'honorarios')
                ->where('etp.fecha_inicio', '<=', $fechaFinQ)
                ->where(function ($q) use ($fechaInicioQ) {
                    $q->whereNull('etp.fecha_fin')
                      ->orWhere('etp.fecha_fin', '>=', $fechaInicioQ);
                })
                ->pluck('etp.empleado_id')
                // Quien pasa a Salarios en esta quincena cobra la quincena completa allá: no va en honorarios
                ->diff($this->conSalariosEnPeriodo($fechaInicioQ, $fechaFinQ))->values();

            $empleados = DB::connection('pgsql')
                ->table('empleados as e')
                ->leftJoin('sucursales as s', 's.id', '=', 'e.sucursal_id')
                ->leftJoin('cargos as c', 'c.id', '=', 'e.cargo_id')
                ->whereIn('e.id', $honorariosIds)
                // Activos, o dados de baja dentro de la quincena (es su última planilla)
                ->where(fn ($q) => $q->where('e.activo', true)->orWhereIn('e.id', $this->salieronEnPeriodo($fechaInicioQ, $fechaFinQ)))
                ->where('e.estado_contrato', '!=', 'suspendido')
                ->whereNotIn('e.id', $yaPresentes)
                ->select('e.id', 'e.nombres', 'e.apellidos', 'e.salario_base', 'e.fecha_ingreso', 'c.nombre as cargo_nombre')
                ->get();

            if ($planilla->sucursal_id) {
                $empleados = $empleados->filter(function ($emp) use ($planilla) {
                    return DB::connection('pgsql')
                        ->table('empleados')
                        ->where('id', $emp->id)
                        ->where('sucursal_id', $planilla->sucursal_id)
                        ->exists();
                });
            }

            if ($empleados->isEmpty()) {
                return response()->json([
                    'success'  => true,
                    'message'  => 'No hay empleados marcados como Honorarios pendientes de agregar.',
                    'agregados' => 0,
                ]);
            }

            // Días de la quincena
            $inicioQH = Carbon::parse($fechaInicioQ);
            $finQH    = Carbon::parse($fechaFinQ);
            $diasQH   = $this->dias30($inicioQH, $finQH);

            $empIdsHon = $empleados->pluck('id')->all();

            // Desvinculaciones mid-período
            $desvinculacionMapH = $empIdsHon ? DB::connection('rrhh')
                ->table('desvinculaciones')
                ->whereIn('empleado_id', $empIdsHon)
                ->where('estado', 'aprobado')
                ->where('fecha_efectiva', '>=', $fechaInicioQ)
                ->where('fecha_efectiva', '<=', $fechaFinQ)
                ->orderBy('fecha_efectiva')
                ->pluck('fecha_efectiva', 'empleado_id') : collect();

            // Control de horarios: período de trabajo para esta quincena de pago
            [$htDesde, $htHasta] = $planilla->quincena
                ? $this->periodoTrabajo((int) $planilla->anio, (int) $planilla->mes, (int) $planilla->quincena)
                : [$inicioQH, $finQH];
            $horasExtrasH    = $empIdsHon ? $this->getHorasExtrasMapSP($empIdsHon, $htDesde, $htHasta) : [];
            $nocturnidadesH  = $empIdsHon ? $this->getNocturnidadesMapSP($empIdsHon, $htDesde, $htHasta) : [];
            $feriadasH       = $empIdsHon ? $this->getFeriadasMapSP($empIdsHon, $htDesde, $htHasta) : [];
            $permisosH       = $empIdsHon ? $this->getPermisosMapSP($empIdsHon, $inicioQH, $finQH) : [];
            $incapacidadesH  = $empIdsHon ? $this->getIncapacidadesMapSP($empIdsHon, $inicioQH, $finQH) : [];

            DB::connection('rrhh')->beginTransaction();
            try {
                $agregados = 0;
                foreach ($empleados as $emp) {
                    $nombre   = trim($emp->apellidos . ', ' . $emp->nombres);
                    $descServ = $emp->cargo_nombre ? 'Honorarios SP — ' . $emp->cargo_nombre : 'Honorarios';

                    // Inicio efectivo: fecha_ingreso si es posterior al inicio de la quincena
                    $inicioEfectivaH = $inicioQH->copy();
                    if ($emp->fecha_ingreso) {
                        $fechaIngH = Carbon::parse($emp->fecha_ingreso);
                        if ($fechaIngH->gt($inicioQH)) {
                            $inicioEfectivaH = $fechaIngH->copy();
                        }
                    }

                    // Fin efectivo: fin de quincena o fecha de desvinculación
                    $finEfectivaH = $finQH->copy();
                    if (isset($desvinculacionMapH[$emp->id])) {
                        $fechaDesv = Carbon::parse($desvinculacionMapH[$emp->id]);
                        if ($fechaDesv->lt($finEfectivaH)) {
                            $finEfectivaH = $fechaDesv->copy();
                        }
                    }

                    $diasPeriodo = $this->dias30($inicioEfectivaH, $finEfectivaH);

                    if ($diasPeriodo < $diasQH) {
                        $descServ .= " — {$diasPeriodo} días en período";
                    }

                    $diasPermiso      = min($permisosH[$emp->id] ?? 0, $diasPeriodo);
                    $diasIncapacidad  = min($incapacidadesH[$emp->id] ?? 0, $diasPeriodo - $diasPermiso);
                    $diasTrabajados   = max(0, $diasPeriodo - $diasPermiso - $diasIncapacidad);

                    $hrsExt = (float) ($horasExtrasH[$emp->id] ?? 0);
                    $hrsNoc = (float) ($nocturnidadesH[$emp->id] ?? 0);
                    $hrsFer = (float) ($feriadasH[$emp->id] ?? 0);
                    $montos = $this->calcularMontos((float) $emp->salario_base, $diasTrabajados, $hrsExt, $hrsNoc, $hrsFer);

                    PlanillaSPLinea::create([
                        'planilla_sp_id'       => $id,
                        'empleado_id'          => $emp->id,
                        'nombre'               => $nombre,
                        'descripcion_servicio' => $descServ,
                        'dias_periodo'         => $diasPeriodo,
                        'dias_permiso'         => $diasPermiso,
                        'dias_incapacidad'     => $diasIncapacidad,
                        'dias_trabajados'      => $diasTrabajados,
                        'salario_base'         => (float) $emp->salario_base,
                        'monto_honorario'      => $montos['montoHonorario'],
                        'hrs_ext_diurnas'      => $hrsExt,
                        'hrs_nocturnas'        => $hrsNoc,
                        'hrs_feriadas'         => $hrsFer,
                        'monto_hrs_ext'        => $montos['montoExt'],
                        'monto_hrs_noc'        => $montos['montoNoc'],
                        'monto_hrs_fer'        => $montos['montoFer'],
                        'total_ingresos'       => $montos['totalIngresos'],
                        'retencion_isr'        => $montos['retencion'],
                        'liquido'              => $montos['liquido'],
                    ]);
                    $agregados++;
                }

                $this->recalcularTotales($planilla);
                DB::connection('rrhh')->commit();
            } catch (\Throwable $e) {
                DB::connection('rrhh')->rollBack();
                throw $e;
            }

            return response()->json([
                'success'   => true,
                'message'   => "Se agregaron {$agregados} empleado(s) con tipo Honorarios.",
                'agregados' => $agregados,
                'data'      => $planilla->fresh()->load('lineas'),
            ]);
        });
    }

    // ─── Exportar ─────────────────────────────────────────────────────────────

    /**
     * GET /api/rrhh/planillas-sp/{id}/exportar
     */
    public function exportar(int $id): JsonResponse
    {
        $planilla = PlanillaSP::with('lineas')->findOrFail($id);

        return response()->json([
            'success' => true,
            'data'    => [
                'planilla' => $planilla,
                'lineas'   => $planilla->lineas,
                'totales'  => [
                    'total_honorarios' => (float) $planilla->total_honorarios,
                    'total_retencion'  => (float) $planilla->total_retencion,
                    'total_neto'       => (float) $planilla->total_neto,
                ],
            ],
        ]);
    }

    // ─── Helper ───────────────────────────────────────────────────────────────

    private function recalcularTotales(PlanillaSP $planilla): void
    {
        $lineas = PlanillaSPLinea::where('planilla_sp_id', $planilla->id)->get();
        $planilla->update([
            // total_honorarios acumula el total_ingresos (base + extras) para el encabezado
            'total_honorarios' => round($lineas->sum(fn($l) => (float) ($l->total_ingresos ?: $l->monto_honorario)), 2),
            'total_retencion'  => round($lineas->sum(fn($l) => (float) $l->retencion_isr), 2),
            'total_neto'       => round($lineas->sum(fn($l) => (float) $l->liquido), 2),
        ]);
    }

    /**
     * Días entre dos fechas con mes comercial de 30 días (como BRILO):
     * el día 31 no suma y el último día de febrero cuenta hasta el 30. Una quincena = 15 días.
     */
    private function dias30(Carbon $desde, Carbon $hasta): int
    {
        if ($desde->gt($hasta)) return 0;
        $idx = function (Carbon $d, bool $esFin) {
            $dia = $esFin && $d->day === $d->daysInMonth ? 30 : min($d->day, 30);
            return ($d->year * 12 + $d->month) * 30 + $dia;
        };
        return max(0, $idx($hasta, true) - $idx($desde, false) + 1);
    }

    /**
     * true si el empleado ingresó dentro de la quincena anterior y no tiene línea en
     * la planilla SP de esa quincena (p. ej. ingresó el último día y la planilla ya estaba hecha):
     * esos días se le pagan en esta.
     */
    private function noPagadoEnAnterior(PlanillaSP $planilla, int $empleadoId, Carbon $fechaIng): bool
    {
        if (!$planilla->quincena) return false;
        $prev = Carbon::create($planilla->anio, $planilla->mes, $planilla->quincena === 1 ? 1 : 16)->subDay();
        $pq = $prev->day <= 15 ? 1 : 2;
        [$pIni, $pFin] = $this->rangoQuincena($prev->year, $prev->month, $pq);
        $f = $fechaIng->toDateString();
        if ($f < $pIni || $f > $pFin) return false;
        $anterior = PlanillaSP::where('anio', $prev->year)->where('mes', $prev->month)->where('quincena', $pq)
            ->when($planilla->sucursal_id, fn ($q) => $q->where('sucursal_id', $planilla->sucursal_id))
            ->first();
        if (!$anterior) return false;
        return !PlanillaSPLinea::where('planilla_sp_id', $anterior->id)->where('empleado_id', $empleadoId)->exists();
    }

    private function rangoQuincena(int $anio, int $mes, int $q): array
    {
        if ($q === 1) {
            $inicio = Carbon::create($anio, $mes, 1)->toDateString();
            $fin    = Carbon::create($anio, $mes, 15)->toDateString();
        } else {
            $inicio = Carbon::create($anio, $mes, 16)->toDateString();
            $fin    = Carbon::create($anio, $mes)->endOfMonth()->toDateString();
        }
        return [$inicio, $fin];
    }

    /**
     * Período de trabajo (control de horarios) para una quincena de pago.
     * Q1 paga trabajo de Q2 del mes anterior; Q2 paga trabajo de Q1 del mismo mes.
     */
    private function periodoTrabajo(int $anio, int $mes, int $quincena): array
    {
        if ($quincena === 1) {
            $mesTrab  = $mes === 1 ? 12 : $mes - 1;
            $anioTrab = $mes === 1 ? $anio - 1 : $anio;
            $desde    = Carbon::create($anioTrab, $mesTrab, 16);
            $hasta    = Carbon::create($anioTrab, $mesTrab)->endOfMonth()->startOfDay();
        } else {
            $desde = Carbon::create($anio, $mes, 1);
            $hasta = Carbon::create($anio, $mes, 15);
        }
        return [$desde, $hasta];
    }

    /** Horas extras del período de trabajo (> 44 hrs/semana) desde horarios_empleado. */
    private function getHorasExtrasMapSP(array $empIds, Carbon $desde, Carbon $hasta): array
    {
        if (empty($empIds)) return [];
        $horarios = DB::connection('pgsql')
            ->table('horarios_empleado')
            ->whereIn('empleado_id', $empIds)
            ->whereBetween('fecha', [$desde->toDateString(), $hasta->toDateString()])
            ->where('tipo', 'normal')
            ->whereNotNull('hora_inicio')
            ->whereNotNull('hora_fin')
            ->get(['empleado_id', 'fecha', 'hora_inicio', 'hora_fin']);

        $toMins = fn(string $t): int => (int) explode(':', $t)[0] * 60 + (int) (explode(':', $t)[1] ?? 0);
        $grouped = [];
        foreach ($horarios as $h) {
            $eid     = (int) $h->empleado_id;
            $weekKey = Carbon::parse($h->fecha)->format('o-W');
            $grouped[$eid][$weekKey][$h->fecha][] = $h;
        }
        $result = [];
        foreach ($grouped as $eid => $semanas) {
            $result[$eid] = 0.0;
            foreach ($semanas as $diasDeSemana) {
                $totalSemanah = 0.0;
                foreach ($diasDeSemana as $turnos) {
                    foreach ($turnos as $t) {
                        $i = $toMins($t->hora_inicio);
                        $f = $toMins($t->hora_fin);
                        if ($f <= $i) $f += 1440;
                        $totalSemanah += ($f - $i) / 60.0;
                    }
                }
                $result[$eid] += max(0.0, $totalSemanah - 44.0);
            }
        }
        return array_map(fn($h) => round($h, 2), $result);
    }

    /** Horas nocturnas del período de trabajo (19:00–24:00 y 00:00–06:00). */
    private function getNocturnidadesMapSP(array $empIds, Carbon $desde, Carbon $hasta): array
    {
        if (empty($empIds)) return [];
        $horarios = DB::connection('pgsql')
            ->table('horarios_empleado')
            ->whereIn('empleado_id', $empIds)
            ->whereBetween('fecha', [$desde->toDateString(), $hasta->toDateString()])
            ->where('tipo', 'normal')
            ->whereNotNull('hora_inicio')
            ->whereNotNull('hora_fin')
            ->get(['empleado_id', 'fecha', 'hora_inicio', 'hora_fin']);
        // Los días de incapacidad no se laboran: no suman nocturnidad
        $incap = \App\Services\RRHH\PlanillaSalariosService::diasIncapacidad($empIds, $desde->toDateString(), $hasta->toDateString());

        $result = [];
        $toMins = fn(string $t): int => (int) explode(':', $t)[0] * 60 + (int) (explode(':', $t)[1] ?? 0);
        foreach ($horarios as $h) {
            $eid    = (int) $h->empleado_id;
            if (isset($incap[$eid][substr((string) $h->fecha, 0, 10)])) continue;
            $inicio = $toMins($h->hora_inicio);
            $fin    = $toMins($h->hora_fin);
            if ($fin <= $inicio) $fin += 1440;
            $noct = 0;
            $z1s = max($inicio, 19 * 60); $z1e = min($fin, 24 * 60);
            if ($z1e > $z1s) $noct += $z1e - $z1s;
            if ($fin > 1440) $noct += min($fin, 1440 + 6 * 60) - 1440;
            $result[$eid] = ($result[$eid] ?? 0.0) + $noct / 60.0;
        }
        return array_map(fn($h) => round($h, 2), $result);
    }

    /** Horas trabajadas en días de asueto del período de trabajo. */
    private function getFeriadasMapSP(array $empIds, Carbon $desde, Carbon $hasta): array
    {
        if (empty($empIds)) return [];
        $fechasAsueto = DB::table('asuetos')
            ->where('activo', true)
            ->whereBetween('fecha', [$desde->toDateString(), $hasta->toDateString()])
            ->pluck('fecha');
        if ($fechasAsueto->isEmpty()) return [];

        $horarios = DB::connection('pgsql')
            ->table('horarios_empleado')
            ->whereIn('empleado_id', $empIds)
            ->whereIn('fecha', $fechasAsueto->all())
            ->where('tipo', 'normal')
            ->whereNotNull('hora_inicio')
            ->whereNotNull('hora_fin')
            ->get(['empleado_id', 'hora_inicio', 'hora_fin']);

        $result = [];
        $toMins = fn(string $t): int => (int) explode(':', $t)[0] * 60 + (int) (explode(':', $t)[1] ?? 0);
        foreach ($horarios as $h) {
            $eid    = (int) $h->empleado_id;
            $inicio = $toMins($h->hora_inicio);
            $fin    = $toMins($h->hora_fin);
            if ($fin <= $inicio) $fin += 1440;
            $result[$eid] = ($result[$eid] ?? 0.0) + ($fin - $inicio) / 60.0;
        }
        return array_map(fn($h) => round($h, 2), $result);
    }

    /** Días de permiso por empleado que solapan con el período de pago. */
    private function getPermisosMapSP(array $empIds, Carbon $inicioQ, Carbon $finQ): array
    {
        if (empty($empIds)) return [];
        $permisosRaw = DB::connection('rrhh')
            ->table('permisos')
            ->whereIn('empleado_id', $empIds)
            ->where('estado', 'aprobado')
            ->where('fecha', '<=', $finQ->toDateString())
            ->where('fecha', '>=', $inicioQ->copy()->subDays(30)->toDateString())
            ->select('empleado_id', 'fecha', DB::raw('COALESCE(dias, 1) as n_dias'))
            ->get();

        $map = [];
        foreach ($permisosRaw as $p) {
            $pIni   = Carbon::parse($p->fecha);
            $pFin   = $pIni->copy()->addDays((int) $p->n_dias - 1);
            $oStart = $pIni->lt($inicioQ) ? $inicioQ : $pIni;
            $oEnd   = $pFin->gt($finQ)    ? $finQ    : $pFin;
            $dias   = max(0, $oStart->diffInDays($oEnd) + 1);
            $map[$p->empleado_id] = ($map[$p->empleado_id] ?? 0) + $dias;
        }
        return $map;
    }

    /** Días de incapacidad por empleado que solapan con el período de pago. */
    private function getIncapacidadesMapSP(array $empIds, Carbon $inicioQ, Carbon $finQ): array
    {
        if (empty($empIds)) return [];
        $incRaw = DB::connection('rrhh')
            ->table('incapacidades')
            ->whereIn('empleado_id', $empIds)
            ->where('fecha_inicio', '<=', $finQ->toDateString())
            ->where('fecha_fin',    '>=', $inicioQ->toDateString())
            ->select('empleado_id', 'fecha_inicio', 'fecha_fin')
            ->get();

        $map = [];
        foreach ($incRaw as $inc) {
            $iIni   = Carbon::parse($inc->fecha_inicio);
            $iFin   = Carbon::parse($inc->fecha_fin);
            $oStart = $iIni->lt($inicioQ) ? $inicioQ : $iIni;
            $oEnd   = $iFin->gt($finQ)    ? $finQ    : $iFin;
            $dias   = max(0, $oStart->diffInDays($oEnd) + 1);
            $map[$inc->empleado_id] = ($map[$inc->empleado_id] ?? 0) + $dias;
        }
        return $map;
    }

    /**
     * Empleados que PASAN de Honorarios a Salarios dentro del período: tienen Salarios vigente en la
     * quincena y su Honorarios termina antes del fin de la quincena. La planilla de salarios les paga
     * la quincena completa (desde el inicio), así que no van también en honorarios.
     * Quien tiene ambos tipos a la vez (Honorarios sigue vigente al cierre) se queda en las dos.
     */
    private function conSalariosEnPeriodo(string $desde, string $hasta): array
    {
        $vigente = fn (string $slug) => DB::table('empleado_tipo_planilla as etp')
            ->join('tipo_planilla as tp', 'tp.id', '=', 'etp.tipo_planilla_id')
            ->where('tp.slug', $slug)
            ->where(fn ($q) => $q->whereNull('etp.fecha_inicio')->orWhere('etp.fecha_inicio', '<=', $hasta));
        $conSalarios = $vigente('salarios')
            ->where(fn ($q) => $q->whereNull('etp.fecha_fin')->orWhere('etp.fecha_fin', '>=', $desde))
            ->pluck('etp.empleado_id')->map(fn ($v) => (int) $v)->unique()->all();
        // Honorarios que sigue vigente al cierre de la quincena: tiene los dos tipos a la vez
        $honorariosAlCierre = $vigente('honorarios')
            ->where(fn ($q) => $q->whereNull('etp.fecha_fin')->orWhere('etp.fecha_fin', '>=', $hasta))
            ->pluck('etp.empleado_id')->map(fn ($v) => (int) $v)->unique()->all();
        return array_values(array_diff($conSalarios, $honorariosAlCierre));
    }

    /** Empleados con baja vigente (despido, renuncia, abandono) cuya fecha efectiva cae en el período. */
    private function salieronEnPeriodo(string $desde, string $hasta): array
    {
        return DB::connection('rrhh')->table('desvinculaciones')
            ->whereBetween('fecha_efectiva', [$desde, $hasta])
            ->where(function ($q) {
                $q->whereNull('estado')->orWhereNotIn('estado', ['pendiente_gerencia_ops', 'pendiente_rrhh', 'retractada', 'rechazado']);
            })
            ->pluck('empleado_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
    }
}
