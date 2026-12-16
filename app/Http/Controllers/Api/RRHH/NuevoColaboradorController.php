<?php

namespace App\Http\Controllers\Api\RRHH;

use App\Mail\RRHH\BienvenidaEmpleadoMail;
use App\Models\RRHH\ExpedienteDatosPersonales;
use App\Models\RRHH\ExpedienteDocumento;
use App\Models\RRHH\IngresoPersonal;
use App\Models\RRHH\PeriodoPrueba;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

class NuevoColaboradorController extends RRHHBaseController
{
    use \App\Http\Controllers\Api\RRHH\Traits\RRHHCapturesExceptions;

    // ─────────────────────────────────────────────────────────────────────────
    // GET /api/rrhh/admin/sucursales
    // ─────────────────────────────────────────────────────────────────────────
    public function sucursales(): JsonResponse
    {
        $rows = DB::connection('pgsql')
            ->table('sucursales')
            ->where(fn ($q) => $q->where('activa', true)->orWhereNull('activa'))
            ->orderBy('nombre')
            ->select('id', 'nombre', 'codigo')
            ->get();

        return response()->json(['success' => true, 'data' => $rows]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // GET /api/rrhh/admin/departamentos-select?sucursal_id=X
    // ─────────────────────────────────────────────────────────────────────────
    public function departamentosSelect(Request $request): JsonResponse
    {
        $q = DB::connection('pgsql')
            ->table('departamentos')
            ->where('activo', true)
            ->orderBy('nombre')
            ->select('id', 'nombre', 'codigo');

        if ($request->filled('sucursal_id')) {
            $q->where('sucursal_id', (int) $request->sucursal_id);
        }

        $rows = $q->get();
        // Centro de costo BRILO configurado para cada departamento (Contabilidad)
        try {
            $cecos = DB::connection('rrhh')->table('contab_ceco_departamento')
                ->whereIn('departamento_id', $rows->pluck('id'))->get()->keyBy('departamento_id');
            $rows = $rows->map(fn($d) => (array) $d + ['ceco' => $cecos[$d->id]->ceco ?? null, 'subceco' => $cecos[$d->id]->subceco ?? null]);
        } catch (\Throwable) {}

        return response()->json(['success' => true, 'data' => $rows]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // GET /api/rrhh/admin/cargos
    // ─────────────────────────────────────────────────────────────────────────
    public function cargos(Request $request): JsonResponse
    {
        // Devuelve todos los cargos activos — sin filtrar por plazas,
        // porque los cargos no pertenecen exclusivamente a un departamento.
        $rows = DB::connection('pgsql')->table('cargos')
            ->where('activo', true)
            ->orderBy('nombre')
            ->select('id', 'nombre', 'codigo')
            ->get();

        return response()->json(['success' => true, 'data' => $rows]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // GET /api/rrhh/admin/siguiente-codigo
    // Retorna el siguiente código de empleado (max numérico + 1)
    // ─────────────────────────────────────────────────────────────────────────
    public function siguienteCodigo(): JsonResponse
    {
        // Correlativo compartido con beneficiarios (BRILO solo es incremental)
        return response()->json(['siguiente' => app(\App\Services\RRHH\BeneficiariosService::class)->siguienteCodigo()]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // GET /api/rrhh/admin/check-codigo?codigo=xxx
    // ─────────────────────────────────────────────────────────────────────────
    public function checkCodigo(Request $request): JsonResponse
    {
        $codigo  = trim($request->query('codigo', ''));
        $exists  = $codigo !== '' && (DB::connection('pgsql')
            ->table('empleados')->where('codigo', $codigo)->exists()
            || app(\App\Services\RRHH\BeneficiariosService::class)->codigoEnUso($codigo));
        return response()->json(['exists' => $exists]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // GET /api/rrhh/admin/tipos-planilla
    // ─────────────────────────────────────────────────────────────────────────
    public function tiposPlanilla(): JsonResponse
    {
        $tipos = DB::table('tipo_planilla')
            ->where('activo', true)
            ->orderBy('id')
            ->select('id', 'slug', 'nombre')
            ->get();

        return response()->json(['success' => true, 'data' => $tipos]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // GET /api/rrhh/admin/plazas-disponibles?sucursal_id=X&departamento_id=Y
    // Retorna TODAS las plazas del departamento/sucursal con nombre del ocupante.
    // ─────────────────────────────────────────────────────────────────────────
    public function plazasDisponibles(Request $request): JsonResponse
    {
        $q = DB::connection('pgsql')
            ->table('plazas as p')
            ->leftJoin('empleados as e', function ($j) {
                $j->on('e.plaza_id', '=', 'p.id')->where('e.activo', true);
            })
            ->leftJoin('cargos as c', 'c.id', '=', 'p.cargo_id')
            ->where('p.activo', true)
            // Plaza temporal: disponible hasta su fecha de fin
            ->where(fn ($w) => $w->whereNull('p.fecha_fin')->orWhere('p.fecha_fin', '>=', now()->toDateString()))
            // Estado efectivo: ocupada solo si tiene un empleado activo vinculado (plaza_id es la fuente de verdad;
            // p.estado puede quedar desactualizado, p. ej. al cambiar el puesto de la plaza)
            ->orderByRaw("CASE WHEN e.id IS NOT NULL THEN 1 ELSE 0 END")
            ->orderBy('c.nombre')
            ->orderBy('p.codigo')
            ->select(
                'p.id', 'p.codigo', 'p.puesto', 'p.sucursal_unidad',
                'p.tipo_plaza', 'p.cargo_id', 'p.fecha_fin',
                'c.nombre as cargo_nombre',
                DB::raw("CASE WHEN e.id IS NOT NULL THEN 'ocupada' ELSE 'vacante' END AS estado"),
                DB::raw("TRIM(COALESCE(e.nombres,'') || ' ' || COALESCE(e.apellidos,'')) AS ocupante_nombre")
            );

        if ($request->filled('departamento_id')) {
            $q->where('p.departamento_id', (int) $request->departamento_id);
        } elseif ($request->filled('sucursal_id')) {
            $q->whereIn('p.departamento_id', function ($sub) use ($request) {
                $sub->select('id')->from('departamentos')
                    ->where('sucursal_id', (int) $request->sucursal_id);
            });
        }

        if ($request->filled('cargo_id')) {
            $q->where('p.cargo_id', (int) $request->cargo_id);
        }

        return response()->json(['success' => true, 'data' => $q->get()]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // GET /api/rrhh/admin/tipos-contrato
    // ─────────────────────────────────────────────────────────────────────────
    public function tiposContrato(): JsonResponse
    {
        $tipos = DB::connection('rrhh')
            ->table('tipos_contrato')
            ->where('activo', true)
            ->orderByRaw('es_periodo_prueba DESC, nombre')
            ->select('id', 'codigo', 'nombre', 'descripcion', 'duracion_dias', 'es_periodo_prueba')
            ->get();

        return response()->json(['success' => true, 'data' => $tipos]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // GET /api/rrhh/admin/contrataciones-mes
    // Últimas contrataciones del mes en curso
    // ─────────────────────────────────────────────────────────────────────────
    public function contratacionesMes(Request $request): JsonResponse
    {
        // Contrataciones desde inicio de mes e ingresos programados (fecha futura)
        $inicio = now()->startOfMonth()->toDateString();

        $rows = DB::connection('pgsql')
            ->table('empleados as e')
            ->leftJoin('cargos as c', 'c.id', '=', 'e.cargo_id')
            ->leftJoin('sucursales as s', 's.id', '=', 'e.sucursal_id')
            ->where('e.fecha_ingreso', '>=', $inicio)
            ->where('e.activo', true)
            ->orderBy('e.fecha_ingreso', 'desc')
            ->orderBy('e.id', 'desc')
            ->select(
                'e.id', 'e.codigo',
                DB::raw("TRIM(e.nombres || ' ' || e.apellidos) AS nombre"),
                'e.fecha_ingreso', 'e.salario_base',
                'c.nombre as cargo',
                's.nombre as sucursal'
            )
            ->limit(50)
            ->get();

        // Estado del seguimiento en Ingresos de Personal
        $ing = IngresoPersonal::whereIn('empleado_id', $rows->pluck('id')->all())
            ->orderByDesc('id')->get(['id', 'empleado_id', 'confirmacion'])->unique('empleado_id')->keyBy('empleado_id');
        $rows = $rows->map(function ($r) use ($ing) {
            $r->ingreso_id   = $ing->get($r->id)?->id;
            $r->confirmacion = $ing->get($r->id)?->confirmacion;
            return $r;
        });

        return response()->json(['success' => true, 'data' => $rows]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // POST /api/rrhh/admin/nuevo-colaborador
    // ─────────────────────────────────────────────────────────────────────────
    public function store(Request $request): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request) {

            $data = $request->validate([
                // Básicos (requeridos)
                'nombres'               => 'required|string|max:150',
                'apellidos'             => 'required|string|max:150',
                'codigo'                => 'required|string|max:20',
                'fecha_ingreso'         => 'required|date',
                'salario_base'          => 'required|numeric|min:0',
                // Opcionales básicos
                'email'                 => 'nullable|email|max:150',
                'cargo_id'              => 'nullable|integer',
                'sucursal_id'           => 'nullable|integer',
                'departamento_id'       => 'nullable|integer',
                'plaza_id'              => 'nullable|integer',
                // Plaza nueva explícita (fija o temporal); el tipo de contrato ya no decide la plaza
                'nueva_plaza_tipo'      => 'nullable|in:permanente,temporal',
                'nueva_plaza_fin'       => 'nullable|date|required_if:nueva_plaza_tipo,temporal',
                'es_pensionado'         => 'boolean',
                // Contratación
                'tipo_contrato_id'      => 'nullable|integer',
                'fecha_inicio_contrato' => 'nullable|date',
                'fecha_fin_contrato'    => 'nullable|date',
                // Planilla
                'tipo_planilla_id'      => 'nullable|integer',
                // Datos personales
                'fecha_nacimiento'      => 'nullable|date',
                'genero'                => 'nullable|in:masculino,femenino,otro',
                'estado_civil'          => 'nullable|in:soltero,casado,divorciado,viudo,union_libre',
                'nacionalidad'          => 'nullable|string|max:60',
                'lugar_nacimiento'      => 'nullable|string|max:200',
                'domicilio'             => 'nullable|string|max:300',
                'profesion'             => 'nullable|string|max:100',
                'nivel_academico'       => 'nullable|in:primaria,bachillerato,tecnico,universitario,posgrado,maestria,doctorado',
                'nombre_padre'          => 'nullable|string|max:150',
                'nombre_madre'          => 'nullable|string|max:150',
                'nombre_conyuge'        => 'nullable|string|max:150',
                // Documentos
                'dui_numero'            => 'nullable|string|max:60',
                // Datos del DUI que usa el contrato
                'dui_lugar_exp'         => 'nullable|string|max:150',
                'dui_fecha_exp'         => 'nullable|date|before_or_equal:today',
                'nit_numero'            => 'nullable|string|max:60',
                'isss_numero'           => 'nullable|string|max:60',
                'afp_entidad'           => 'nullable|string|max:60',
                'afp_numero'            => 'nullable|string|max:60',
                // Cuenta bancaria para el depósito del salario
                'banco'                 => 'nullable|string|max:100',
                'tipo_cuenta'           => 'nullable|in:ahorros,corriente',
                'numero_cuenta'         => 'nullable|string|max:60',
                'pago_cheque'           => 'boolean',
                // Acceso
                'crear_cuenta'          => 'boolean',
                // Período de prueba (solo para indefinidos)
                'tiene_periodo_prueba'  => 'boolean',
                'prueba_fecha_inicio'   => 'nullable|date',
                'prueba_fecha_fin'      => 'nullable|date|after_or_equal:prueba_fecha_inicio',
            ]);

            // Plazas fijas: solo el administrador de RRHH; los demás contratan en plazas temporales
            if (($data['nueva_plaza_tipo'] ?? null) === 'permanente' && !$this->esAdminRrhh()) {
                return response()->json(['success' => false, 'message' => 'Las plazas fijas solo las crea el administrador de RRHH. Usa una plaza temporal.', 'errors' => ['nueva_plaza_tipo' => ['Solo el administrador de RRHH crea plazas fijas.']]], 422);
            }

            // ── 1. Validaciones de unicidad (antes de abrir transacciones) ─
            $errores = [];

            if (DB::connection('pgsql')->table('empleados')->where('codigo', $data['codigo'])->exists()
                || app(\App\Services\RRHH\BeneficiariosService::class)->codigoEnUso($data['codigo'])) {
                $errores['codigo'] = ['Ya existe un empleado o beneficiario con ese código.'];
            }

            if (!empty($data['email'])) {
                $emailLower = strtolower(trim($data['email']));
                if (DB::connection('pgsql')->table('empleados')->whereRaw('LOWER(email) = ?', [$emailLower])->exists()) {
                    $errores['email'] = ['Este correo ya está registrado en otro colaborador.'];
                }
            }

            foreach (['dui_numero' => 'dui', 'nit_numero' => 'nit', 'isss_numero' => 'isss'] as $field => $tipo) {
                if (!empty($data[$field])) {
                    $existe = DB::connection('rrhh')->table('expediente_documentos')
                        ->where('tipo', $tipo)->where('numero', $data[$field])->exists();
                    if ($existe) {
                        $label = strtoupper($tipo);
                        $errores[$field] = ["El número de {$label} ya está registrado en otro colaborador."];
                    }
                }
            }

            // DUI o NIT siempre requerido
            if (empty($data['dui_numero']) && empty($data['nit_numero'])) {
                $errores['dui_numero'] = ['El documento de identidad (DUI o NIT) es requerido.'];
            }

            // ISSS y AFP requeridos para indefinido por salarios sin periodo de prueba
            $tcValidacion = !empty($data['tipo_contrato_id'])
                ? DB::connection('rrhh')->table('tipos_contrato')->where('id', $data['tipo_contrato_id'])->first()
                : null;
            // Cuenta bancaria obligatoria salvo que RRHH marque pago con cheque
            if (!($data['pago_cheque'] ?? false)) {
                if (empty($data['banco']))                $errores['banco'] = ['Selecciona el banco (o marca pago con cheque).'];
                if (empty(trim((string) ($data['numero_cuenta'] ?? '')))) $errores['numero_cuenta'] = ['El número de cuenta es requerido (o marca pago con cheque).'];
            }

            $esIndefSalarios = $tcValidacion
                && str_starts_with($tcValidacion->codigo, 'INDEF')
                && !str_ends_with($tcValidacion->codigo, '-SP')
                && !($data['tiene_periodo_prueba'] ?? false);
            if ($esIndefSalarios) {
                if (empty($data['isss_numero'])) $errores['isss_numero'] = ['El número de ISSS es requerido.'];
                if (empty($data['afp_entidad']))  $errores['afp_entidad'] = ['Selecciona la institución AFP.'];
                if (empty($data['afp_numero']))   $errores['afp_numero']  = ['El número de cuenta AFP es requerido.'];
                // Su contrato definitivo se genera de inmediato: datos del DUI y generales completas
                if (!empty($data['dui_numero'])) {
                    if (empty(trim((string) ($data['dui_lugar_exp'] ?? '')))) $errores['dui_lugar_exp'] = ['El lugar de expedición del DUI es requerido.'];
                    if (empty($data['dui_fecha_exp'])) $errores['dui_fecha_exp'] = ['La fecha de expedición del DUI es requerida.'];
                }
                $generales = [
                    'fecha_nacimiento' => 'La fecha de nacimiento es requerida.',
                    'genero'           => 'Selecciona el género.',
                    'estado_civil'     => 'Selecciona el estado civil.',
                    'nacionalidad'     => 'La nacionalidad es requerida.',
                    'profesion'        => 'La profesión u oficio es requerida.',
                    'domicilio'        => 'El domicilio es requerido.',
                ];
                foreach ($generales as $campo => $msg) {
                    if (empty(trim((string) ($data[$campo] ?? '')))) $errores[$campo] = [$msg];
                }
            }

            if (!empty($errores)) {
                return response()->json([
                    'message' => 'Algunos datos ya existen en el sistema.',
                    'errors'  => $errores,
                ], 422);
            }

            $audUsuario = $request->user()?->email;
            $ahora      = now();
            $nombre     = trim("{$data['nombres']} {$data['apellidos']}");
            $emailLower = !empty($data['email']) ? strtolower(trim($data['email'])) : null;

            // Pre-cargar datos que necesitamos de ambas DBs antes de las transacciones
            $cargoNombre    = $data['cargo_id']
                ? DB::connection('pgsql')->table('cargos')->where('id', $data['cargo_id'])->value('nombre')
                : null;
            $sucursalNombre = $data['sucursal_id']
                ? DB::connection('pgsql')->table('sucursales')->where('id', $data['sucursal_id'])->value('nombre')
                : null;
            $tipoContrato   = !empty($data['tipo_contrato_id'])
                ? DB::connection('rrhh')->table('tipos_contrato')->where('id', $data['tipo_contrato_id'])->first()
                : null;

            $esTemporal         = $tipoContrato && str_starts_with($tipoContrato->codigo, 'TEMP');
            $tienePeriodoPrueba = ($data['tiene_periodo_prueba'] ?? false) && !$esTemporal;

            // Una plaza = una persona: no se puede ingresar a alguien en una plaza ya ocupada
            if (!empty($data['plaza_id'])) {
                $ocupante = DB::connection('pgsql')->table('empleados')
                    ->where('plaza_id', $data['plaza_id'])->where('activo', true)->value('codigo');
                if ($ocupante) {
                    return response()->json(['message' => "La plaza ya está ocupada por el empleado {$ocupante}. Elige una vacante o crea una plaza nueva."], 422);
                }
            }
            // ── 2-7. Todo en transacción para evitar registros parciales ───
            [$empleadoId, $cuentaCreada, $bienvenidaMail] = DB::connection('pgsql')->transaction(function () use (
                $data, $audUsuario, $ahora, $request,
                $nombre, $emailLower, $cargoNombre, $sucursalNombre,
                $tipoContrato, $esTemporal, $tienePeriodoPrueba
            ) {

            // ── 2. Crear empleado en core_db ───────────────────────────────
            $empleadoId = DB::connection('pgsql')->table('empleados')->insertGetId([
                'codigo'          => $data['codigo'],
                'nombres'         => $data['nombres'],
                'apellidos'       => $data['apellidos'],
                'email'           => $emailLower,
                'cargo_id'        => $data['cargo_id'] ?? null,
                'sucursal_id'     => $data['sucursal_id'] ?? null,
                'departamento_id' => $data['departamento_id'] ?? null,
                'plaza_id'        => $data['plaza_id'] ?? null,
                'salario_base'    => $data['salario_base'],
                'fecha_ingreso'   => $data['fecha_ingreso'],
                'es_pensionado'   => $data['es_pensionado'] ?? false,
                'activo'          => true,
                'sync_excluido'   => true,
                'aud_usuario'     => $audUsuario,
                'created_at'      => $ahora,
                'updated_at'      => $ahora,
            ]);

            // ── 3-6. Operaciones rrhh (con copia de empleado para satisfacer FKs) ──
            DB::connection('rrhh')->transaction(function () use (
                $data, $empleadoId, $audUsuario, $ahora, $request,
                $nombre, $emailLower, $cargoNombre, $sucursalNombre,
                $tipoContrato, $esTemporal, $tienePeriodoPrueba
            ) {

            // ── 3. Replicar empleado en rrhh_db (lo necesitan expediente + contratos) ─
            DB::connection('rrhh')->table('empleados')->insert([
                'id'             => $empleadoId,
                'codigo'         => $data['codigo'],
                'nombres'        => $data['nombres'],
                'apellidos'      => $data['apellidos'],
                'email'          => $emailLower,
                'cargo_id'       => $data['cargo_id'] ?? null,
                'sucursal_id'    => $data['sucursal_id'] ?? null,
                'departamento_id'=> $data['departamento_id'] ?? null,
                'salario_base'   => $data['salario_base'],
                'fecha_ingreso'  => $data['fecha_ingreso'],
                'activo'         => true,
                'aud_usuario'    => $audUsuario,
                'created_at'     => $ahora,
                'updated_at'     => $ahora,
            ]);
            // Avanzar la secuencia para evitar conflictos futuros
            DB::connection('rrhh')->statement(
                "SELECT setval(pg_get_serial_sequence('empleados','id'), GREATEST(nextval(pg_get_serial_sequence('empleados','id'))-1, ?))",
                [$empleadoId]
            );

            // ── 4. Datos personales ────────────────────────────────────────
            $datosPersonales = array_filter([
                'fecha_nacimiento' => $data['fecha_nacimiento'] ?? null,
                'genero'           => $data['genero'] ?? null,
                'estado_civil'     => $data['estado_civil'] ?? null,
                'nacionalidad'     => $data['nacionalidad'] ?? null,
                'lugar_nacimiento' => $data['lugar_nacimiento'] ?? null,
                'domicilio'        => $data['domicilio'] ?? null,
                'profesion'        => $data['profesion'] ?? null,
                'nivel_academico'  => $data['nivel_academico'] ?? null,
                'nombre_padre'     => $data['nombre_padre'] ?? null,
                'nombre_madre'     => $data['nombre_madre'] ?? null,
                'nombre_conyuge'   => $data['nombre_conyuge'] ?? null,
            ], fn($v) => $v !== null && $v !== '');

            if (!empty($datosPersonales)) {
                ExpedienteDatosPersonales::create(array_merge($datosPersonales, [
                    'empleado_id' => $empleadoId,
                    'aud_usuario' => $audUsuario,
                ]));
            }

            // ── 5. Documentos ──────────────────────────────────────────────
            $docs = [
                ['tipo' => 'dui',  'numero' => $data['dui_numero']  ?? null, 'entidad' => null,
                 'lugar_exp_texto' => $data['dui_lugar_exp'] ?? null, 'fecha_emision' => $data['dui_fecha_exp'] ?? null],
                ['tipo' => 'nit',  'numero' => $data['nit_numero']  ?? null, 'entidad' => null],
                ['tipo' => 'isss', 'numero' => $data['isss_numero'] ?? null, 'entidad' => null],
                ['tipo' => 'afp',  'numero' => $data['afp_numero']  ?? null, 'entidad' => $data['afp_entidad'] ?? null],
            ];
            foreach ($docs as $doc) {
                if (!empty($doc['numero'])) {
                    ExpedienteDocumento::create([
                        'empleado_id'     => $empleadoId,
                        'tipo'            => $doc['tipo'],
                        'numero'          => $doc['numero'],
                        'entidad_emisora' => $doc['entidad'],
                        'lugar_exp_texto' => $doc['lugar_exp_texto'] ?? null,
                        'fecha_emision'   => $doc['fecha_emision'] ?? null,
                    ]);
                }
            }

            // ── 5b. Cuenta bancaria (la ingresa RRHH en la contratación) o pago con cheque ──
            if ($data['pago_cheque'] ?? false) {
                DB::connection('rrhh')->table('empleado_pago_cheque')->updateOrInsert(['empleado_id' => $empleadoId], [
                    'activo' => true, 'motivo' => 'Marcado al contratar', 'marcado_por' => $audUsuario, 'marcado_en' => now(),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            if (!empty($data['numero_cuenta'])) {
                \App\Models\RRHH\ExpedienteCuentaBanco::create([
                    'empleado_id'   => $empleadoId,
                    'banco'         => $data['banco'] ?? null,
                    'tipo_cuenta'   => $data['tipo_cuenta'] ?? null,
                    'numero_cuenta' => preg_replace('/\s+/', '', $data['numero_cuenta']),
                    'titular'       => $nombre,
                    'es_principal'  => true,
                    'aud_usuario'   => $audUsuario,
                ]);
            }

            // ── 6. Contrato ────────────────────────────────────────────────
            if (!empty($data['tipo_contrato_id'])) {
                DB::connection('rrhh')->table('contratos_empleado')->insert([
                    'empleado_id'      => $empleadoId,
                    'empleado_nombre'  => $nombre,
                    'tipo_contrato_id' => $data['tipo_contrato_id'],
                    'fecha_inicio'     => $data['fecha_inicio_contrato'] ?? $data['fecha_ingreso'],
                    'fecha_fin'        => !empty($data['fecha_fin_contrato']) ? $data['fecha_fin_contrato'] : null,
                    'estado'           => 'activo',
                    'aud_usuario'      => $audUsuario,
                    'created_at'       => $ahora,
                    'updated_at'       => $ahora,
                ]);
            }

            // ── 7. Ingreso de Personal + Período de Prueba ─────────────────
            // Solo temporales y período de prueba (honorarios) pasan a Ingresos de Personal;
            // los indefinidos sin prueba entran directo a planilla de salarios.
            if ($esTemporal || $tienePeriodoPrueba) {
                $ingreso = IngresoPersonal::create([
                    'empleado_id'       => $empleadoId,
                    'registrado_por_id' => $request->user()?->id,
                    'empleado_nombre'   => $nombre,
                    'cargo_nombre'      => $cargoNombre,
                    'sucursal_nombre'   => $sucursalNombre,
                    'fecha_ingreso'     => $data['fecha_ingreso'],
                    'confirmacion'      => 'pendiente',
                    'aud_usuario'       => $audUsuario,
                ]);

                if ($tienePeriodoPrueba && !empty($data['prueba_fecha_inicio'])) {
                    PeriodoPrueba::create([
                        'ingreso_id'         => $ingreso->id,
                        'empleado_id'        => $empleadoId,
                        'fecha_inicio'       => $data['prueba_fecha_inicio'],
                        'fecha_fin_estimada' => $data['prueba_fecha_fin'] ?? null,
                        'estado'             => 'en_prueba',
                        'aud_usuario'        => $audUsuario,
                    ]);
                }
            }

            }); // fin rrhh transaction

            // ── 8. Tipo de planilla (pgsql) ────────────────────────────────
            if ($tienePeriodoPrueba && !empty($data['prueba_fecha_inicio'])) {
                // Durante la prueba: Honorarios
                $honorariosId = DB::connection('pgsql')->table('tipo_planilla')
                    ->where('slug', 'honorarios')->value('id') ?? 2;
                DB::connection('pgsql')->table('empleado_tipo_planilla')->insertOrIgnore([
                    'empleado_id'      => $empleadoId,
                    'tipo_planilla_id' => $honorariosId,
                    'fecha_inicio'     => $data['prueba_fecha_inicio'],
                    'fecha_fin'        => $data['prueba_fecha_fin'] ?? null,
                    'created_at'       => $ahora,
                    'updated_at'       => $ahora,
                ]);
                // El traslado a salarios NO se programa aquí: ocurre solo cuando se registra
                // que pasó el período de prueba (IngresoPersonalController::actualizarPeriodoPrueba),
                // desde el día siguiente al fin del contrato por honorarios.
            } elseif (!empty($data['tipo_planilla_id'])) {
                DB::connection('pgsql')->table('empleado_tipo_planilla')->insertOrIgnore([
                    'empleado_id'      => $empleadoId,
                    'tipo_planilla_id' => $data['tipo_planilla_id'],
                    'fecha_inicio'     => $data['fecha_ingreso'],
                    'fecha_fin'        => null,
                    'created_at'       => $ahora,
                    'updated_at'       => $ahora,
                ]);
            }

            // ── 9. Plaza nueva SOLO si RRHH la pide (fija o temporal). El contrato no decide la plaza.
            $nuevaTipo = $data['nueva_plaza_tipo'] ?? null;
            if ($nuevaTipo && empty($data['plaza_id']) && !empty($data['cargo_id'])) {
                $svc = app(\App\Services\RRHH\PlazaCodigoService::class);
                $codigoPlaza = $nuevaTipo === 'temporal'
                    ? $svc->temporal((int) $data['cargo_id'], isset($data['departamento_id']) ? (int) $data['departamento_id'] : null, $data['fecha_ingreso'])
                    : $svc->permanente((int) $data['cargo_id'], isset($data['departamento_id']) ? (int) $data['departamento_id'] : null, $data['fecha_ingreso']);

                $plazaId = DB::connection('pgsql')->table('plazas')->insertGetId([
                    'cargo_id'        => $data['cargo_id'] ?? null,
                    'departamento_id' => $data['departamento_id'] ?? null,
                    'codigo'          => $codigoPlaza,
                    'activo'          => true,
                    'puesto'          => $cargoNombre ?? '',
                    'sucursal_unidad' => $sucursalNombre ?? '',
                    'estado'          => 'ocupada',
                    'tipo_plaza'      => $nuevaTipo,
                    // Fin de la plaza (presupuesto), independiente del contrato
                    'fecha_fin'       => $nuevaTipo === 'temporal' ? ($data['nueva_plaza_fin'] ?? null) : null,
                    'fecha_creacion'  => $data['fecha_ingreso'],
                    'fecha_ocupacion' => $data['fecha_ingreso'],
                    'aud_usuario'     => $audUsuario,
                    'created_at'      => $ahora,
                    'updated_at'      => $ahora,
                ]);

                DB::connection('pgsql')->table('empleados')
                    ->where('id', $empleadoId)
                    ->update(['plaza_id' => $plazaId, 'updated_at' => $ahora]);
            }

            // ── 10. Cuenta de usuario: se programa después de la transacción ──
            $cuentaCreada   = false;
            $bienvenidaMail = null;

            // Historial de la plaza: ingreso con fecha efectiva = fecha de ingreso y usuario responsable
            $plazaFinal = DB::connection('pgsql')->table('empleados')->where('id', $empleadoId)->value('plaza_id');
            if ($plazaFinal) {
                app(\App\Services\RRHH\PlazaHistorialService::class)->ocupar(
                    (int) $plazaFinal, (int) $empleadoId, \Carbon\Carbon::parse($data['fecha_ingreso']), 'ingreso',
                    'Alta desde Nuevo colaborador'
                );
                DB::connection('pgsql')->table('plazas')->where('id', $plazaFinal)->update(['estado' => 'ocupada', 'updated_at' => $ahora]);
            }

            return [$empleadoId, $cuentaCreada, $bienvenidaMail];

            }); // fin pgsql transaction

            // Contrato de servicios profesionales (período de prueba) de una vez para unidades
            // administrativas; en sucursales lo elabora la jefatura de la sucursal.
            $contratoPS = null;
            if ($tienePeriodoPrueba && !$this->esEmpleadoDeRestaurante((int) $empleadoId)) {
                try {
                    $tipoPS = DB::connection('rrhh')->table('tipos_contrato')->where('es_periodo_prueba', true)->where('activo', true)->first();
                    $ing    = DB::connection('rrhh')->table('ingresos_personal')->where('empleado_id', $empleadoId)->orderByDesc('id')->first();
                    if ($tipoPS && $ing) {
                        $plant = DB::connection('rrhh')->table('plantillas_contrato')->where('tipo_contrato_id', $tipoPS->id)->where('activo', true)->orderBy('id')->first();
                        $finPrueba = DB::connection('rrhh')->table('periodos_prueba')->where('empleado_id', $empleadoId)->orderByDesc('id')->value('fecha_fin_estimada');
                        $contratoPS = \App\Models\RRHH\ContratoEmpleado::create([
                            'empleado_id'      => $empleadoId,
                            'empleado_nombre'  => $nombre,
                            'ingreso_id'       => $ing->id,
                            'tipo_contrato_id' => $tipoPS->id,
                            'plantilla_id'     => $plant?->id,
                            'fecha_inicio'     => $data['fecha_ingreso'],
                            'fecha_fin'        => $finPrueba,
                            'estado'           => 'activo',
                            'generado_por_id'  => $request->user()?->id,
                            'aud_usuario'      => $audUsuario,
                        ])->id;
                    }
                } catch (\Throwable $e) {
                    \Log::warning('NuevoColaborador: contrato PS no generado', ['empleado_id' => $empleadoId, 'error' => $e->getMessage()]);
                }
            }

            // Acceso al portal y bienvenida:
            //  - con período de prueba o temporal: cuando RRHH confirme que se presentó;
            //  - directo a planilla: el día de ingreso.
            $acceso = null;
            if (($data['crear_cuenta'] ?? false) && $emailLower) {
                $acceso = app(\App\Services\RRHH\AccesoUsuarioService::class)->programarAlta(
                    (int) $empleadoId, $esTemporal || $tienePeriodoPrueba, $data['fecha_ingreso'], $audUsuario
                );
                $cuentaCreada = $acceso === 'creado';
            }

            return response()->json([
                'success'       => true,
                'message'       => 'Colaborador creado correctamente.',
                'empleado_id'   => $empleadoId,
                'cuenta_creada' => $cuentaCreada,
                'acceso'        => $acceso,
                'contrato_ps_id' => $contratoPS,
            ], 201);
        });
    }
}
