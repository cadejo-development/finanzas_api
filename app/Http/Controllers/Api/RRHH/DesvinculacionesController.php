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
        } elseif ($this->esGerenciaOps()) {
            // Gerencia de Operaciones: ve las de restaurantes (para dar el visto bueno) y las suyas
            $propio = null;
            try { $propio = $this->getJefeEmpleado()->id; } catch (\Throwable) {}
            $query = Desvinculacion::with('motivo')
                ->where(function ($q) use ($propio) {
                    $q->where('sucursal_nombre', 'like', 'RESTAURANTE%')
                      ->orWhere('estado', 'pendiente_gerencia_ops');
                    if ($propio) $q->orWhere('procesado_por_id', $propio);
                })
                ->orderByDesc('id');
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
                'tipo'          => 'required|in:despido,renuncia,abandono',
                'fecha_efectiva'=> 'required|date',
                'observaciones' => 'nullable|string|max:1000',
            ]);

            if ($r = $this->rechazarSobreSiMismo((int) $validated['empleado_id'], 'No puedes registrar tu propia desvinculación: la ingresa tu jefatura o RRHH.')) return $r;

            if (!$this->puedeGestionar($validated['empleado_id'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'El empleado no pertenece a tu equipo.',
                ], 403);
            }

            $esRrhh    = $this->esAdminRrhh() || $this->esAnalistaRrhh();
            $esDespido = $validated['tipo'] === 'despido';

            // Abandono laboral: se reporta cuando la persona ya dejó de presentarse.
            // La fecha efectiva es el último día que se presentó (hoy o antes) y no requiere visto bueno.
            if ($validated['tipo'] === 'abandono') {
                $hoy = now('America/El_Salvador')->toDateString();
                if (substr($validated['fecha_efectiva'], 0, 10) > $hoy) {
                    return response()->json([
                        'success' => false,
                        'message' => 'La fecha es el último día que la persona se presentó: no puede ser posterior a hoy.',
                    ], 422);
                }
                // Respaldo: faltas injustificadas registradas (Art. 50 num. 12 CT): 2 días laborales
                // consecutivos, o 3 días no consecutivos en un mismo mes calendario. La acción queda
                // a discreción de la jefatura; el registro de las faltas es su respaldo.
                $fechas = \App\Models\RRHH\AusenciaInjustificada::where('empleado_id', $validated['empleado_id'])
                    ->where('fecha', '>=', now('America/El_Salvador')->subDays(62)->toDateString())
                    ->orderBy('fecha')->pluck('fecha')
                    ->map(fn ($f) => \Carbon\Carbon::parse($f)->toDateString())->unique()->values();
                $consecutivas = false;
                for ($i = 1; $i < $fechas->count(); $i++) {
                    // Consecutivas en días laborales: se tolera un día de descanso entre ambas
                    if (\Carbon\Carbon::parse($fechas[$i - 1])->diffInDays(\Carbon\Carbon::parse($fechas[$i])) <= 2) { $consecutivas = true; break; }
                }
                $tresEnMes = $fechas->groupBy(fn ($f) => substr($f, 0, 7))->contains(fn ($g) => $g->count() >= 3);
                if (!$consecutivas && !$tresEnMes) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Para reportar abandono laboral primero registra las faltas injustificadas: 2 días laborales consecutivos, o 3 días en un mismo mes (Art. 50 num. 12 del Código de Trabajo).',
                    ], 422);
                }
                $motivoAb = DB::connection('rrhh')->table('motivos_desvinculacion')->where('codigo', 'ABANDONO')->value('id');
                if ($motivoAb) $validated['motivo_id'] = $motivoAb;
            }

            // Despidos: fecha_efectiva guarda el ÚLTIMO DÍA A LABORAR (hasta ahí se paga); la fecha efectiva
            // del despido es el día siguiente. El último día a laborar no puede ser hoy: mínimo mañana (RRHH, cualquier fecha).
            if ($esDespido && !$esRrhh) {
                $hoy = now('America/El_Salvador')->toDateString();
                if (substr($validated['fecha_efectiva'], 0, 10) <= $hoy) {
                    return response()->json([
                        'success' => false,
                        'message' => 'El último día a laborar no puede ser hoy: debe ser a partir de mañana.',
                    ], 422);
                }
            }

            // Despidos de restaurantes ingresados por jefaturas: requieren visto bueno de Gerencia de Operaciones
            $requiereOps = $esDespido && !$esRrhh && !$this->esGerenciaOps()
                && $this->esEmpleadoDeRestaurante((int) $validated['empleado_id']);
            // Despidos de áreas administrativas ingresados por jefaturas: los aprueba RRHH
            // y todo despido no ingresado por RRHH termina en RRHH (si lo ingresa Gerencia de Operaciones,
            // su ingreso cuenta como visto bueno y pasa directo a RRHH)
            $requiereRrhh = $esDespido && !$esRrhh && !$requiereOps;
            $vbOps = $requiereRrhh && $this->esGerenciaOps() && $this->esEmpleadoDeRestaurante((int) $validated['empleado_id']);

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
                'estado'            => $requiereOps ? 'pendiente_gerencia_ops' : ($requiereRrhh ? 'pendiente_rrhh' : 'aprobado'),
                'ops_aprobado_por_id' => $vbOps ? $jefe->id : null,
                'ops_aprobado_en'     => $vbOps ? now() : null,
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
            if ($esDespido) {
                $ud = \Carbon\Carbon::parse($validated['fecha_efectiva']);
                unset($detallesNotif['Fecha efectiva']);
                $detallesNotif['Último día a laborar'] = $ud->format('d/m/Y');
                $detallesNotif['Fecha efectiva']       = $ud->copy()->addDay()->format('d/m/Y');
            }

            if ($requiereOps) {
                // Correo a Gerencia de Operaciones con botones Aprobar / Rechazar.
                // RRHH recibe el aviso cuando se autoriza.
                $detallesNotif['Ingresado por'] = Auth::user()->name ?? Auth::user()->email;
                $this->notificarGerenciaOpsSolicitud(
                    tipo:           'Despido',
                    empleadoNombre: $empleadoNombreNotif,
                    detalles:       $detallesNotif,
                    rutaFrontend:   "desvinculaciones/despidos?ver={$desvinculacion->id}",
                    solicitudId:    $desvinculacion->id,
                    tipoModelo:     'despido',
                );
                return response()->json([
                    'success' => true,
                    'data'    => $desvinculacion,
                    'message' => 'Despido enviado a Gerencia de Operaciones para su visto bueno.',
                ], 201);
            }
            if ($requiereRrhh) {
                // Correo a RRHH con botones Aprobar / Rechazar (nunca al colaborador)
                $detallesNotif['Ingresado por'] = Auth::user()->name ?? Auth::user()->email;
                if ($vbOps) $detallesNotif['Visto bueno de Gerencia de Operaciones'] = Auth::user()->name ?? Auth::user()->email;
                $this->notificarGerenciaOpsSolicitud(
                    tipo:           'Despido',
                    empleadoNombre: $empleadoNombreNotif,
                    detalles:       $detallesNotif,
                    rutaFrontend:   "desvinculaciones/despidos?ver={$desvinculacion->id}",
                    solicitudId:    $desvinculacion->id,
                    tipoModelo:     'despido',
                    rol:            'rrhh_admin',
                );
                return response()->json([
                    'success' => true,
                    'data'    => $desvinculacion,
                    'message' => 'Despido enviado a RRHH para su aprobación.',
                ], 201);
            }

            $esAbandono = $validated['tipo'] === 'abandono';
            if ($esAbandono) {
                $detallesNotif['Tipo'] = 'Abandono laboral';
                $detallesNotif['Último día que se presentó'] = $detallesNotif['Fecha efectiva'];
                unset($detallesNotif['Fecha efectiva']);
                $detallesNotif['Reportado por'] = Auth::user()->name ?? Auth::user()->email;

                // Si estaba en periodo de prueba (honorarios), se cierra: sale de Ingresos y no se evalúa
                DB::connection('rrhh')->table('periodos_prueba')
                    ->where('empleado_id', $validated['empleado_id'])->where('estado', 'en_prueba')
                    ->update(['estado' => 'desvinculado', 'comentarios' => 'Abandono laboral',
                              'aud_usuario' => Auth::user()->email, 'updated_at' => now()]);

                // Inactivar y liberar plaza de inmediato (la fecha ya pasó)
                try { \Illuminate\Support\Facades\Artisan::call('rrhh:inactivar-desvinculados'); }
                catch (\Throwable $e) { \Illuminate\Support\Facades\Log::warning('Abandono: inactivación diferida al proceso diario', ['error' => $e->getMessage()]); }
            }

            $this->notificarAdminsRrhh(
                tipo:            $esAbandono ? 'Abandono Laboral' : 'Desvinculación de Personal',
                empleadoNombre:  $empleadoNombreNotif,
                detalles:        $detallesNotif,
                rutaFrontend:    $esAbandono ? 'desvinculaciones/abandonos' : 'desvinculaciones',
            );
            // Abandono: solo notificación a Gerencia de Operaciones y RRHH (sin visto bueno)
            if ($esAbandono || $this->esEmpleadoDeRestaurante($validated['empleado_id'])) {
                $this->notificarGerenciaOps(
                    tipo:            $esAbandono ? 'Abandono Laboral' : 'Desvinculación de Personal',
                    empleadoNombre:  $empleadoNombreNotif,
                    detalles:        $detallesNotif,
                    rutaFrontend:    $esAbandono ? 'desvinculaciones/abandonos' : 'desvinculaciones',
                );
            }

            return response()->json(['success' => true, 'data' => $desvinculacion], 201);
        });
    }

    /**
     * PATCH /api/rrhh/desvinculaciones/{id}/resolver  {accion: aprobar|rechazar, motivo?}
     * Visto bueno de Gerencia de Operaciones a un despido (RRHH admin también puede resolver).
     */
    public function resolver(Request $request, int $id): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request, $id) {
            $d = Desvinculacion::with('motivo')->findOrFail($id);
            if ($r = $this->rechazarSobreSiMismo((int) $d->empleado_id, 'No puedes resolver tu propia desvinculación.')) return $r;
            if ($d->estado === 'pendiente_rrhh' && !$this->esAdminRrhh()) {
                return response()->json(['success' => false, 'message' => 'Este despido lo aprueba RRHH.'], 403);
            }
            if (!$this->esGerenciaOps() && !$this->esAdminRrhh()) {
                return response()->json(['success' => false, 'message' => 'Solo Gerencia de Operaciones puede dar el visto bueno.'], 403);
            }
            $porRrhh = $d->estado === 'pendiente_rrhh';
            if (!in_array($d->estado, ['pendiente_gerencia_ops', 'pendiente_rrhh'], true)) {
                return response()->json(['success' => false, 'message' => 'Este despido ya fue resuelto.'], 422);
            }
            $v = $request->validate([
                'accion' => 'required|in:aprobar,rechazar',
                'motivo' => 'nullable|string|max:1000',
            ]);
            $aprobado = $v['accion'] === 'aprobar';
            if (!$aprobado && empty(trim($v['motivo'] ?? ''))) {
                return response()->json(['success' => false, 'message' => 'Indica el motivo del rechazo.'], 422);
            }
            $propio = null;
            try { $propio = $this->getJefeEmpleado()->id; } catch (\Throwable) {}

            // Visto bueno de Gerencia de Operaciones: no aprueba el despido, lo pasa a RRHH
            if ($aprobado && !$porRrhh && !$this->esAdminRrhh()) {
                $d->update([
                    'estado'              => 'pendiente_rrhh',
                    'ops_aprobado_por_id' => $propio,
                    'ops_aprobado_en'     => now(),
                    'aud_usuario'         => Auth::user()->email,
                ]);
                \App\Services\RRHH\DespidoNotificador::solicitarRrhh($d, Auth::user()->name ?? Auth::user()->email);
                return response()->json([
                    'success' => true,
                    'data'    => $d,
                    'message' => 'Visto bueno registrado. El despido pasa a RRHH para su aprobación final.',
                ]);
            }

            $d->update([
                'estado'          => $aprobado ? 'aprobado' : 'rechazado',
                'aprobado_por_id' => $propio,
                'aprobado_en'     => now(),
                'rechazo_motivo'  => $aprobado ? null : trim($v['motivo']),
                'aud_usuario'     => Auth::user()->email,
            ]);
            // La inactivación del colaborador la hace el proceso diario al llegar la fecha efectiva.
            \App\Services\RRHH\DespidoNotificador::resolucion($d, $aprobado, $v['motivo'] ?? null, Auth::user()->name ?? Auth::user()->email, $porRrhh ? 'RRHH' : 'Gerencia de Operaciones');

            return response()->json([
                'success' => true,
                'data'    => $d,
                'message' => $aprobado ? 'Despido autorizado. Se notificó a RRHH para el proceso de desvinculación.' : 'Despido rechazado. Se notificó al jefe que lo ingresó.',
            ]);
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
            if ($r = $this->rechazarSobreSiMismo((int) $desvinculacion->empleado_id, 'No puedes modificar tu propia desvinculación.')) return $r;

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
            $d = Desvinculacion::findOrFail($id);
            if ($r = $this->rechazarSobreSiMismo((int) $d->empleado_id, 'No puedes eliminar tu propia desvinculación.')) return $r;
            $d->delete();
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
                'propinas'      => (float) ($d->liq_propinas ?? 0),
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
            'propinas'      => (float) ($d->liq_propinas ?? 0),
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
            'propinas'      => 'nullable|numeric|min:0|max:999999',
            'otros'         => 'nullable|numeric|min:0|max:999999',
            'notas'         => 'nullable|string|max:1000',
        ]);
        $d = Desvinculacion::findOrFail($id);
        $propuesta = app(\App\Services\RRHH\LiquidacionService::class)
            ->calcular((int) $d->empleado_id, (string) $d->tipo, $d->fecha_efectiva->toDateString());

        $indem = $v['aplica_indemnizacion'] ? round((float) $v['indemnizacion'], 2) : 0.0;
        $otros = round((float) ($v['otros'] ?? 0), 2);
        $propinas = round((float) ($v['propinas'] ?? 0), 2);
        $total = round($indem + (float) $v['vacacion'] + (float) $v['aguinaldo'] + $propinas + $otros, 2);

        DB::connection('rrhh')->table('desvinculaciones')->where('id', $id)->update([
            'liq_aplica_indemnizacion' => (bool) $v['aplica_indemnizacion'],
            'liq_indemnizacion'     => $indem,
            'liq_vacacion'          => round((float) $v['vacacion'], 2),
            'liq_aguinaldo'         => round((float) $v['aguinaldo'], 2),
            'liq_propinas'          => $propinas,
            'liq_otros'             => $otros,
            'liq_total'             => $total,
            'liq_detalle'           => json_encode($propuesta['detalle'], JSON_UNESCAPED_UNICODE),
            'liq_notas'             => $v['notas'] ?? null,
            'liq_registrada_por_id' => Auth::id(),
            'liq_registrada_en'     => now(),
            'aud_usuario'           => Auth::user()->email,
        ]);

        // El finiquito va en la planilla de liquidación de la quincena del retiro (no en la de salarios)
        [$la, $lm, $lq] = \App\Services\RRHH\PlanillaLiquidacionService::quincenaDe($d->fecha_efectiva->toDateString());
        $pl = app(\App\Services\RRHH\PlanillaLiquidacionService::class)->sincronizar($la, $lm, $lq);
        $planilla = $pl->estado === 'borrador'
            ? ['aplicada' => true, 'planilla_id' => $pl->id, 'mensaje' => "Cargada en la planilla de liquidación Q{$lq} {$lm}/{$la}."]
            : ['aplicada' => false, 'planilla_id' => $pl->id, 'mensaje' => "La planilla de liquidación Q{$lq} {$lm}/{$la} ya está aprobada; el cambio no se aplicó."];
        return response()->json(['success' => true, 'data' => ['total' => $total, 'planilla' => $planilla]]);
    }
}
