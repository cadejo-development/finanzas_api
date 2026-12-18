<?php

namespace App\Http\Controllers\Api\RRHH;

use App\Http\Controllers\Controller;
use App\Mail\RRHH\AccionPersonalNotificacion;
use App\Mail\RRHH\NotificacionAlEmpleado;
use App\Mail\RRHH\SolicitudAprobacion;
use App\Models\Empleado;
use App\Services\RRHH\SupervisorChainService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

/**
 * Controlador base para el módulo RRHH.
 * Provee helpers para resolver el empleado del jefe autenticado
 * y obtener su listado de subordinados desde la DB core (pgsql).
 *
 * Roles:
 *  - rrhh_admin : ve y gestiona todos los empleados (opcionalmente filtrado por
 *                 ?sucursal_id=N o ?departamento_id=N en el request).
 *  - jefatura   : ve y gestiona solo los empleados de su departamento/sucursal.
 */
abstract class RRHHBaseController extends Controller
{
    // ID del sistema RRHH en la tabla systems/roles
    protected const RRHH_SYSTEM_ID = 5;

    /**
     * Devuelve el usuario "efectivo" para filtrar datos:
     *  - En GETs con X-View-As (y el auth real es rrhh_admin): devuelve el usuario inspeccionado.
     *  - En cualquier otro caso: devuelve el usuario autenticado real.
     *
     * Esto asegura que ViewAs solo afecta lecturas, nunca escrituras,
     * y que el header solo puede usarlo un rrhh_admin.
     */
    protected function getEffectiveUser(): \App\Models\User
    {
        if (
            request()->isMethod('GET')
            && Auth::user()->hasRole('rrhh_admin', self::RRHH_SYSTEM_ID)
        ) {
            $viewAsId = request()->header('X-View-As');
            if ($viewAsId) {
                $viewAsUser = \App\Models\User::find((int) $viewAsId);
                if ($viewAsUser) {
                    return $viewAsUser;
                }
            }
        }

        return Auth::user();
    }

    /** Devuelve el nombre de usuario (parte antes del @) del usuario autenticado. */
    protected function creadoPor(): string
    {
        $empleado = Empleado::where('user_id', Auth::id())
            ->select('nombres', 'apellidos')
            ->first();

        if ($empleado) {
            $nombre   = explode(' ', trim($empleado->nombres))[0]   ?? '';
            $apellido = explode(' ', trim($empleado->apellidos))[0]  ?? '';
            return trim($nombre . ' ' . $apellido);
        }

        $email = Auth::user()?->email ?? '';
        return strtok($email, '@') ?: $email;
    }

    /**
     * Indica si el usuario EFECTIVO tiene rol rrhh_admin (scoped al sistema RRHH).
     */
    protected function esAdminRrhh(): bool
    {
        return $this->getEffectiveUser()->hasRole('rrhh_admin', self::RRHH_SYSTEM_ID);
    }

    /**
     * Override temporal para editar horarios de días pasados (bypass del límite 03:00 AM).
     * Se activa con: DB::table('cache')->updateOrInsert(['key'=>'horarios_override_user_{id}'],
     *   ['value'=>now('America/El_Salvador')->endOfDay(), 'created_at'=>now(), 'updated_at'=>now()])
     */
    protected function tieneOverrideHorarios(): bool
    {
        $userId = $this->getEffectiveUser()?->id;
        if (!$userId) return false;
        $row = DB::table('cache')->where('key', "horarios_override_user_{$userId}")->first();
        if (!$row) return false;
        return Carbon::parse($row->value)->isFuture();
    }

    /**
     * Indica si el usuario EFECTIVO tiene rol gerencia_ops (scoped al sistema RRHH).
     */
    protected function esGerenciaOps(): bool
    {
        return $this->getEffectiveUser()->hasRole('gerencia_ops', self::RRHH_SYSTEM_ID);
    }

    /**
     * Indica si el usuario EFECTIVO es analista RRHH (senior o junior).
     * Ambos niveles tienen acceso a todos los empleados, como rrhh_admin.
     */
    protected function esAnalistaRrhh(): bool
    {
        $user = $this->getEffectiveUser();
        return $user->hasRole('rrhh_analista', self::RRHH_SYSTEM_ID)
            || $user->hasRole('rrhh_analista_jr', self::RRHH_SYSTEM_ID);
    }

    /**
     * Indica si el usuario EFECTIVO es empleado-solo en el sistema RRHH.
     * Un analista NO es empleado-solo aunque también tenga el rol empleado.
     */
    protected function esEmpleado(): bool
    {
        $user = $this->getEffectiveUser();
        return $user->hasRole('empleado', self::RRHH_SYSTEM_ID)
            && ! $user->hasRole('rrhh_admin', self::RRHH_SYSTEM_ID)
            && ! $user->hasRole('jefatura', self::RRHH_SYSTEM_ID)
            && ! $user->hasRole('gerencia_ops', self::RRHH_SYSTEM_ID)
            && ! $user->hasRole('rrhh_analista', self::RRHH_SYSTEM_ID)
            && ! $user->hasRole('rrhh_analista_jr', self::RRHH_SYSTEM_ID);
    }

    /**
     * Retorna el registro Empleado del usuario EFECTIVO.
     * Para rrhh_admin no es obligatorio tener empleado vinculado (retorna null).
     */
    protected function getJefeEmpleado(): Empleado
    {
        $empleado = Empleado::where('user_id', $this->getEffectiveUser()->id)->first();

        if (!$empleado) {
            abort(403, 'El usuario autenticado no tiene un empleado vinculado.');
        }

        return $empleado;
    }

    /**
     * Retorna los IDs del universo de empleados que puede gestionar el usuario:
     *  - rrhh_admin : todos los empleados activos (filtrable por sucursal_id/departamento_id del request).
     *  - jefatura   : subordinados de TODOS los departamentos/sucursales a su cargo.
     *                 Prioridad: (1) departamentos donde es jefe_empleado_id,
     *                            (2) sucursales en empleado_jefaturas,
     *                            (3) sucursal propia del usuario (fallback legacy).
     */
    protected function getSubordinadosIds(): array
    {
        if ($this->esAdminRrhh()) {
            return $this->getTodosEmpleadosIds();
        }

        // Analistas RRHH: visibilidad total, igual que rrhh_admin
        if ($this->esAnalistaRrhh()) {
            return $this->getTodosEmpleadosIds();
        }

        // Técnico de planillas: visibilidad total (reportes de asistencia y horas)
        if ($this->getEffectiveUser()->hasRole('tecnico_planillas', self::RRHH_SYSTEM_ID)) {
            return $this->getTodosEmpleadosIds();
        }

        // Gerencia de Operaciones: ve TODOS los empleados de los departamentos
        // descendientes (restaurantes + sus sub-áreas), no solo los jefes directos.
        if ($this->esGerenciaOps()) {
            return $this->getSubordinadosGerenciaOps();
        }

        // Empleado con rol básico: solo ve sus propios registros
        if ($this->esEmpleado()) {
            $ownId = DB::connection('pgsql')
                ->table('empleados')
                ->where('user_id', $this->getEffectiveUser()->id)
                ->value('id');
            return $ownId ? [(int) $ownId] : [];
        }

        $user = $this->getEffectiveUser();

        $jefeEmpleadoId = DB::connection('pgsql')
            ->table('empleados')
            ->where('user_id', $user->id)
            ->value('id');

        if (!$jefeEmpleadoId) return [];

        // ── 1. Todos los departamentos donde este empleado es jefe ────────────
        $deptIds = DB::connection('pgsql')
            ->table('departamentos')
            ->where('jefe_empleado_id', $jefeEmpleadoId)
            ->where('activo', true)
            ->pluck('id')
            ->all();

        if (!empty($deptIds)) {
            // ── Empleados directos del equipo (en los depts donde es jefe) ───────
            $directIds = DB::connection('pgsql')
                ->table('empleados')
                ->whereIn('departamento_id', $deptIds)
                ->where('activo', true)
                ->where('id', '!=', $jefeEmpleadoId)
                ->pluck('id')
                ->map(fn($id) => (int) $id)
                ->toArray();

            // VER: toda el área (gente de todas las unidades de abajo y sus jefes).
            // Para APROBAR se usa getLineaDirectaIds().
            return array_values(array_unique(array_merge($directIds, $this->getSubordinadosGerenciaOps())));
        }

        // ── 2. Sin departamentos: buscar sucursales asignadas en empleado_jefaturas ──
        $jefaturaSucursalIds = DB::connection('pgsql')
            ->table('empleado_jefaturas')
            ->where('empleado_id', $jefeEmpleadoId)
            ->where('activo', true)
            ->whereNotNull('sucursal_id')
            ->pluck('sucursal_id')
            ->all();

        if (!empty($jefaturaSucursalIds)) {
            // Solo sucursales operativas (no áreas corporativas)
            $operativaIds = DB::connection('pgsql')
                ->table('sucursales as s')
                ->join('tipos_sucursal as ts', 'ts.id', '=', 's.tipo_sucursal_id')
                ->whereIn('s.id', $jefaturaSucursalIds)
                ->where('ts.codigo', 'operativa')
                ->pluck('s.id')
                ->all();

            if (!empty($operativaIds)) {
                return DB::connection('pgsql')
                    ->table('empleados')
                    ->whereIn('sucursal_id', $operativaIds)
                    ->where('activo', true)
                    ->where('id', '!=', $jefeEmpleadoId)
                    ->pluck('id')
                    ->all();
            }
        }

        // ── 3. Fallback legacy: sucursal propia del usuario efectivo ─────────
        $sucursalTipo = DB::connection('pgsql')
            ->table('sucursales as s')
            ->join('tipos_sucursal as ts', 'ts.id', '=', 's.tipo_sucursal_id')
            ->where('s.id', $user->sucursal_id)
            ->value('ts.codigo');

        if ($sucursalTipo === 'operativa') {
            return DB::connection('pgsql')
                ->table('empleados')
                ->where('sucursal_id', $user->sucursal_id)
                ->where('activo', true)
                ->pluck('id')
                ->filter(fn($id) => $id !== $jefeEmpleadoId)
                ->values()
                ->all();
        }

        return [];
    }

    /**
     * LÍNEA DIRECTA (para aprobar y resolver): la gente de las unidades donde es jefe
     * y los jefes de sus unidades inmediatas. Si una unidad hija no tiene jefe activo,
     * su gente sube a este jefe. RRHH admin/analistas resuelven todo.
     */
    protected function getLineaDirectaIds(): array
    {
        if ($this->esAdminRrhh() || $this->esAnalistaRrhh()) return $this->getTodosEmpleadosIds();
        if ($this->esEmpleado()) return [];

        $jefeEmpleadoId = DB::connection('pgsql')->table('empleados')
            ->where('user_id', $this->getEffectiveUser()->id)->value('id');
        if (!$jefeEmpleadoId) return [];

        $linea = $this->lineaPorJerarquia((int) $jefeEmpleadoId);
        if ($linea !== null) return $linea;
        // Jefaturas por sucursal (sin departamento): su gente es su línea directa
        return $this->esGerenciaOps() ? [] : $this->getSubordinadosIds();
    }

    /**
     * Línea directa según el organigrama, sin importar el rol del usuario.
     * null si la persona no es jefe de ninguna unidad.
     */
    protected function lineaPorJerarquia(int $jefeEmpleadoId): ?array
    {
        $pg = DB::connection('pgsql');
        $deptIds = $pg->table('departamentos')->where('jefe_empleado_id', $jefeEmpleadoId)->where('activo', true)->pluck('id')->all();
        if (empty($deptIds)) return null;

        $directIds = $pg->table('empleados')->whereIn('departamento_id', $deptIds)->where('activo', true)
            ->where('id', '!=', $jefeEmpleadoId)->pluck('id')->map(fn($id) => (int) $id)->all();

        // Jefes de las unidades inmediatamente inferiores; si una unidad no tiene jefe activo,
        // su gente sube a este jefe y se sigue bajando.
        $childJefeIds = [];
        $pend = $deptIds;
        $vistos = array_fill_keys($deptIds, true);
        while ($pend) {
            $hijos = $pg->table('departamentos as d')
                ->leftJoin('empleados as e', function ($j) { $j->on('e.id', '=', 'd.jefe_empleado_id')->where('e.activo', true); })
                ->whereIn('d.parent_id', $pend)->where('d.activo', true)
                ->get(['d.id', 'e.id as jefe_id']);
            $pend = [];
            foreach ($hijos as $h) {
                if (isset($vistos[$h->id])) continue;
                $vistos[$h->id] = true;
                if ($h->jefe_id && (int) $h->jefe_id !== $jefeEmpleadoId) {
                    $childJefeIds[] = (int) $h->jefe_id;
                } else {
                    $directIds = array_merge($directIds, $pg->table('empleados')->where('departamento_id', $h->id)
                        ->where('activo', true)->where('id', '!=', $jefeEmpleadoId)->pluck('id')->map(fn($id) => (int) $id)->all());
                    $pend[] = $h->id;
                }
            }
        }
        return array_values(array_unique(array_merge($directIds, $childJefeIds)));
    }

    /**
     * Toda el área según el organigrama (gente y jefes de todas las unidades de abajo),
     * sin importar el rol del usuario. null si la persona no es jefe de ninguna unidad.
     */
    protected function areaPorJerarquia(int $jefeEmpleadoId): ?array
    {
        $pg = DB::connection('pgsql');
        $deptIds = $pg->table('departamentos')->where('jefe_empleado_id', $jefeEmpleadoId)->where('activo', true)->pluck('id')->all();
        if (empty($deptIds)) return null;
        $in = implode(',', array_fill(0, count($deptIds), '?'));
        $rows = $pg->select(<<<SQL
            WITH RECURSIVE sub AS (
                SELECT id, jefe_empleado_id FROM departamentos WHERE id IN ({$in}) AND activo = true
                UNION ALL
                SELECT d.id, d.jefe_empleado_id FROM departamentos d JOIN sub s ON d.parent_id = s.id WHERE d.activo = true
            )
            SELECT DISTINCT e.id FROM empleados e
            WHERE e.activo = true AND e.id != ?
              AND (e.departamento_id IN (SELECT id FROM sub)
                   OR e.id IN (SELECT jefe_empleado_id FROM sub WHERE jefe_empleado_id IS NOT NULL))
        SQL, array_merge($deptIds, [$jefeEmpleadoId]));
        return collect($rows)->pluck('id')->map(fn($id) => (int) $id)->all();
    }

    /** ¿El usuario puede aprobar/rechazar la solicitud de este empleado? */
    protected function puedeResolver(int $empleadoId, ?int $aprobadorId = null): bool
    {
        if ($this->esAdminRrhh() || $this->esAnalistaRrhh()) return true;
        $propio = null;
        try { $propio = $this->getJefeEmpleado()->id; } catch (\Throwable) {}
        if ($propio && $aprobadorId && (int) $aprobadorId === (int) $propio) return true;
        return in_array($empleadoId, $this->getLineaDirectaIds(), true);
    }

    /**
     * Retorna TODOS los empleados activos de los departamentos descendientes
     * del árbol jerárquico de la persona con rol gerencia_ops.
     * Usa CTE recursiva para bajar todo el árbol de departamentos.
     */
    protected function getSubordinadosGerenciaOps(): array
    {
        $user = $this->getEffectiveUser();

        $jefeEmpleadoId = DB::connection('pgsql')
            ->table('empleados')
            ->where('user_id', $user->id)
            ->value('id');

        if (!$jefeEmpleadoId) return [];

        $deptIds = DB::connection('pgsql')
            ->table('departamentos')
            ->where('jefe_empleado_id', $jefeEmpleadoId)
            ->where('activo', true)
            ->pluck('id')
            ->all();

        if (empty($deptIds)) return [];

        $inPlaceholders = implode(',', array_fill(0, count($deptIds), '?'));
        $rows = DB::connection('pgsql')->select(<<<SQL
            WITH RECURSIVE all_sub_depts AS (
                SELECT id, jefe_empleado_id FROM departamentos
                WHERE id IN ({$inPlaceholders}) AND activo = true
                UNION ALL
                SELECT d.id, d.jefe_empleado_id FROM departamentos d
                INNER JOIN all_sub_depts s ON d.parent_id = s.id
                WHERE d.activo = true
            )
            SELECT DISTINCT e.id
            FROM empleados e
            WHERE e.activo = true
              AND e.id != ?
              AND (
                  e.departamento_id IN (SELECT id FROM all_sub_depts)
                  OR e.id IN (SELECT jefe_empleado_id FROM all_sub_depts WHERE jefe_empleado_id IS NOT NULL)
              )
        SQL, array_merge($deptIds, [$jefeEmpleadoId]));

        return collect($rows)
            ->pluck('id')
            ->map(fn($id) => (int) $id)
            ->all();
    }

    /**
     * Retorna todos los empleados activos (uso exclusivo de rrhh_admin).
     * Acepta filtros opcionales del request: sucursal_id, departamento_id.
     */
    protected function getTodosEmpleadosIds(): array
    {
        $request = request();

        $query = DB::connection('pgsql')
            ->table('empleados')
            ->where('activo', true)
            ->where('estado_contrato', '!=', 'suspendido');

        if ($sucursalId = $request->input('sucursal_id')) {
            $query->where('sucursal_id', (int) $sucursalId);
        }

        // El filtro por departamento se aplica en getEmpleadosFiltrados
        // via rrhh.departamento_empleado (tabla usada por el organigrama).
        // No filtrar aquí por pgsql.empleados.departamento_id para evitar
        // inconsistencias con la estructura del organigrama.

        return $query->pluck('id')->all();
    }

    /**
     * Igual que getTodosEmpleadosIds() pero incluye inactivos.
     * Usado en reportes que necesitan ver desvinculados recientes.
     */
    /**
     * Persona inactiva buscada explícitamente por su código (?codigo=1234): su historial se puede consultar
     * en incapacidades, permisos y vacaciones. Solo para quien ve a todo el personal (RRHH y técnico de planillas).
     */
    protected function inactivoPorCodigo(): array
    {
        $codigo = trim((string) request()->query('codigo', ''));
        if ($codigo === '') return [];
        $u = $this->getEffectiveUser();
        $puede = $this->esAdminRrhh() || $this->esAnalistaRrhh() || $u->hasRole('tecnico_planillas', self::RRHH_SYSTEM_ID);
        if (!$puede) return [];
        return DB::connection('pgsql')->table('empleados')
            ->where('codigo', $codigo)->where('activo', false)
            ->pluck('id')->map(fn ($i) => (int) $i)->all();
    }

    protected function getTodosEmpleadosIdsConInactivos(?string $sucursalId = null): array
    {
        $query = DB::connection('pgsql')->table('empleados');

        if ($sucursalId) {
            $query->where('sucursal_id', (int) $sucursalId);
        }

        return $query->pluck('id')->all();
    }

    /**
     * Verifica si el empleado_id es el mismo empleado del usuario autenticado.
     */
    /** Nadie puede ingresar, aprobar ni modificar una acción disciplinaria o de salida sobre sí mismo. */
    protected function rechazarSobreSiMismo(int $empleadoId, string $mensaje): ?\Illuminate\Http\JsonResponse
    {
        return $this->esEmpleadoPropio($empleadoId)
            ? response()->json(['success' => false, 'message' => $mensaje], 403)
            : null;
    }

    protected function esEmpleadoPropio(int $empleadoId): bool
    {
        try {
            return $this->getJefeEmpleado()->id === $empleadoId;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Devuelve true si el usuario puede gestionar al empleado dado:
     *  - rrhh_admin: cualquier empleado activo.
     *  - jefatura: sus subordinados O su propio registro.
     */
    protected function puedeGestionar(int $empleadoId): bool
    {
        if ($this->esAdminRrhh() || $this->esAnalistaRrhh()) {
            return DB::connection('pgsql')
                ->table('empleados')
                ->where('id', $empleadoId)
                ->where('activo', true)
                ->exists();
        }

        // Empleado solo puede gestionar su propio registro
        if ($this->esEmpleado()) {
            return $this->esEmpleadoPropio($empleadoId);
        }

        return $this->esEmpleadoPropio($empleadoId) || $this->esSubordinado($empleadoId);
    }

    /**
     * Devuelve el estado inicial para un registro según quién lo crea:
     *
     *  - rrhh_admin para un SUBORDINADO (no él mismo) → 'aprobado'  (el admin autoriza)
     *  - rrhh_admin para SÍ MISMO                    → 'pendiente' (sube al jefe del dept)
     *  - jefatura   para un SUBORDINADO               → 'aprobado'  (el jefe autoriza)
     *  - jefatura   para SÍ MISMO                    → 'pendiente' (sube al jefe del dept padre)
     *  - empleado   para sí mismo                    → 'pendiente'
     *
     * Guarda de seguridad: nunca auto-aprobar si jefe_id == empleado_id.
     */
    protected function estadoParaEmpleado(int $empleadoId, ?int $jefeId = null): string
    {
        // Una solicitud propia SIEMPRE va a su jefe, sin importar el rol de quien la crea
        if ($this->esEmpleadoPropio($empleadoId)) return 'pendiente';
        if ($this->esAdminRrhh() || $this->esAnalistaRrhh()) return 'aprobado';
        if ($this->esEmpleado()) return 'pendiente';
        if ($jefeId !== null && $jefeId === $empleadoId) return 'pendiente';
        return 'aprobado';
    }

    /**
     * Devuelve el ID del empleado que debe aprobar la solicitud de $empleadoId.
     *
     * Reglas:
     *  - Actor creando para un SUBORDINADO → él mismo aprueba (auto-aprobación).
     *  - Actor creando para SÍ MISMO       → jefe del departamento del empleado.
     *  - Si el empleado ES el jefe de su dept → jefe del departamento padre.
     *  - Fallback: null (sin aprobador identificado → quedará pendiente).
     */
    protected function getAprobadorPara(int $empleadoId): ?int
    {
        // Actor creando para un subordinado (no para sí mismo) → él mismo aprueba
        if (! $this->esEmpleadoPropio($empleadoId)) {
            try {
                return $this->getJefeEmpleado()->id;
            } catch (\Throwable) {
                // rrhh_admin sin empleado vinculado → buscar por jerarquía
            }
        }

        // Actor creando para sí mismo → buscar quién lo aprueba en la jerarquía
        return $this->getJefeDepartamento($empleadoId);
    }

    /**
     * Devuelve el jefe_empleado_id del departamento del empleado.
     * Si el empleado ya ES el jefe de su departamento, sube al padre.
     */
    protected function getJefeDepartamento(int $empleadoId): ?int
    {
        // Intento 1: empleado tiene departamento_id (empleados regulares)
        $row = DB::connection('pgsql')
            ->table('empleados as e')
            ->join('departamentos as d', 'd.id', '=', 'e.departamento_id')
            ->where('e.id', $empleadoId)
            ->where('d.activo', true)
            ->select('d.id as dept_id', 'd.jefe_empleado_id', 'd.parent_id')
            ->first();

        // Intento 2: los jefes tienen departamento_id = null — buscar el dept donde son jefe
        if (! $row) {
            $row = DB::connection('pgsql')
                ->table('departamentos as d')
                ->where('d.jefe_empleado_id', $empleadoId)
                ->where('d.activo', true)
                ->select('d.id as dept_id', 'd.jefe_empleado_id', 'd.parent_id')
                ->first();
        }

        if (! $row) return null;

        // Si el departamento no tiene jefe, o el propio empleado es el jefe, se sube
        // por la jerarquía hasta encontrar el jefe de una unidad superior.
        $jefe = $row->jefe_empleado_id ? (int) $row->jefe_empleado_id : null;
        $parentId = $row->parent_id;
        $vistos = [(int) $row->dept_id => true];
        while ((! $jefe || $jefe === $empleadoId) && $parentId && empty($vistos[(int) $parentId])) {
            $vistos[(int) $parentId] = true;
            $padre = DB::connection('pgsql')->table('departamentos')
                ->where('id', $parentId)->where('activo', true)
                ->first(['jefe_empleado_id', 'parent_id']);
            if (! $padre) break;
            $jefe = $padre->jefe_empleado_id ? (int) $padre->jefe_empleado_id : null;
            $parentId = $padre->parent_id;
        }

        return ($jefe && $jefe !== $empleadoId) ? $jefe : null;
    }

    /**
     * Verifica que el empleado_id pueda ser gestionado por el usuario actual.
     * Para rrhh_admin: cualquier empleado activo; para jefatura: solo subordinados.
     */
    protected function esSubordinado(int $empleadoId): bool
    {
        if ($this->esAdminRrhh() || $this->esAnalistaRrhh()) {
            return DB::connection('pgsql')
                ->table('empleados')
                ->where('id', $empleadoId)
                ->where('activo', true)
                ->exists();
        }

        return in_array($empleadoId, $this->getSubordinadosIds());
    }

    // ─── S3 helpers ───────────────────────────────────────────────────────────

    protected function s3Client(): \Aws\S3\S3Client
    {
        return new \Aws\S3\S3Client([
            'region'      => config('filesystems.disks.s3.region'),
            'version'     => 'latest',
            'credentials' => [
                'key'    => config('filesystems.disks.s3.key'),
                'secret' => config('filesystems.disks.s3.secret'),
            ],
            'http' => ['timeout' => 5, 'connect_timeout' => 3],
        ]);
    }

    protected function s3TemporaryUrl(string $key, int $minutes = 60): string
    {
        $client = $this->s3Client();
        $cmd    = $client->getCommand('GetObject', [
            'Bucket' => config('filesystems.disks.s3.bucket'),
            'Key'    => $key,
        ]);
        return (string) $client->createPresignedRequest($cmd, "+{$minutes} minutes")->getUri();
    }

    /**
     * Enriquece un array de registros con datos del empleado desde core.
     */
    protected function enrichWithEmpleadoData(array $records, string $empleadoIdKey = 'empleado_id'): array
    {
        $empleadoIds = collect($records)->pluck($empleadoIdKey)->unique()->filter()->all();

        if (empty($empleadoIds)) {
            return $records;
        }

        $empleados = DB::connection('pgsql')
            ->table('empleados as e')
            ->leftJoin('cargos as c', 'e.cargo_id', '=', 'c.id')
            ->leftJoin('sucursales as s', 'e.sucursal_id', '=', 's.id')
            ->leftJoin('departamentos as d', 'e.departamento_id', '=', 'd.id')
            ->whereIn('e.id', $empleadoIds)
            ->select('e.id', 'e.codigo', 'e.nombres', 'e.apellidos', 'e.activo', 'c.nombre as cargo_nombre', 's.nombre as sucursal_nombre', 'd.nombre as departamento_nombre')
            ->get()
            ->keyBy('id');

        // Personas inactivas: fecha, tipo y motivo de su baja (para la etiqueta "Inactivo")
        $bajas = [];
        foreach ($empleados as $e) {
            if (!$e->activo) $bajas[$e->id] = ExpedienteController::datosBaja((int) $e->id);
        }

        return collect($records)->map(function ($record) use ($empleados, $empleadoIdKey, $bajas) {
            $arr = is_array($record) ? $record : (array) $record;
            $emp = $empleados[$arr[$empleadoIdKey] ?? null] ?? null;
            $fallback = 'Empleado #' . ($arr[$empleadoIdKey] ?? '?');
            $arr['empleado_nombre']      = $emp ? (trim($emp->nombres . ' ' . $emp->apellidos) ?: $fallback) : $fallback;
            $arr['empleado_codigo']      = $emp?->codigo;
            $arr['empleado_activo']      = $emp ? (bool) $emp->activo : null;
            $arr['empleado_baja']        = $emp && !$emp->activo ? ($bajas[$emp->id] ?? null) : null;
            $arr['cargo_nombre']         = $emp?->cargo_nombre;
            $arr['sucursal_nombre']      = $emp?->sucursal_nombre;
            $arr['departamento_nombre']  = $emp?->departamento_nombre;
            return $arr;
        })->all();
    }

    // ─── Notification helpers ─────────────────────────────────────────────────

    /**
     * Determines whether the actor's supervisor should be notified.
     * Notification is needed only when the actor is the subject of the action
     * (self-service). When a jefe acts on a subordinate, no email is sent
     * because the jefe is already aware.
     */
    protected function debeNotificar(int $empleadoId): bool
    {
        if ($this->esAdminRrhh() || $this->esAnalistaRrhh()) return false;
        return $this->esEmpleadoPropio($empleadoId);
    }

    /**
     * Send a solicitud/approval-required email up the supervisor chain.
     * Used for actions that require supervisor approval (permisos, vacaciones).
     *
     * @param int    $empleadoId  The employee the action is about
     * @param string $tipo        Human-readable action type (e.g. 'Permiso')
     * @param array  $detalles    Key-value pairs to display in the email body
     * @param string $rutaFrontend  Frontend path segment (e.g. 'permisos')
     */
    protected function notificarSolicitud(
        int     $empleadoId,
        string  $tipo,
        array   $detalles,
        string  $rutaFrontend,
        ?int    $solicitudId  = null,
        ?string $tipoModelo   = null,
    ): void {
        $this->enviarNotificacion($empleadoId, $tipo, $detalles, $rutaFrontend, solicitud: true, solicitudId: $solicitudId, tipoModelo: $tipoModelo);
    }

    /**
     * Send an informational notification email up the supervisor chain.
     * Used for actions that do NOT require approval (incapacidades, etc.).
     */
    protected function notificarAccion(int $empleadoId, string $tipo, array $detalles, string $rutaFrontend): void
    {
        $this->enviarNotificacion($empleadoId, $tipo, $detalles, $rutaFrontend, solicitud: false);
    }

    /**
     * Internal: resolve supervisor chain and dispatch the appropriate email.
     */
    private function enviarNotificacion(
        int     $empleadoId,
        string  $tipo,
        array   $detalles,
        string  $rutaFrontend,
        bool    $solicitud,
        ?int    $solicitudId = null,
        ?string $tipoModelo  = null,
    ): void {
        $supervisor    = null;
        $mailable      = null;
        $supervisorEmail = null;

        try {
            $actorEmpleadoId = DB::connection('pgsql')
                ->table('empleados')
                ->where('user_id', Auth::id())
                ->value('id');

            // Quien registra puede no tener expediente (p. ej. un usuario de RRHH): igual se notifica
            $actorEmpleadoId = (int) ($actorEmpleadoId ?? 0);

            $supervisor = (new SupervisorChainService)->resolverSupervisorANotificar(
                (int) $empleadoId,
                (int) $actorEmpleadoId,
                ! $solicitud,
            );

            if (! $supervisor || ! $supervisor->email) return;

            $supervisorEmail = $supervisor->email;

            $empleado = DB::connection('pgsql')
                ->table('empleados')
                ->where('id', $empleadoId)
                ->first();

            $empleadoNombre   = $empleado
                ? trim($empleado->nombres . ' ' . $empleado->apellidos)
                : "Empleado #{$empleadoId}";

            $supervisorNombre = SupervisorChainService::nombreCompleto($supervisor);
            $baseUrl          = rtrim(config('app.frontend_rrhh_url', 'https://www.talentohumano.cervezacadejo.com'), '/');
            $linkUrl          = "{$baseUrl}/{$rutaFrontend}";

            $aprobarUrl  = null;
            $rechazarUrl = null;
            if ($solicitud && $solicitudId && $tipoModelo) {
                $aprobarUrl  = URL::temporarySignedRoute('rrhh.email.aprobar',  now()->addDays(5), ['tipo' => $tipoModelo, 'id' => $solicitudId]);
                $rechazarUrl = URL::temporarySignedRoute('rrhh.email.rechazar', now()->addDays(5), ['tipo' => $tipoModelo, 'id' => $solicitudId]);
            }

            $mailable = $solicitud
                ? new SolicitudAprobacion($tipo, $empleadoNombre, $supervisorNombre, $detalles, $linkUrl, $aprobarUrl, $rechazarUrl)
                : new AccionPersonalNotificacion($tipo, $empleadoNombre, $supervisorNombre, $detalles, $linkUrl);

            Mail::to($supervisorEmail)->send($mailable);

            $this->registrarEmailLog([
                'tipo'            => $solicitud ? 'solicitud_aprobacion' : 'accion_notificacion',
                'destinatario'    => $supervisorEmail,
                'asunto'          => $mailable->envelope()->subject,
                'estado'          => 'enviado',
                'enviado_por'     => Auth::user()?->email ?? 'sistema',
                'referencia_id'   => $empleadoId,
                'referencia_tipo' => 'empleado',
            ]);

        } catch (\Throwable $e) {
            Log::warning('RRHH: Error enviando notificación por correo', [
                'empleado_id' => $empleadoId,
                'tipo'        => $tipo,
                'error'       => $e->getMessage(),
            ]);

            // Registrar el fallo en email_logs para auditoría
            $this->registrarEmailLog([
                'tipo'            => $solicitud ? 'solicitud_aprobacion' : 'accion_notificacion',
                'destinatario'    => $supervisorEmail ?? 'desconocido',
                'asunto'          => $mailable?->envelope()->subject ?? "Notificación {$tipo}",
                'estado'          => 'fallido',
                'error_mensaje'   => $e->getMessage(),
                'respuesta_api'   => json_encode([
                    'class'   => get_class($e),
                    'message' => $e->getMessage(),
                    'file'    => $e->getFile(),
                    'line'    => $e->getLine(),
                ]),
                'enviado_por'     => Auth::user()?->email,
                'referencia_id'   => $empleadoId,
                'referencia_tipo' => 'empleado',
            ]);
        }
    }

    /**
     * Envía un correo directamente al empleado afectado.
     * Usado para: amonestaciones, ausencias, etc.
     *
     * @param int    $empleadoId       ID del empleado que recibirá el correo
     * @param string $tipo             Tipo de acción (e.g. 'Amonestación')
     * @param string $mensaje          Texto introductorio del correo
     * @param array  $detalles         Key-value pairs para mostrar en el cuerpo
     * @param string $rutaFrontend     Path frontend (e.g. 'amonestaciones')
     */
    protected function notificarAlEmpleado(
        int     $empleadoId,
        string  $tipo,
        string  $mensaje,
        array   $detalles,
        string  $rutaFrontend,
        ?string $pdfContent   = null,
        ?string $pdfNombre    = null,
        ?string $confirmUrl   = null,
        ?string $confirmLabel = null,
    ): void {
        $destinatarioEmail = null;
        $mailable          = null;

        try {
            $row = DB::connection('pgsql')
                ->table('empleados as e')
                ->join('users as u', 'u.id', '=', 'e.user_id')
                ->where('e.id', $empleadoId)
                ->select('e.nombres', 'e.apellidos', 'u.email')
                ->first();

            if (! $row || ! $row->email) return;

            $destinatarioEmail  = $row->email;
            $empleadoNombre     = trim($row->nombres . ' ' . $row->apellidos);
            $baseUrl            = rtrim(config('app.frontend_rrhh_url', 'https://www.talentohumano.cervezacadejo.com'), '/');

            $mailable = new NotificacionAlEmpleado(
                tipo:               $tipo,
                empleadoNombre:     $empleadoNombre,
                mensaje:            $mensaje,
                detalles:           $detalles,
                linkUrl:            "{$baseUrl}/{$rutaFrontend}",
                destinatarioNombre: $empleadoNombre,
                pdfContent:         $pdfContent,
                pdfNombre:          $pdfNombre,
                confirmUrl:         $confirmUrl,
                confirmLabel:       $confirmLabel,
            );

            Mail::to($destinatarioEmail)->send($mailable);

            $this->registrarEmailLog([
                'tipo'            => 'notificacion_empleado',
                'destinatario'    => $destinatarioEmail,
                'asunto'          => $mailable->envelope()->subject,
                'estado'          => 'enviado',
                'enviado_por'     => Auth::user()?->email ?? 'sistema',
                'referencia_id'   => $empleadoId,
                'referencia_tipo' => 'empleado',
            ]);

        } catch (\Throwable $e) {
            Log::warning('RRHH: Error enviando notificación al empleado', [
                'empleado_id' => $empleadoId,
                'tipo'        => $tipo,
                'error'       => $e->getMessage(),
            ]);
            $this->registrarEmailLog([
                'tipo'            => 'notificacion_empleado',
                'destinatario'    => $destinatarioEmail ?? 'desconocido',
                'asunto'          => $mailable?->envelope()->subject ?? "Notificación {$tipo}",
                'estado'          => 'fallido',
                'error_mensaje'   => $e->getMessage(),
                'enviado_por'     => Auth::user()?->email,
                'referencia_id'   => $empleadoId,
                'referencia_tipo' => 'empleado',
            ]);
        }
    }

    /**
     * Envía un correo a todos los usuarios con rol rrhh_admin.
     * Usado para: desvinculaciones (despidos, renuncias).
     *
     * @param string $tipo            Tipo de acción (e.g. 'Desvinculación')
     * @param string $empleadoNombre  Nombre del empleado desvinculado
     * @param array  $detalles        Key-value pairs para mostrar en el cuerpo
     * @param string $rutaFrontend    Path frontend (e.g. 'desvinculaciones')
     */
    protected function notificarAdminsRrhh(
        string $tipo,
        string $empleadoNombre,
        array  $detalles,
        string $rutaFrontend,
    ): void {
        try {
            $admins = DB::connection('pgsql')
                ->table('role_user as ru')
                ->join('roles as r', 'r.id', '=', 'ru.role_id')
                ->join('users as u', 'u.id', '=', 'ru.user_id')
                ->where('r.codigo', 'rrhh_admin')
                ->where('r.system_id', self::RRHH_SYSTEM_ID)
                ->whereNotNull('u.email')
                ->where('u.recibe_notif_rrhh', true)
                ->whereNotIn('u.email', ['david@cervezacadejo.com', 'juanlopez@cervezacadejo.com'])
                ->select('u.id', 'u.name', 'u.email')
                ->get();

            if ($admins->isEmpty()) return;

            $baseUrl = rtrim(config('app.frontend_rrhh_url', 'https://www.talentohumano.cervezacadejo.com'), '/');
            $linkUrl = "{$baseUrl}/{$rutaFrontend}";

            foreach ($admins as $admin) {
                $mailable = new NotificacionAlEmpleado(
                    tipo:               $tipo,
                    empleadoNombre:     $empleadoNombre,
                    mensaje:            "Se ha registrado una nueva {$tipo} para el siguiente colaborador. Este es un correo informativo dirigido al equipo de RRHH.",
                    detalles:           $detalles,
                    linkUrl:            $linkUrl,
                    destinatarioNombre: $admin->name,
                );

                Mail::to($admin->email)->send($mailable);

                $this->registrarEmailLog([
                    'tipo'            => 'notificacion_admins_rrhh',
                    'destinatario'    => $admin->email,
                    'asunto'          => $mailable->envelope()->subject,
                    'estado'          => 'enviado',
                    'enviado_por'     => Auth::user()?->email ?? 'sistema',
                    'referencia_tipo' => 'empleado',
                ]);
            }

        } catch (\Throwable $e) {
            Log::warning('RRHH: Error notificando a admins RRHH', [
                'tipo'  => $tipo,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Envía un correo a todos los empleados activos del departamento con el código dado.
     * Usado para: traslados aprobados → notificar a Informática (GEN_INF).
     *
     * @param string $codigoDept       Código del departamento destino (e.g. 'GEN_INF')
     * @param string $tipo             Tipo de acción (e.g. 'Traslado Aprobado')
     * @param string $empleadoNombre   Nombre del empleado trasladado
     * @param array  $detalles         Key-value pairs para mostrar en el cuerpo
     * @param string $rutaFrontend     Path frontend (e.g. 'traslados')
     */
    protected function notificarDepartamentoCodigo(
        string $codigoDept,
        string $tipo,
        string $empleadoNombre,
        array  $detalles,
        string $rutaFrontend,
    ): void {
        try {
            $deptId = DB::connection('pgsql')
                ->table('departamentos')
                ->where('codigo', $codigoDept)
                ->where('activo', true)
                ->value('id');

            if (! $deptId) {
                Log::warning("RRHH: Departamento con código '{$codigoDept}' no encontrado para notificación.");
                return;
            }

            $miembros = DB::connection('pgsql')
                ->table('empleados as e')
                ->join('users as u', 'u.id', '=', 'e.user_id')
                ->where('e.departamento_id', $deptId)
                ->where('e.activo', true)
                ->whereNotNull('u.email')
                ->select('u.name', 'u.email')
                ->get();

            if ($miembros->isEmpty()) return;

            $baseUrl = rtrim(config('app.frontend_rrhh_url', 'https://www.talentohumano.cervezacadejo.com'), '/');
            $linkUrl = "{$baseUrl}/{$rutaFrontend}";

            foreach ($miembros as $miembro) {
                $mailable = new NotificacionAlEmpleado(
                    tipo:               $tipo,
                    empleadoNombre:     $empleadoNombre,
                    mensaje:            "Se ha aprobado un traslado que requiere acciones de configuracion por parte del equipo de Informatica.",
                    detalles:           $detalles,
                    linkUrl:            $linkUrl,
                    destinatarioNombre: $miembro->name,
                );

                Mail::to($miembro->email)->send($mailable);

                $this->registrarEmailLog([
                    'tipo'            => 'notificacion_departamento',
                    'destinatario'    => $miembro->email,
                    'asunto'          => $mailable->envelope()->subject,
                    'estado'          => 'enviado',
                    'enviado_por'     => Auth::user()?->email ?? 'sistema',
                    'referencia_tipo' => 'departamento',
                ]);
            }

        } catch (\Throwable $e) {
            Log::warning("RRHH: Error notificando al departamento '{$codigoDept}'", [
                'tipo'  => $tipo,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Envía a gerencia_ops un correo de SOLICITUD DE APROBACIÓN (con links aprobar/rechazar).
     * Usado para: amonestaciones con suspensión de propina y despidos de restaurantes.
     */
    protected function notificarGerenciaOpsSolicitud(
        string $tipo,
        string $empleadoNombre,
        array  $detalles,
        string $rutaFrontend,
        int    $solicitudId,
        string $tipoModelo,
        string $rol = 'gerencia_ops',
    ): void {
        try {
            $q = DB::connection('pgsql')
                ->table('role_user as ru')
                ->join('roles as r', 'r.id', '=', 'ru.role_id')
                ->join('users as u', 'u.id', '=', 'ru.user_id')
                ->where('r.codigo', $rol)
                ->where('r.system_id', self::RRHH_SYSTEM_ID)
                ->whereNotNull('u.email');
            if ($rol === 'rrhh_admin') {
                // Mismos destinatarios que los avisos de RRHH
                $q->where('u.recibe_notif_rrhh', true)
                  ->whereNotIn('u.email', ['david@cervezacadejo.com', 'juanlopez@cervezacadejo.com']);
            }
            $destinatarios = $q->select('u.id', 'u.name', 'u.email')->distinct()->get();

            if ($destinatarios->isEmpty()) return;

            $baseUrl     = rtrim(config('app.frontend_rrhh_url', 'https://www.talentohumano.cervezacadejo.com'), '/');
            $linkUrl     = "{$baseUrl}/{$rutaFrontend}";
            $aprobarUrl  = URL::temporarySignedRoute('rrhh.email.aprobar',  now()->addDays(7), ['tipo' => $tipoModelo, 'id' => $solicitudId]);
            $rechazarUrl = URL::temporarySignedRoute('rrhh.email.rechazar', now()->addDays(7), ['tipo' => $tipoModelo, 'id' => $solicitudId]);

            foreach ($destinatarios as $dest) {
                $mailable = new SolicitudAprobacion(
                    $tipo,
                    $empleadoNombre,
                    $dest->name,
                    $detalles,
                    $linkUrl,
                    $aprobarUrl,
                    $rechazarUrl,
                );

                Mail::to($dest->email)->send($mailable);

                $this->registrarEmailLog([
                    'tipo'            => $rol === 'rrhh_admin' ? 'solicitud_aprobacion_rrhh' : 'solicitud_aprobacion_gerencia_ops',
                    'destinatario'    => $dest->email,
                    'asunto'          => $mailable->envelope()->subject,
                    'estado'          => 'enviado',
                    'enviado_por'     => Auth::user()?->email ?? 'sistema',
                    'referencia_id'   => $solicitudId,
                    'referencia_tipo' => $tipoModelo,
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('RRHH: Error enviando solicitud aprobación a gerencia_ops', [
                'tipo'  => $tipo,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Envía a la jefa de RRHH (Gabriela) una solicitud de aprobación para amonestaciones muy graves.
     */
    protected function notificarJefaRRHHSolicitud(
        string $tipo,
        string $empleadoNombre,
        array  $detalles,
        string $rutaFrontend,
        int    $solicitudId,
        string $tipoModelo,
    ): void {
        try {
            $jefaEmail = config('app.rrhh_jefa_email', 'gabriela@cervezacadejo.com');

            $baseUrl     = rtrim(config('app.frontend_rrhh_url', 'https://www.talentohumano.cervezacadejo.com'), '/');
            $linkUrl     = "{$baseUrl}/{$rutaFrontend}";
            $aprobarUrl  = \Illuminate\Support\Facades\URL::temporarySignedRoute('rrhh.email.aprobar',  now()->addDays(7), ['tipo' => $tipoModelo, 'id' => $solicitudId]);
            $rechazarUrl = \Illuminate\Support\Facades\URL::temporarySignedRoute('rrhh.email.rechazar', now()->addDays(7), ['tipo' => $tipoModelo, 'id' => $solicitudId]);

            $mailable = new SolicitudAprobacion(
                $tipo,
                $empleadoNombre,
                'Gabriela Bustamante',
                $detalles,
                $linkUrl,
                $aprobarUrl,
                $rechazarUrl,
            );

            Mail::to($jefaEmail)->send($mailable);

            $this->registrarEmailLog([
                'tipo'            => 'solicitud_aprobacion_rrhh',
                'destinatario'    => $jefaEmail,
                'asunto'          => $mailable->envelope()->subject,
                'estado'          => 'enviado',
                'enviado_por'     => Auth::user()?->email ?? 'sistema',
                'referencia_id'   => $solicitudId,
                'referencia_tipo' => $tipoModelo,
            ]);
        } catch (\Throwable $e) {
            Log::warning('RRHH: Error enviando solicitud aprobación muy grave a jefa RRHH', [
                'tipo'  => $tipo,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Envía un correo a todos los usuarios con rol gerencia_ops.
     * Usado para: amonestaciones y desvinculaciones de empleados de sucursales operativas.
     */
    protected function notificarGerenciaOps(
        string $tipo,
        string $empleadoNombre,
        array  $detalles,
        string $rutaFrontend,
    ): void {
        try {
            $destinatarios = DB::connection('pgsql')
                ->table('role_user as ru')
                ->join('roles as r', 'r.id', '=', 'ru.role_id')
                ->join('users as u', 'u.id', '=', 'ru.user_id')
                ->where('r.codigo', 'gerencia_ops')
                ->where('r.system_id', self::RRHH_SYSTEM_ID)
                ->whereNotNull('u.email')
                ->select('u.id', 'u.name', 'u.email')
                ->get();

            if ($destinatarios->isEmpty()) return;

            $baseUrl = rtrim(config('app.frontend_rrhh_url', 'https://www.talentohumano.cervezacadejo.com'), '/');
            $linkUrl = "{$baseUrl}/{$rutaFrontend}";

            foreach ($destinatarios as $dest) {
                $mailable = new \App\Mail\RRHH\NotificacionAlEmpleado(
                    tipo:               $tipo,
                    empleadoNombre:     $empleadoNombre,
                    mensaje:            "Se ha registrado una {$tipo} para el siguiente colaborador en tu área de operaciones.",
                    detalles:           $detalles,
                    linkUrl:            $linkUrl,
                    destinatarioNombre: $dest->name,
                );

                \Illuminate\Support\Facades\Mail::to($dest->email)->send($mailable);

                $this->registrarEmailLog([
                    'tipo'            => 'notificacion_gerencia_ops',
                    'destinatario'    => $dest->email,
                    'asunto'          => $mailable->envelope()->subject,
                    'estado'          => 'enviado',
                    'enviado_por'     => Auth::user()?->email ?? 'sistema',
                    'referencia_tipo' => 'empleado',
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('RRHH: Error notificando a gerencia_ops', [
                'tipo'  => $tipo,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Retorna true si el empleado pertenece a una sucursal de tipo operativa (restaurante).
     */
    protected function esEmpleadoDeRestaurante(int $empleadoId): bool
    {
        return DB::connection('pgsql')
            ->table('empleados as e')
            ->join('sucursales as s', 's.id', '=', 'e.sucursal_id')
            ->join('tipos_sucursal as ts', 'ts.id', '=', 's.tipo_sucursal_id')
            ->where('e.id', $empleadoId)
            ->where('ts.codigo', 'operativa')
            ->exists();
    }

    private function registrarEmailLog(array $data): void
    {
        try {
            DB::connection('pgsql')->table('email_logs')->insert(array_merge(
                ['sistema' => 'rrhh', 'created_at' => now()],
                $data,
            ));
        } catch (\Throwable $e) {
            Log::error('RRHH: No se pudo registrar en email_logs', ['error' => $e->getMessage()]);
        }
    }
}
