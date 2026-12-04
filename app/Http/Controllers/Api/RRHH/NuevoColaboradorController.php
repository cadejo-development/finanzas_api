<?php

namespace App\Http\Controllers\Api\RRHH;

use App\Mail\RRHH\BienvenidaEmpleadoMail;
use App\Models\RRHH\ExpedienteDatosPersonales;
use App\Models\RRHH\ExpedienteDocumento;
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

        return response()->json(['success' => true, 'data' => $q->get()]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // GET /api/rrhh/admin/cargos
    // ─────────────────────────────────────────────────────────────────────────
    public function cargos(Request $request): JsonResponse
    {
        $q = DB::connection('pgsql')->table('cargos')
            ->where('activo', true)
            ->orderBy('nombre')
            ->select('id', 'nombre', 'codigo');

        // Filtrar por departamento cuando hay plazas configuradas; si no hay plazas
        // para ese departamento devolvemos todos los cargos activos para que el
        // usuario siempre tenga opciones disponibles.
        if ($request->filled('departamento_id')) {
            $deptId = (int) $request->departamento_id;
            $hayPlazas = DB::connection('pgsql')->table('plazas')
                ->where('departamento_id', $deptId)->where('activo', true)->exists();
            if ($hayPlazas) {
                $q->whereIn('id', fn ($s) =>
                    $s->select('cargo_id')->from('plazas')
                      ->where('departamento_id', $deptId)->where('activo', true)
                );
            }
        }

        return response()->json(['success' => true, 'data' => $q->get()]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // GET /api/rrhh/admin/check-codigo?codigo=xxx
    // ─────────────────────────────────────────────────────────────────────────
    public function checkCodigo(Request $request): JsonResponse
    {
        $codigo  = trim($request->query('codigo', ''));
        $exists  = $codigo !== '' && DB::connection('pgsql')
            ->table('empleados')->where('codigo', $codigo)->exists();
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
    // GET /api/rrhh/admin/plazas-disponibles?cargo_id=X&sucursal_id=Y
    // Retorna plazas con estado='vacante' para el cargo/sucursal dados.
    // ─────────────────────────────────────────────────────────────────────────
    public function plazasDisponibles(Request $request): JsonResponse
    {
        $q = DB::connection('pgsql')
            ->table('plazas')
            ->where('activo', true)
            ->where('estado', 'vacante')
            ->orderBy('codigo')
            ->select('id', 'codigo', 'puesto', 'sucursal_unidad', 'tipo_plaza');

        if ($request->filled('cargo_id')) {
            $q->where('cargo_id', (int) $request->cargo_id);
        }
        if ($request->filled('sucursal_id')) {
            $q->where('departamento_id', function ($sub) use ($request) {
                $sub->select('id')->from('departamentos')
                    ->where('sucursal_id', (int) $request->sucursal_id);
            });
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
                'nit_numero'            => 'nullable|string|max:60',
                'isss_numero'           => 'nullable|string|max:60',
                'afp_entidad'           => 'nullable|string|max:60',
                'afp_numero'            => 'nullable|string|max:60',
                // Acceso
                'crear_cuenta'          => 'boolean',
            ]);

            // ── 1. Validar unicidad de código ──────────────────────────────
            if (DB::connection('pgsql')->table('empleados')->where('codigo', $data['codigo'])->exists()) {
                return response()->json([
                    'message' => 'El código de empleado ya está en uso.',
                    'errors'  => ['codigo' => ['Ya existe un empleado con ese código.']],
                ], 422);
            }

            // Validar email único si se proporciona
            if (!empty($data['email'])) {
                $emailLower = strtolower(trim($data['email']));
                if (DB::connection('pgsql')->table('empleados')->whereRaw("LOWER(email) = ?", [$emailLower])->exists()) {
                    return response()->json([
                        'message' => 'El correo electrónico ya está registrado en otro empleado.',
                        'errors'  => ['email' => ['Este correo ya existe en el sistema.']],
                    ], 422);
                }
            }

            $audUsuario = $request->user()?->email;
            $ahora      = now();

            // ── 2. Crear empleado en core_db ───────────────────────────────
            $empleadoId = DB::connection('pgsql')->table('empleados')->insertGetId([
                'codigo'          => $data['codigo'],
                'nombres'         => $data['nombres'],
                'apellidos'       => $data['apellidos'],
                'email'           => !empty($data['email']) ? strtolower(trim($data['email'])) : null,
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

            // ── 3. Datos personales ────────────────────────────────────────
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

            // ── 4. Documentos ──────────────────────────────────────────────
            $docs = [
                ['tipo' => 'dui',  'numero' => $data['dui_numero']  ?? null, 'entidad' => null],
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
                    ]);
                }
            }

            // ── 5. Contrato inicial ────────────────────────────────────────
            if (!empty($data['tipo_contrato_id'])) {
                $nombre = trim("{$data['nombres']} {$data['apellidos']}");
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

            // ── 5b. Tipo de planilla ───────────────────────────────────────
            if (!empty($data['tipo_planilla_id'])) {
                DB::connection('pgsql')->table('empleado_tipo_planilla')->insertOrIgnore([
                    'empleado_id'      => $empleadoId,
                    'tipo_planilla_id' => $data['tipo_planilla_id'],
                    'fecha_inicio'     => $data['fecha_ingreso'],
                    'fecha_fin'        => null,
                    'created_at'       => $ahora,
                    'updated_at'       => $ahora,
                ]);
            }

            // ── 5c. Plaza PLTEMP para contratos temporales ─────────────────
            // Si se seleccionó un tipo de contrato temporal y no hay plaza asignada,
            // se crea automáticamente una plaza temporal con código PLTEMPmmYY.
            if (!empty($data['tipo_contrato_id']) && empty($data['plaza_id'])) {
                $tipoContrato = DB::connection('rrhh')
                    ->table('tipos_contrato')
                    ->where('id', $data['tipo_contrato_id'])
                    ->first();

                if ($tipoContrato && str_starts_with($tipoContrato->codigo, 'TEMP')) {
                    $mes    = \Carbon\Carbon::parse($data['fecha_ingreso'])->format('m');
                    $anio   = \Carbon\Carbon::parse($data['fecha_ingreso'])->format('y');
                    $base   = 'PLTEMP' . $mes . $anio;
                    $existe = DB::connection('pgsql')->table('plazas')
                        ->where('codigo', 'like', $base . '%')->count();
                    $codigoPlaza = $existe === 0 ? $base : $base . '-' . str_pad($existe + 1, 3, '0', STR_PAD_LEFT);

                    $plazaId = DB::connection('pgsql')->table('plazas')->insertGetId([
                        'cargo_id'          => $data['cargo_id'] ?? null,
                        'departamento_id'   => $data['departamento_id'] ?? null,
                        'codigo'            => $codigoPlaza,
                        'activo'            => true,
                        'puesto'            => DB::connection('pgsql')
                            ->table('cargos')->where('id', $data['cargo_id'])->value('nombre') ?? '',
                        'sucursal_unidad'   => DB::connection('pgsql')
                            ->table('sucursales')->where('id', $data['sucursal_id'])->value('nombre') ?? '',
                        'estado'            => 'ocupada',
                        'tipo_plaza'        => 'temporal',
                        'fecha_creacion'    => $data['fecha_ingreso'],
                        'fecha_ocupacion'   => $data['fecha_ingreso'],
                        'fecha_liberacion'  => $data['fecha_fin_contrato'] ?? null,
                        'aud_usuario'       => $audUsuario,
                        'created_at'        => $ahora,
                        'updated_at'        => $ahora,
                    ]);

                    // Asignar la plaza creada al empleado
                    DB::connection('pgsql')->table('empleados')
                        ->where('id', $empleadoId)
                        ->update(['plaza_id' => $plazaId, 'updated_at' => $ahora]);
                }
            }

            // ── 6. Cuenta de usuario + email de bienvenida ─────────────────
            $cuentaCreada = false;
            if (($data['crear_cuenta'] ?? false) && !empty($data['email'])) {
                $emailLower      = strtolower(trim($data['email']));
                $defaultPassword = env('DEFAULT_EMPLOYEE_PASSWORD', 'C@dejo2026');
                $nombre          = trim("{$data['nombres']} {$data['apellidos']}");

                // Verificar que el email no exista ya en users
                $userExistente = DB::connection('pgsql')
                    ->table('users')->whereRaw('LOWER(email) = ?', [$emailLower])->first();

                if ($userExistente) {
                    // Solo vincular
                    DB::connection('pgsql')->table('empleados')
                        ->where('id', $empleadoId)
                        ->update(['user_id' => $userExistente->id, 'updated_at' => $ahora]);
                } else {
                    $userId = DB::connection('pgsql')->table('users')->insertGetId([
                        'name'                  => $nombre,
                        'email'                 => $emailLower,
                        'password'              => Hash::make($defaultPassword),
                        'activo'                => true,
                        'force_password_change' => true,
                        'sucursal_id'           => $data['sucursal_id'] ?? null,
                        'aud_usuario'           => 'nuevo_colaborador',
                        'created_at'            => $ahora,
                        'updated_at'            => $ahora,
                    ]);

                    DB::connection('pgsql')->table('role_user')->insertOrIgnore([
                        'user_id'    => $userId,
                        'role_id'    => 24,
                        'created_at' => $ahora,
                        'updated_at' => $ahora,
                    ]);

                    DB::connection('pgsql')->table('empleados')
                        ->where('id', $empleadoId)
                        ->update(['user_id' => $userId, 'updated_at' => $ahora]);

                    $cuentaCreada = true;

                    try {
                        $portal = rtrim(config('app.frontend_rrhh_url', 'https://portal.cervezacadejo.com'), '/');
                        Mail::to($emailLower)->send(new BienvenidaEmpleadoMail(
                            nombreEmpleado:   $nombre,
                            emailEmpleado:    $emailLower,
                            passwordTemporal: $defaultPassword,
                            portalUrl:        $portal,
                        ));
                    } catch (\Throwable $e) {
                        // No fallar si el correo falla — solo logear
                        \Log::warning("Bienvenida no enviada a {$emailLower}: " . $e->getMessage());
                    }
                }
            }

            return response()->json([
                'success'       => true,
                'message'       => 'Colaborador creado correctamente.',
                'empleado_id'   => $empleadoId,
                'cuenta_creada' => $cuentaCreada,
            ], 201);
        });
    }
}
