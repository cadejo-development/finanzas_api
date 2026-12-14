<?php

namespace App\Http\Controllers\Api\RRHH;

use App\Mail\RRHH\NotificacionAlEmpleado;
use App\Models\Empleado;
use App\Models\RRHH\CambioSalarial;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Nivelaciones y aumentos salariales.
 *
 * Flujo (aplica a todos, incluso si quien solicita es de RRHH):
 *   1. Solo la jefatura del colaborador lo solicita (su gente según organigrama / sucursales a cargo).
 *   2. Pasa al gerente del área: el jefe del departamento superior en el organigrama
 *      (p. ej. Compras → Logística). Sucursales y gente de Operaciones → Gerencia de Operaciones.
 *      Si quien solicita es gerente, este paso se omite.
 *   3. Llega al Gerente Financiero, que lo aplica.
 *   4. Al aplicarse (en la fecha efectiva) se modifica el salario del colaborador, queda constancia
 *      (aplicado_en / aplicado_por, historial y expediente) y se notifica el cambio.
 */
class CambiosSalarialesController extends RRHHBaseController
{
    use \App\Http\Controllers\Api\RRHH\Traits\RRHHCapturesExceptions;

    private const PENDIENTES = ['pendiente_gerente', 'pendiente'];

    /**
     * GET /api/rrhh/cambios-salariales
     * Cada quien ve solo sus solicitudes: las que hizo y las que le toca (o tocó) aprobar como gerente.
     * El Gerente Financiero ve además todo lo que ya llegó a Finanzas. Aplica también a RRHH.
     */
    public function index(Request $request): JsonResponse
    {
        $query = CambioSalarial::with('tipoAumento')->orderByDesc('id');
        $miId  = $this->miEmpleadoId();
        $esGF  = $this->esGerenteFinanciero();

        $query->where(function ($q) use ($miId, $esGF) {
            $q->where('solicitado_por_id', $miId ?? 0)
              ->orWhere('gerente_aprobador_id', $miId ?? 0);
            if ($esGF) {
                $q->orWhere('estado', '!=', 'pendiente_gerente');
            }
        });
        // Nunca sobre uno mismo: ver una solicitud propia (aprobada o rechazada) genera expectativa
        if ($miId) {
            $query->where('empleado_id', '!=', $miId);
        }

        if ($request->filled('tipo_aumento_id')) {
            $query->where('tipo_aumento_id', $request->tipo_aumento_id);
        }

        $cambios = $query->get();
        $data = $this->enrichWithEmpleadoData($cambios->toArray());

        // Nombres de quien solicitó y del gerente que aprueba
        $ids = $cambios->pluck('solicitado_por_id')->merge($cambios->pluck('gerente_aprobador_id'))->filter()->unique()->all();
        $nombres = empty($ids) ? collect() : DB::connection('pgsql')->table('empleados')->whereIn('id', $ids)
            ->selectRaw("id, TRIM(nombres || ' ' || apellidos) AS n")->pluck('n', 'id');

        $data = array_map(function ($c) use ($miId, $esGF, $nombres) {
            $c['solicitado_por_nombre'] = $nombres[$c['solicitado_por_id']] ?? null;
            $c['gerente_nombre']        = $c['gerente_aprobador_id'] ? ($nombres[$c['gerente_aprobador_id']] ?? null) : null;
            $c['documento_url'] = $this->urlDocumento($c['documento_ruta'] ?? null);
            $c['puede_resolver'] = ($c['estado'] === 'pendiente_gerente' && $miId && (int) $c['gerente_aprobador_id'] === $miId)
                || ($c['estado'] === 'pendiente' && $esGF);
            return $c;
        }, $data);

        return response()->json(['success' => true, 'data' => $data]);
    }

    /**
     * POST /api/rrhh/cambios-salariales
     */
    public function store(Request $request): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request) {
            $jefe = $this->getJefeEmpleado();

            $validated = $request->validate([
                'empleado_id'     => 'required|integer',
                'tipo_aumento_id' => 'required|exists:rrhh.tipos_aumento_salarial,id',
                'salario_anterior'=> 'required|numeric|min:0',
                'salario_nuevo'   => 'required|numeric|min:0|gt:salario_anterior',
                'fecha_efectiva'  => 'required|date',
                'justificacion'   => 'nullable|string|max:1000',
            ]);

            if ((int) $validated['empleado_id'] === (int) $jefe->id) {
                return response()->json(['success' => false, 'message' => 'No puedes solicitar un cambio salarial para ti.'], 422);
            }

            // Solo la jefatura del colaborador (también aplica a RRHH: solo para su propia gente)
            if (!in_array((int) $validated['empleado_id'], $this->genteDelJefe((int) $jefe->id), true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Solo la jefatura del colaborador puede solicitar nivelaciones y aumentos salariales.',
                ], 403);
            }

            // ¿Pasa por el gerente del área o va directo a Finanzas?
            $gfId      = $this->gerenteFinancieroId();
            $gerenteId = $this->esCargoGerente((int) $jefe->id) ? null : $this->gerenteSuperior((int) $jefe->id);
            if ($gerenteId !== null && ($gerenteId === $gfId || $gerenteId === (int) $jefe->id)) {
                $gerenteId = null;
            }

            $porcentaje = $validated['salario_anterior'] > 0
                ? round((($validated['salario_nuevo'] - $validated['salario_anterior']) / $validated['salario_anterior']) * 100, 2)
                : null;

            $cambio = CambioSalarial::create(array_merge($validated, [
                'solicitado_por_id'    => $jefe->id,
                'gerente_aprobador_id' => $gerenteId,
                'porcentaje'           => $porcentaje,
                'estado'               => $gerenteId ? 'pendiente_gerente' : 'pendiente',
                'aprobacion_token'     => (string) Str::uuid(),
                'aud_usuario'          => Auth::user()->email,
            ]));

            $cambio->load('tipoAumento');
            $enriched = $this->enrichWithEmpleadoData([$cambio->toArray()])[0];

            if ($gerenteId) {
                $this->notificarRevisor($cambio, $gerenteId, 'gerente');
            } elseif ($gfId) {
                $this->notificarRevisor($cambio, $gfId, 'finanzas');
            }

            return response()->json(['success' => true, 'data' => $enriched], 201);
        });
    }

    /**
     * GET /api/rrhh/cambios-salariales/{id}
     */
    public function show(int $id): JsonResponse
    {
        $cambio = CambioSalarial::with('tipoAumento')->findOrFail($id);
        if (!$this->esInvolucrado($cambio)) {
            return response()->json(['success' => false, 'message' => 'No tienes acceso a esta solicitud.'], 403);
        }
        $item = $this->enrichWithEmpleadoData([$cambio->toArray()])[0];
        $item['documento_url'] = $this->urlDocumento($cambio->documento_ruta);

        return response()->json(['success' => true, 'data' => $item]);
    }

    /**
     * GET /api/rrhh/cambios-salariales/{id}/presign — URL para subir el documento de respaldo.
     */
    public function presignDocumento(Request $request, int $id): JsonResponse
    {
        $cambio = CambioSalarial::findOrFail($id);
        if (!$this->puedeAdjuntar($cambio)) {
            return response()->json(['success' => false, 'message' => 'Solo quien solicitó puede adjuntar documentos.'], 403);
        }

        $ext  = preg_replace('/[^a-z0-9]/', '', strtolower((string) $request->query('ext', 'pdf'))) ?: 'pdf';
        $mime = (string) $request->query('mime', 'application/pdf');
        $key  = "rrhh/cambios_salariales/{$id}_" . uniqid('doc_', true) . ".{$ext}";

        $client = $this->s3Client();
        $cmd    = $client->getCommand('PutObject', [
            'Bucket'      => config('filesystems.disks.s3.bucket'),
            'Key'         => $key,
            'ContentType' => $mime,
        ]);

        return response()->json([
            'success'       => true,
            'presigned_url' => (string) $client->createPresignedRequest($cmd, '+15 minutes')->getUri(),
            'key'           => $key,
        ]);
    }

    /**
     * PATCH /api/rrhh/cambios-salariales/{id}/documento — guarda la referencia del documento subido.
     */
    public function confirmarDocumento(Request $request, int $id): JsonResponse
    {
        $cambio = CambioSalarial::findOrFail($id);
        if (!$this->puedeAdjuntar($cambio)) {
            return response()->json(['success' => false, 'message' => 'Solo quien solicitó puede adjuntar documentos.'], 403);
        }

        $data = $request->validate([
            'key'    => 'required|string|starts_with:rrhh/cambios_salariales/' . $id . '_',
            'nombre' => 'nullable|string|max:255',
            'mime'   => 'nullable|string|max:100',
        ]);

        if ($cambio->documento_ruta) {
            $this->s3DeleteKey($cambio->documento_ruta);
        }

        $cambio->update([
            'documento_ruta'   => $data['key'],
            'documento_nombre' => $data['nombre'] ?? basename($data['key']),
            'documento_mime'   => $data['mime'] ?? null,
        ]);

        return response()->json([
            'success'          => true,
            'documento_url'    => $this->urlDocumento($data['key']),
            'documento_nombre' => $cambio->documento_nombre,
            'documento_mime'   => $cambio->documento_mime,
        ]);
    }

    /**
     * DELETE /api/rrhh/cambios-salariales/{id}/documento
     */
    public function eliminarDocumento(int $id): JsonResponse
    {
        $cambio = CambioSalarial::findOrFail($id);
        if (!$this->puedeAdjuntar($cambio)) {
            return response()->json(['success' => false, 'message' => 'Solo quien solicitó puede quitar el documento.'], 403);
        }
        if ($cambio->documento_ruta) {
            $this->s3DeleteKey($cambio->documento_ruta);
        }
        $cambio->update(['documento_ruta' => null, 'documento_nombre' => null, 'documento_mime' => null]);

        return response()->json(['success' => true, 'message' => 'Documento eliminado.']);
    }

    private function puedeAdjuntar(CambioSalarial $cambio): bool
    {
        return in_array($cambio->estado, self::PENDIENTES, true)
            && (int) $cambio->solicitado_por_id === $this->miEmpleadoId();
    }

    /** Quien solicitó, el gerente que aprueba o el Gerente Financiero (nunca la persona afectada). */
    private function esInvolucrado(CambioSalarial $cambio): bool
    {
        $miId = $this->miEmpleadoId();
        if (!$miId || (int) $cambio->empleado_id === $miId) return false;
        return (int) $cambio->solicitado_por_id === $miId
            || (int) $cambio->gerente_aprobador_id === $miId
            || ($this->esGerenteFinanciero() && $cambio->estado !== 'pendiente_gerente');
    }

    private function urlDocumento(?string $ruta): ?string
    {
        if (!$ruta) return null;
        try { return $this->s3TemporaryUrl($ruta, 60); } catch (\Throwable) { return null; }
    }

    private function s3DeleteKey(string $key): void
    {
        try {
            $this->s3Client()->deleteObject(['Bucket' => config('filesystems.disks.s3.bucket'), 'Key' => $key]);
        } catch (\Throwable) {
            // ignorar
        }
    }

    /**
     * PUT /api/rrhh/cambios-salariales/{id}
     * - estado=aprobado|rechazado: solo quien está en turno (gerente del área o Gerente Financiero).
     * - Corrección de datos: solo mientras esté pendiente, por quien solicitó o RRHH admin.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request, $id) {
            $cambio = CambioSalarial::with('tipoAumento')->findOrFail($id);

            $validated = $request->validate([
                'tipo_aumento_id' => 'sometimes|exists:rrhh.tipos_aumento_salarial,id',
                'salario_anterior'=> 'sometimes|numeric|min:0',
                'salario_nuevo'   => 'sometimes|numeric|min:0',
                'fecha_efectiva'  => 'sometimes|date',
                'justificacion'   => 'nullable|string|max:1000',
                'motivo_rechazo'  => 'nullable|string|max:500',
                'estado'          => 'sometimes|in:aprobado,rechazado',
            ]);

            if (isset($validated['estado'])) {
                if (!$this->esSuTurno($cambio)) {
                    return response()->json(['success' => false, 'message' => 'Esta solicitud no está pendiente de tu aprobación.'], 403);
                }
                if ($validated['estado'] === 'rechazado' && empty(trim($validated['motivo_rechazo'] ?? ''))) {
                    return response()->json(['success' => false, 'message' => 'El motivo de rechazo es obligatorio.'], 422);
                }
                $this->resolver(
                    $cambio,
                    $validated['estado'] === 'aprobado' ? 'aprobar' : 'rechazar',
                    $validated['motivo_rechazo'] ?? null,
                    Auth::user()->email,
                );
                $cambio->refresh()->load('tipoAumento');
                return response()->json(['success' => true, 'data' => $this->enrichWithEmpleadoData([$cambio->toArray()])[0]]);
            }

            if (!in_array($cambio->estado, self::PENDIENTES, true)) {
                return response()->json(['success' => false, 'message' => 'Solo se pueden corregir solicitudes pendientes.'], 422);
            }
            $miId = $this->miEmpleadoId();
            if (!$this->esAdminRrhh() && (int) $cambio->solicitado_por_id !== $miId) {
                return response()->json(['success' => false, 'message' => 'Solo quien solicitó puede corregir la solicitud.'], 403);
            }

            unset($validated['motivo_rechazo']);
            $anterior = $validated['salario_anterior'] ?? $cambio->salario_anterior;
            $nuevo    = $validated['salario_nuevo']    ?? $cambio->salario_nuevo;
            if (isset($validated['salario_anterior']) || isset($validated['salario_nuevo'])) {
                $validated['porcentaje'] = $anterior > 0 ? round((($nuevo - $anterior) / $anterior) * 100, 2) : null;
            }

            $cambio->update(array_merge($validated, ['aud_usuario' => Auth::user()->email]));
            $cambio->load('tipoAumento');

            return response()->json(['success' => true, 'data' => $cambio]);
        });
    }

    /**
     * DELETE /api/rrhh/cambios-salariales/{id}
     * Solo solicitudes pendientes; un cambio aprobado o aplicado es constancia y no se borra.
     */
    public function destroy(int $id): JsonResponse
    {
        return $this->captureAndRespond(request(), function () use ($id) {
            $cambio = CambioSalarial::findOrFail($id);
            if (!in_array($cambio->estado, self::PENDIENTES, true)) {
                return response()->json(['success' => false, 'message' => 'Solo se pueden eliminar solicitudes pendientes.'], 422);
            }
            if (!$this->esAdminRrhh() && (int) $cambio->solicitado_por_id !== $this->miEmpleadoId()) {
                return response()->json(['success' => false, 'message' => 'Solo quien solicitó puede eliminar la solicitud.'], 403);
            }
            $cambio->delete();
            return response()->json(['success' => true, 'message' => 'Cambio salarial eliminado.']);
        });
    }

    // ─── Revisión por email (rutas públicas, sin auth) ────────────────────────

    /**
     * GET /api/public/nivelacion-revision/{token}
     */
    public function mostrarRevision(string $token): JsonResponse
    {
        $cambio = CambioSalarial::with('tipoAumento')->where('aprobacion_token', $token)->first();

        if (!$cambio) {
            return response()->json(['success' => false, 'message' => 'Enlace inválido o expirado.'], 404);
        }

        $enriched = $this->enrichWithEmpleadoData([$cambio->toArray()])[0];

        return response()->json([
            'success' => true,
            'data' => [
                'id'               => $cambio->id,
                'estado'           => $cambio->estado,
                'etapa'            => $cambio->estado === 'pendiente_gerente' ? 'gerente' : 'finanzas',
                'empleado_nombre'  => $enriched['empleado_nombre'] ?? '—',
                'cargo_nombre'     => $enriched['cargo_nombre'] ?? '—',
                'sucursal_nombre'  => $enriched['sucursal_nombre'] ?? '—',
                'tipo_aumento'     => $cambio->tipoAumento?->nombre ?? '—',
                'salario_anterior' => $cambio->salario_anterior,
                'salario_nuevo'    => $cambio->salario_nuevo,
                'porcentaje'       => $cambio->porcentaje,
                'fecha_efectiva'   => $cambio->fecha_efectiva?->format('Y-m-d'),
                'justificacion'    => $cambio->justificacion,
                'motivo_rechazo'   => $cambio->motivo_rechazo,
            ],
        ]);
    }

    /**
     * POST /api/public/nivelacion-revision/{token}
     * Procesa la aprobación o rechazo desde el correo (sin auth). El token es de la etapa en curso:
     * al aprobar el gerente se genera uno nuevo para Finanzas.
     */
    public function procesarRevision(Request $request, string $token): JsonResponse
    {
        $cambio = CambioSalarial::with('tipoAumento')->where('aprobacion_token', $token)->first();

        if (!$cambio) {
            return response()->json(['success' => false, 'message' => 'Enlace inválido o expirado.'], 404);
        }

        if (!in_array($cambio->estado, self::PENDIENTES, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Esta solicitud ya fue ' . (in_array($cambio->estado, ['aprobado'], true) ? 'aprobada' : 'rechazada') . '.',
                'estado'  => $cambio->estado,
            ], 409);
        }

        $validated = $request->validate([
            'accion'          => 'required|in:aprobar,rechazar',
            'motivo_rechazo'  => 'nullable|string|max:500',
        ]);

        if ($validated['accion'] === 'rechazar' && empty(trim($validated['motivo_rechazo'] ?? ''))) {
            return response()->json(['success' => false, 'message' => 'El motivo de rechazo es obligatorio.'], 422);
        }

        if ($cambio->test_notif_para) {
            Mail::alwaysTo($cambio->test_notif_para);
        }

        $etapa  = $cambio->estado === 'pendiente_gerente' ? 'gerente' : 'finanzas';
        $estado = $this->resolver($cambio, $validated['accion'], $validated['motivo_rechazo'] ?? null, 'revision-email');
        $tipo   = $cambio->tipoAumento?->nombre ?? 'Cambio salarial';

        $mensaje = match (true) {
            $estado === 'rechazado'                     => "{$tipo} rechazada. Se notificó a quien la solicitó.",
            $etapa === 'gerente'                        => "{$tipo} aprobada. Se envió al Gerente Financiero para su aplicación.",
            $cambio->fresh()->aplicado_en !== null      => "{$tipo} aplicada. El salario quedó actualizado y se notificó el cambio.",
            default                                     => "{$tipo} aprobada. El salario se actualizará el " . $cambio->fecha_efectiva?->format('d/m/Y') . '.',
        };

        return response()->json([
            'success' => true,
            'estado'  => $estado === 'pendiente' ? 'aprobado' : $estado,
            'etapa'   => $etapa,
            'message' => $mensaje,
        ]);
    }

    // ─── Aplicación del cambio ────────────────────────────────────────────────

    /**
     * Aplica los cambios aprobados cuya fecha efectiva ya llegó (comando diario rrhh:aplicar-cambios-salariales).
     */
    public function aplicarProgramados(): int
    {
        $pendientes = CambioSalarial::with('tipoAumento')
            ->where('estado', 'aprobado')
            ->whereNull('aplicado_en')
            ->whereDate('fecha_efectiva', '<=', now()->toDateString())
            ->get();

        $ok = 0;
        foreach ($pendientes as $cambio) {
            if ($this->aplicar($cambio, 'sistema (fecha efectiva)')) $ok++;
        }
        return $ok;
    }

    /**
     * Modifica el salario del colaborador, deja constancia y notifica el cambio.
     */
    private function aplicar(CambioSalarial $cambio, string $aplicadoPor): bool
    {
        try {
            $empleado = Empleado::find($cambio->empleado_id);
            if (!$empleado) return false;

            // Eloquent para que el observer replique el salario a la base de RRHH.
            // salario_manual=true evita que una sincronización externa lo sobrescriba.
            $empleado->update([
                'salario_base'   => $cambio->salario_nuevo,
                'salario_manual' => true,
                'aud_usuario'    => $aplicadoPor,
            ]);

            $cambio->update([
                'aplicado_en'  => now(),
                'aplicado_por' => $aplicadoPor,
                'aud_usuario'  => $aplicadoPor,
            ]);

            $this->notificarCambioAplicado($cambio);
            return true;
        } catch (\Throwable $e) {
            Log::error('RRHH: error aplicando cambio salarial', ['id' => $cambio->id, 'error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Resuelve la etapa en curso. Devuelve el nuevo estado.
     */
    private function resolver(CambioSalarial $cambio, string $accion, ?string $motivo, string $por): string
    {
        $cambio->loadMissing('tipoAumento');

        if ($accion === 'rechazar') {
            $cambio->update([
                'estado'         => 'rechazado',
                'motivo_rechazo' => trim((string) $motivo),
                'gerente_resuelto_en' => $cambio->estado === 'pendiente_gerente' ? now() : $cambio->gerente_resuelto_en,
                'aud_usuario'    => $por,
            ]);
            $this->notificarResultado($cambio, 'rechazado');
            return 'rechazado';
        }

        // Aprobación del gerente del área → pasa a Finanzas con un token nuevo
        if ($cambio->estado === 'pendiente_gerente') {
            $cambio->update([
                'estado'              => 'pendiente',
                'gerente_resuelto_en' => now(),
                'aprobacion_token'    => (string) Str::uuid(),
                'aud_usuario'         => $por,
            ]);
            if ($gfId = $this->gerenteFinancieroId()) {
                $this->notificarRevisor($cambio, $gfId, 'finanzas');
            }
            return 'pendiente';
        }

        // Aprobación de Finanzas → se aplica hoy o en la fecha efectiva
        $cambio->update([
            'estado'               => 'aprobado',
            'aprobado_finanzas_en' => now(),
            'aud_usuario'          => $por,
        ]);

        if ($cambio->fecha_efectiva && $cambio->fecha_efectiva->toDateString() <= now()->toDateString()) {
            $this->aplicar($cambio, $por);
        } else {
            $this->notificarResultado($cambio, 'aprobado');
        }
        return 'aprobado';
    }

    // ─── Jerarquía ────────────────────────────────────────────────────────────

    private function miEmpleadoId(): ?int
    {
        $id = DB::connection('pgsql')->table('empleados')->where('user_id', Auth::id())->value('id');
        return $id ? (int) $id : null;
    }

    private function esSuTurno(CambioSalarial $cambio): bool
    {
        if ($cambio->estado === 'pendiente_gerente') {
            return $this->miEmpleadoId() !== null && (int) $cambio->gerente_aprobador_id === $this->miEmpleadoId();
        }
        return $cambio->estado === 'pendiente' && $this->esGerenteFinanciero();
    }

    /** Gente del jefe: su área en el organigrama y, para jefaturas de sucursal, su equipo asignado. */
    private function genteDelJefe(int $jefeId): array
    {
        $gente = $this->areaPorJerarquia($jefeId) ?? [];
        // RRHH (admin/analistas) solo cuenta su gente por organigrama, no "todos"
        if (!$this->esAdminRrhh() && !$this->esAnalistaRrhh()) {
            $gente = array_merge($gente, $this->getSubordinadosIds());
        }
        return array_values(array_unique(array_map('intval', $gente)));
    }

    private function esCargoGerente(int $empleadoId): bool
    {
        return DB::connection('pgsql')->table('empleados as e')
            ->join('cargos as c', 'c.id', '=', 'e.cargo_id')
            ->where('e.id', $empleadoId)
            ->where('c.nombre', 'ILIKE', 'GERENTE%')
            ->exists();
    }

    /**
     * Gerente del área de quien solicita: el jefe del departamento superior en el organigrama.
     * Sucursales (restaurantes) → Gerencia de Operaciones.
     */
    private function gerenteSuperior(int $jefeId): ?int
    {
        $pg = DB::connection('pgsql');

        if ($this->esEmpleadoDeRestaurante($jefeId)) {
            $ops = $this->gerenciaOpsEmpleadoId();
            if ($ops && $ops !== $jefeId) return $ops;
        }

        $propios = $pg->table('departamentos')->where('jefe_empleado_id', $jefeId)->where('activo', true)->pluck('parent_id')->filter()->all();
        if (!empty($propios)) {
            $cola = $propios;                                   // jefe de unidad: sube desde la unidad superior
        } else {
            $dep  = $pg->table('empleados')->where('id', $jefeId)->value('departamento_id');
            $cola = $dep ? [$dep] : [];                         // sin unidad a cargo: desde su propia unidad
        }

        $vistos = [];
        for ($i = 0; $i < 20 && !empty($cola); $i++) {
            $depId = array_shift($cola);
            if (isset($vistos[$depId])) continue;
            $vistos[$depId] = true;

            $d = $pg->table('departamentos as d')
                ->leftJoin('empleados as e', function ($j) { $j->on('e.id', '=', 'd.jefe_empleado_id')->where('e.activo', true); })
                ->where('d.id', $depId)
                ->first(['d.parent_id', 'e.id as jefe_id']);
            if (!$d) continue;
            if ($d->jefe_id && (int) $d->jefe_id !== $jefeId) return (int) $d->jefe_id;
            if ($d->parent_id) $cola[] = $d->parent_id;
        }
        return null;
    }

    private function gerenciaOpsEmpleadoId(): ?int
    {
        $id = DB::connection('pgsql')->table('role_user as ru')
            ->join('roles as r', 'r.id', '=', 'ru.role_id')
            ->join('empleados as e', 'e.user_id', '=', 'ru.user_id')
            ->where('r.codigo', 'gerencia_ops')
            ->where('r.system_id', self::RRHH_SYSTEM_ID)
            ->where('e.activo', true)
            ->orderBy('e.id')
            ->value('e.id');
        return $id ? (int) $id : null;
    }

    private function gerenteFinancieroId(): ?int
    {
        $id = DB::connection('pgsql')->table('departamentos')
            ->where('nombre', 'GERENCIA FINANCIERA')
            ->value('jefe_empleado_id');
        return $id ? (int) $id : null;
    }

    private function esGerenteFinanciero(): bool
    {
        $gf = $this->gerenteFinancieroId();
        return $gf !== null && $gf === $this->miEmpleadoId();
    }

    // ─── Notificaciones ───────────────────────────────────────────────────────

    private function detalles(CambioSalarial $cambio): array
    {
        $e = $this->enrichWithEmpleadoData([$cambio->toArray()])[0];
        $solicitante = $cambio->solicitado_por_id
            ? DB::connection('pgsql')->table('empleados')->where('id', $cambio->solicitado_por_id)->selectRaw("TRIM(nombres || ' ' || apellidos) AS n")->value('n')
            : null;

        return array_filter([
            'Tipo'             => $cambio->tipoAumento?->nombre ?? '—',
            'Salario anterior' => '$' . number_format((float) $cambio->salario_anterior, 2),
            'Salario nuevo'    => '$' . number_format((float) $cambio->salario_nuevo, 2),
            'Porcentaje'       => $cambio->porcentaje !== null ? $cambio->porcentaje . '%' : '—',
            'Fecha efectiva'   => $cambio->fecha_efectiva?->format('d/m/Y') ?? '—',
            'Justificación'    => $cambio->justificacion ?: null,
            'Cargo'            => $e['cargo_nombre'] ?? '—',
            'Sucursal'         => $e['sucursal_nombre'] ?? '—',
            'Solicitado por'   => $solicitante,
            'Motivo del rechazo' => $cambio->estado === 'rechazado' ? $cambio->motivo_rechazo : null,
        ], fn ($v) => $v !== null && $v !== '');
    }

    private function nombreEmpleado(CambioSalarial $cambio): string
    {
        return $this->enrichWithEmpleadoData([$cambio->toArray()])[0]['empleado_nombre'] ?? 'Empleado #' . $cambio->empleado_id;
    }

    private function rutaFrontend(CambioSalarial $cambio): string
    {
        return ($cambio->tipoAumento?->codigo === 'NIVELACION') ? 'modificaciones/nivelacion-salarial' : 'modificaciones/aumento-salarial';
    }

    /** Usuario (nombre, email) de un empleado. */
    private function usuarioDe(?int $empleadoId): ?object
    {
        if (!$empleadoId) return null;
        return DB::connection('pgsql')->table('empleados as e')
            ->join('users as u', 'u.id', '=', 'e.user_id')
            ->where('e.id', $empleadoId)
            ->whereNotNull('u.email')
            ->first(['u.name', 'u.email']);
    }

    private function enviar(object $user, string $tipo, string $mensaje, CambioSalarial $cambio, string $logTipo, ?string $aprobarUrl = null, ?string $rechazarUrl = null): void
    {
        // La persona a la que se le cambia el salario nunca recibe estos correos
        $afectado = $this->usuarioDe((int) $cambio->empleado_id);
        if ($afectado && strcasecmp($afectado->email, $user->email) === 0) return;

        try {
            $baseUrl  = rtrim(config('app.frontend_rrhh_url', 'https://www.talentohumano.cervezacadejo.com'), '/');
            $mailable = new NotificacionAlEmpleado(
                tipo:               $tipo,
                empleadoNombre:     $this->nombreEmpleado($cambio),
                mensaje:            $mensaje,
                detalles:           $this->detalles($cambio),
                linkUrl:            "{$baseUrl}/" . $this->rutaFrontend($cambio),
                destinatarioNombre: $user->name,
                aprobarUrl:         $aprobarUrl,
                rechazarUrl:        $rechazarUrl,
            );
            Mail::to($user->email)->send($mailable);

            DB::connection('pgsql')->table('email_logs')->insert([
                'sistema'         => 'rrhh',
                'tipo'            => $logTipo,
                'destinatario'    => $user->email,
                'asunto'          => $mailable->envelope()->subject,
                'estado'          => 'enviado',
                'enviado_por'     => Auth::user()?->email ?? 'sistema',
                'referencia_tipo' => 'empleado',
                'created_at'      => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('RRHH: error enviando notificación de cambio salarial', ['tipo' => $logTipo, 'error' => $e->getMessage()]);
        }
    }

    /** Correo con botones aprobar/rechazar para el gerente del área o el Gerente Financiero. */
    private function notificarRevisor(CambioSalarial $cambio, int $revisorId, string $etapa): void
    {
        $user = $this->usuarioDe($revisorId);
        if (!$user) return;

        $baseUrl = rtrim(config('app.frontend_rrhh_url', 'https://www.talentohumano.cervezacadejo.com'), '/');
        $tipo    = $cambio->tipoAumento?->nombre ?? 'Cambio salarial';
        $mensaje = $etapa === 'gerente'
            ? "La jefatura de tu área solicitó una {$tipo}. Revísala; si la apruebas pasa al Gerente Financiero para su aplicación."
            : "Hay una {$tipo} pendiente de aplicación. Al aprobarla, el salario del colaborador se actualizará en la fecha efectiva.";

        $this->enviar(
            $user,
            "{$tipo} — Pendiente de " . ($etapa === 'gerente' ? 'aprobación' : 'aplicación'),
            $mensaje,
            $cambio,
            $etapa === 'gerente' ? 'cambio_salarial_gerente' : 'notificacion_gerente_financiero',
            "{$baseUrl}/nivelacion/revision/{$cambio->aprobacion_token}?accion=aprobar",
            "{$baseUrl}/nivelacion/revision/{$cambio->aprobacion_token}?accion=rechazar",
        );
    }

    /** Aprobado con fecha futura o rechazado: avisa a quien solicitó (y al gerente si ya había aprobado). */
    private function notificarResultado(CambioSalarial $cambio, string $estado): void
    {
        $tipo = $cambio->tipoAumento?->nombre ?? 'Cambio salarial';
        $mensaje = $estado === 'aprobado'
            ? "La {$tipo} fue aprobada por el Gerente Financiero. El salario se actualizará el " . $cambio->fecha_efectiva?->format('d/m/Y') . '.'
            : "La {$tipo} fue rechazada. Revisa el motivo en los detalles.";

        $ids = array_unique(array_filter([
            $cambio->solicitado_por_id,
            $cambio->gerente_resuelto_en ? $cambio->gerente_aprobador_id : null,
        ]));
        foreach ($ids as $id) {
            if ($u = $this->usuarioDe((int) $id)) {
                $this->enviar($u, "{$tipo} " . ($estado === 'aprobado' ? 'Aprobada' : 'Rechazada'), $mensaje, $cambio, 'cambio_salarial_resultado');
            }
        }
    }

    /** Cambio de salario aplicado: RRHH, técnico de planillas, quien solicitó y el gerente. */
    private function notificarCambioAplicado(CambioSalarial $cambio): void
    {
        $tipo    = $cambio->tipoAumento?->nombre ?? 'Cambio salarial';
        $mensaje = "Se aplicó la {$tipo}: el salario del colaborador quedó actualizado en el sistema desde el "
            . $cambio->fecha_efectiva?->format('d/m/Y') . '. Queda constancia en su expediente e historial de acciones.';

        $destinatarios = DB::connection('pgsql')->table('role_user as ru')
            ->join('roles as r', 'r.id', '=', 'ru.role_id')
            ->join('users as u', 'u.id', '=', 'ru.user_id')
            ->whereIn('r.codigo', ['rrhh_admin', 'tecnico_planillas'])
            ->where('r.system_id', self::RRHH_SYSTEM_ID)
            ->whereNotNull('u.email')
            ->where(function ($q) { $q->where('r.codigo', 'tecnico_planillas')->orWhere('u.recibe_notif_rrhh', true); })
            ->whereNotIn('u.email', ['david@cervezacadejo.com', 'juanlopez@cervezacadejo.com'])
            ->get(['u.name', 'u.email'])
            ->keyBy(fn ($u) => strtolower($u->email));

        foreach ([$cambio->solicitado_por_id, $cambio->gerente_aprobador_id] as $id) {
            if ($u = $this->usuarioDe($id ? (int) $id : null)) {
                $destinatarios->put(strtolower($u->email), $u);
            }
        }

        foreach ($destinatarios as $u) {
            $this->enviar($u, 'Cambio de Salario Aplicado', $mensaje, $cambio, 'cambio_salarial_aplicado');
        }
    }
}
