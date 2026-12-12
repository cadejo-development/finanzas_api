<?php

namespace App\Http\Controllers\Api\RRHH;

use App\Models\RRHH\Desvinculacion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class DesvinculacionesController extends RRHHBaseController
{
    use \App\Http\Controllers\Api\RRHH\Traits\RRHHCapturesExceptions;

    /**
     * GET /api/rrhh/desvinculaciones
     * Acepta ?tipo=despido|renuncia para filtrar
     */
    public function index(Request $request): JsonResponse
    {
        // Las desvinculaciones son de empleados ya dados de baja (activo=false),
        // por lo que no se puede filtrar por getSubordinadosIds() (solo activos).
        if ($this->esAdminRrhh() || $this->esAnalistaRrhh()) {
            $query = Desvinculacion::with('motivo')->orderByDesc('id');
        } else {
            // Jefatura: solo ve las que él procesó
            try {
                $jefeId = $this->getJefeEmpleado()->id;
            } catch (\Throwable) {
                return response()->json(['success' => true, 'data' => []]);
            }
            $query = Desvinculacion::with('motivo')
                ->where('procesado_por_id', $jefeId)
                ->orderByDesc('id');
        }

        if ($request->filled('tipo')) {
            $query->where('tipo', $request->tipo);
        }

        $desvinculaciones = $query->get();
        $original = $desvinculaciones->toArray();
        $enriched = $this->enrichWithEmpleadoData($original);

        // Restaurar datos denormalizados si el empleado ya no está activo en core
        $data = array_map(function ($item, $orig) {
            if (empty($item['empleado_nombre'])) {
                $item['empleado_nombre'] = $orig['empleado_nombre'] ?? null;
                $item['cargo_nombre']    = $orig['cargo_nombre']    ?? $item['cargo_nombre'];
                $item['sucursal_nombre'] = $orig['sucursal_nombre'] ?? $item['sucursal_nombre'];
            }
            return $item;
        }, $enriched, $original);

        return response()->json(['success' => true, 'data' => array_values($data)]);
    }

    /**
     * POST /api/rrhh/desvinculaciones
     */
    public function store(Request $request): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request) {
            $jefe = $this->getJefeEmpleado();

            $validated = $request->validate([
                'empleado_id'   => 'required|integer',
                'motivo_id'     => 'required|exists:rrhh.motivos_desvinculacion,id',
                'tipo'          => 'required|in:despido,renuncia',
                'fecha_efectiva'=> 'required|date',
                'observaciones' => 'nullable|string|max:1000',
            ]);

            if (!$this->puedeGestionar($validated['empleado_id'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'El empleado no pertenece a tu equipo.',
                ], 403);
            }

            // Capturar datos del empleado para historial denormalizado
            $empData = DB::connection('pgsql')
                ->table('empleados as e')
                ->join('cargos as c', 'e.cargo_id', '=', 'c.id')
                ->join('sucursales as s', 'e.sucursal_id', '=', 's.id')
                ->where('e.id', $validated['empleado_id'])
                ->select('e.nombres', 'e.apellidos', 'c.nombre as cargo', 's.nombre as sucursal')
                ->first();

            $desvinculacion = Desvinculacion::create(array_merge($validated, [
                'procesado_por_id'  => $jefe->id,
                'empleado_nombre'   => $empData ? trim($empData->nombres . ' ' . $empData->apellidos) : null,
                'cargo_nombre'      => $empData?->cargo,
                'sucursal_nombre'   => $empData?->sucursal,
                'aud_usuario'       => Auth::user()->email,
            ]));

            $desvinculacion->load('motivo');

            $empleadoNombreNotif = $desvinculacion->empleado_nombre ?? "Empleado #{$validated['empleado_id']}";
            $detallesNotif = [
                'Tipo'           => ucfirst($validated['tipo']),
                'Cargo'          => $desvinculacion->cargo_nombre ?? '—',
                'Sucursal'       => $desvinculacion->sucursal_nombre ?? '—',
                'Fecha efectiva' => $desvinculacion->fecha_efectiva,
                'Motivo'         => $desvinculacion->motivo?->nombre ?? '—',
            ];

            $this->notificarAdminsRrhh(
                tipo:            'Desvinculación de Personal',
                empleadoNombre:  $empleadoNombreNotif,
                detalles:        $detallesNotif,
                rutaFrontend:    'desvinculaciones',
            );
            if ($this->esEmpleadoDeRestaurante($validated['empleado_id'])) {
                $this->notificarGerenciaOps(
                    tipo:            'Desvinculación de Personal',
                    empleadoNombre:  $empleadoNombreNotif,
                    detalles:        $detallesNotif,
                    rutaFrontend:    'desvinculaciones',
                );
            }

            return response()->json(['success' => true, 'data' => $desvinculacion], 201);
        });
    }

    /**
     * GET /api/rrhh/desvinculaciones/{id}
     */
    public function show(int $id): JsonResponse
    {
        $desvinculacion = Desvinculacion::with('motivo')->findOrFail($id);
        $arr = $this->enrichWithEmpleadoData([$desvinculacion->toArray()]);

        return response()->json(['success' => true, 'data' => $arr[0]]);
    }

    /**
     * PUT /api/rrhh/desvinculaciones/{id}
     */
    public function update(Request $request, int $id): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request, $id) {
            $desvinculacion = Desvinculacion::findOrFail($id);

            $validated = $request->validate([
                'motivo_id'     => 'sometimes|exists:rrhh.motivos_desvinculacion,id',
                'fecha_efectiva'=> 'sometimes|date',
                'observaciones' => 'nullable|string|max:1000',
            ]);

            $desvinculacion->update(array_merge($validated, ['aud_usuario' => Auth::user()->email]));
            $desvinculacion->load('motivo');

            return response()->json(['success' => true, 'data' => $desvinculacion]);
        });
    }

    /**
     * GET /api/rrhh/desvinculaciones/{id}/descargar
     * Devuelve una URL pre-firmada S3 con Content-Disposition: attachment para forzar descarga.
     */
    public function descargar(int $id): JsonResponse
    {
        $desvinculacion = Desvinculacion::findOrFail($id);

        if (empty($desvinculacion->archivo_ruta)) {
            return response()->json(['success' => false, 'message' => 'Esta desvinculación no tiene archivo adjunto.'], 404);
        }

        try {
            $nombre = $desvinculacion->archivo_nombre ?? basename($desvinculacion->archivo_ruta);

            // ResponseContentDisposition fuerza al browser a descargar en lugar de abrir inline
            $client = $this->s3Client();
            $cmd = $client->getCommand('GetObject', [
                'Bucket'                     => config('filesystems.disks.s3.bucket'),
                'Key'                        => $desvinculacion->archivo_ruta,
                'ResponseContentDisposition' => 'attachment; filename="' . rawurlencode($nombre) . '"',
            ]);
            $url = (string) $client->createPresignedRequest($cmd, '+15 minutes')->getUri();

            return response()->json(['success' => true, 'url' => $url, 'nombre' => $nombre]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('DesvinculacionesController::descargar: ' . $e->getMessage(), [
                'desvinculacion_id' => $id,
                'archivo_ruta'      => $desvinculacion->archivo_ruta,
            ]);
            return response()->json(['success' => false, 'message' => 'No se pudo obtener el enlace de descarga.'], 500);
        }
    }

    /**
     * DELETE /api/rrhh/desvinculaciones/{id}
     */
    public function destroy(int $id): JsonResponse
    {
        return $this->captureAndRespond(request(), function () use ($id) {
            Desvinculacion::findOrFail($id)->delete();
            return response()->json(['success' => true, 'message' => 'Desvinculación eliminada.']);
        });
    }

    /**
     * GET /api/rrhh/desvinculaciones/{id}/liquidacion
     * Liquidación guardada (si existe) y propuesta calculada según la ley.
     */
    public function liquidacion(int $id): JsonResponse
    {
        $d = Desvinculacion::findOrFail($id);
        $propuesta = app(\App\Services\RRHH\LiquidacionService::class)
            ->calcular((int) $d->empleado_id, (string) $d->tipo, $d->fecha_efectiva->toDateString());

        return response()->json(['success' => true, 'data' => [
            'guardada'  => $d->liq_registrada_en ? [
                'aplica_indemnizacion' => (bool) $d->liq_aplica_indemnizacion,
                'indemnizacion' => (float) $d->liq_indemnizacion,
                'vacacion'      => (float) $d->liq_vacacion,
                'aguinaldo'     => (float) $d->liq_aguinaldo,
                'otros'         => (float) $d->liq_otros,
                'total'         => (float) $d->liq_total,
                'notas'         => $d->liq_notas,
                'registrada_en' => $d->liq_registrada_en,
            ] : null,
            'propuesta' => $propuesta,
        ]]);
    }

    /**
     * GET /api/rrhh/desvinculaciones/{id}/finiquito — PDF del finiquito (pago con cheque).
     * Incluye la última quincena de planilla donde se cargó la liquidación.
     */
    public function finiquito(int $id)
    {
        $d = Desvinculacion::findOrFail($id);
        abort_if(!$d->liq_registrada_en, 422, 'Primero guarda la liquidación.');

        $e = DB::connection('pgsql')->table('empleados as e')
            ->leftJoin('cargos as c', 'c.id', '=', 'e.cargo_id')
            ->where('e.id', $d->empleado_id)
            ->first(['e.codigo', 'e.nombres', 'e.apellidos', 'e.fecha_ingreso', 'c.nombre as cargo']);
        $dui = DB::connection('rrhh')->table('expediente_documentos')
            ->where('empleado_id', $d->empleado_id)->where('tipo', 'dui')->value('numero');

        // Línea de planilla donde quedó cargada la liquidación (salario final + liquidación − descuentos)
        $mov = DB::connection('rrhh')->table('planilla_movimientos')
            ->where('referencia_id', $id)->where('empleado_id', $d->empleado_id)->where('estado', 'activo')
            ->whereIn('concepto', [\App\Http\Controllers\Api\RRHH\PlanillasController::CONCEPTO_LIQUIDACION,
                \App\Http\Controllers\Api\RRHH\PlanillasController::CONCEPTO_VAC_LIQUIDACION])
            ->orderByDesc('id')->first();
        $linea = $planilla = null;
        if ($mov) {
            $planilla = DB::connection('rrhh')->table('planillas')->where('id', $mov->planilla_id)->first();
            $linea = DB::connection('rrhh')->table('planilla_lineas')
                ->where('planilla_id', $mov->planilla_id)->where('empleado_id', $d->empleado_id)->first();
        }

        $liq = [
            'indemnizacion' => (float) $d->liq_indemnizacion,
            'vacacion'      => (float) $d->liq_vacacion,
            'aguinaldo'     => (float) $d->liq_aguinaldo,
            'otros'         => (float) $d->liq_otros,
            'total'         => (float) $d->liq_total,
        ];
        $salarioFinal = $linea ? round((float) $linea->salario_neto - (float) ($linea->otros_ingresos ?? 0) + (float) $linea->total_descuentos_empleado, 2) : 0.0;
        $descuentos   = $linea ? round((float) $linea->total_descuentos_empleado, 2) : 0.0;
        // El cheque es solo la liquidación (menos ISSS, AFP y renta de la vacación); el salario se deposita
        $detalle = json_decode((string) $d->liq_detalle, true) ?: [];
        $liq['descuentos_vacacion'] = round((float) ($detalle['descuentos_vacacion'] ?? 0), 2);
        $totalCheque  = round($liq['total'] - $liq['descuentos_vacacion'], 2);

        $logoB64 = null;
        try {
            $logo = @file_get_contents('https://cadejo-storage.s3.us-east-2.amazonaws.com/public/logo2.png');
            if ($logo) $logoB64 = 'data:image/png;base64,' . base64_encode($logo);
        } catch (\Throwable) {}

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('rrhh.finiquito', [
            'd' => $d, 'e' => $e, 'dui' => $dui, 'liq' => $liq, 'linea' => $linea, 'planilla' => $planilla,
            'salarioFinal' => $salarioFinal, 'descuentos' => $descuentos, 'totalCheque' => $totalCheque,
            'totalLetras' => $this->montoEnLetras($totalCheque), 'logoB64' => $logoB64,
        ])->setPaper('letter', 'portrait');

        return $pdf->download('finiquito_' . ($e->codigo ?? $d->empleado_id) . '.pdf');
    }

    /** 1234.56 → "MIL DOSCIENTOS TREINTA Y CUATRO 56/100 DÓLARES" */
    private function montoEnLetras(float $monto): string
    {
        $entero = (int) floor($monto);
        $cent   = (int) round(($monto - $entero) * 100);
        if ($cent === 100) { $entero++; $cent = 0; }
        $txt = $entero === 0 ? 'CERO' : $this->numeroLetras($entero);
        return trim($txt) . ' ' . str_pad((string) $cent, 2, '0', STR_PAD_LEFT) . '/100 DÓLARES DE LOS ESTADOS UNIDOS DE AMÉRICA';
    }

    private function numeroLetras(int $n): string
    {
        $u = ['', 'UNO', 'DOS', 'TRES', 'CUATRO', 'CINCO', 'SEIS', 'SIETE', 'OCHO', 'NUEVE', 'DIEZ', 'ONCE', 'DOCE', 'TRECE',
              'CATORCE', 'QUINCE', 'DIECISÉIS', 'DIECISIETE', 'DIECIOCHO', 'DIECINUEVE', 'VEINTE', 'VEINTIUNO', 'VEINTIDÓS',
              'VEINTITRÉS', 'VEINTICUATRO', 'VEINTICINCO', 'VEINTISÉIS', 'VEINTISIETE', 'VEINTIOCHO', 'VEINTINUEVE'];
        $dec = ['', '', '', 'TREINTA', 'CUARENTA', 'CINCUENTA', 'SESENTA', 'SETENTA', 'OCHENTA', 'NOVENTA'];
        $cen = ['', 'CIENTO', 'DOSCIENTOS', 'TRESCIENTOS', 'CUATROCIENTOS', 'QUINIENTOS', 'SEISCIENTOS', 'SETECIENTOS',
                'OCHOCIENTOS', 'NOVECIENTOS'];
        if ($n >= 1000000) {
            $m = intdiv($n, 1000000);
            return ($m === 1 ? 'UN MILLÓN' : $this->numeroLetras($m) . ' MILLONES') . ($n % 1000000 ? ' ' . $this->numeroLetras($n % 1000000) : '');
        }
        if ($n >= 1000) {
            $m = intdiv($n, 1000);
            return ($m === 1 ? 'MIL' : $this->numeroLetras($m) . ' MIL') . ($n % 1000 ? ' ' . $this->numeroLetras($n % 1000) : '');
        }
        if ($n >= 100) {
            if ($n === 100) return 'CIEN';
            return $cen[intdiv($n, 100)] . ($n % 100 ? ' ' . $this->numeroLetras($n % 100) : '');
        }
        if ($n < 30) return $u[$n];
        return $dec[intdiv($n, 10)] . ($n % 10 ? ' Y ' . $u[$n % 10] : '');
    }

    /**
     * PUT /api/rrhh/desvinculaciones/{id}/liquidacion
     */
    public function guardarLiquidacion(Request $request, int $id): JsonResponse
    {
        $v = $request->validate([
            'aplica_indemnizacion' => 'required|boolean',
            'indemnizacion' => 'required|numeric|min:0|max:999999',
            'vacacion'      => 'required|numeric|min:0|max:999999',
            'aguinaldo'     => 'required|numeric|min:0|max:999999',
            'otros'         => 'nullable|numeric|min:0|max:999999',
            'notas'         => 'nullable|string|max:1000',
        ]);
        $d = Desvinculacion::findOrFail($id);
        $propuesta = app(\App\Services\RRHH\LiquidacionService::class)
            ->calcular((int) $d->empleado_id, (string) $d->tipo, $d->fecha_efectiva->toDateString());

        $indem = $v['aplica_indemnizacion'] ? round((float) $v['indemnizacion'], 2) : 0.0;
        $otros = round((float) ($v['otros'] ?? 0), 2);
        $total = round($indem + (float) $v['vacacion'] + (float) $v['aguinaldo'] + $otros, 2);

        DB::connection('rrhh')->table('desvinculaciones')->where('id', $id)->update([
            'liq_aplica_indemnizacion' => (bool) $v['aplica_indemnizacion'],
            'liq_indemnizacion'     => $indem,
            'liq_vacacion'          => round((float) $v['vacacion'], 2),
            'liq_aguinaldo'         => round((float) $v['aguinaldo'], 2),
            'liq_otros'             => $otros,
            'liq_total'             => $total,
            'liq_detalle'           => json_encode($propuesta['detalle'], JSON_UNESCAPED_UNICODE),
            'liq_notas'             => $v['notas'] ?? null,
            'liq_registrada_por_id' => Auth::id(),
            'liq_registrada_en'     => now(),
            'aud_usuario'           => Auth::user()->email,
        ]);

        // Ya ajustada por Planillas: vacación proporcional como pago de vacaciones (con ISSS, AFP y renta);
        // indemnización, aguinaldo y otros como "otro ingreso" (exentos)
        $vac      = round((float) $v['vacacion'], 2);
        $planilla = app(\App\Http\Controllers\Api\RRHH\PlanillasController::class)
            ->aplicarLiquidacionEnPlanilla($id, (int) $d->empleado_id, $d->fecha_efectiva->toDateString(), round($total - $vac, 2), $vac);
        if ($planilla['descuentos_vacacion'] !== null) {
            $det = $propuesta['detalle'] + ['descuentos_vacacion' => $planilla['descuentos_vacacion']];
            $det['descuentos_vacacion'] = $planilla['descuentos_vacacion'];
            DB::connection('rrhh')->table('desvinculaciones')->where('id', $id)
                ->update(['liq_detalle' => json_encode($det, JSON_UNESCAPED_UNICODE)]);
        }

        return response()->json(['success' => true, 'data' => ['total' => $total, 'planilla' => $planilla]]);
    }
}
