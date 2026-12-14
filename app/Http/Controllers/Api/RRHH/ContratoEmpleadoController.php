<?php

namespace App\Http\Controllers\Api\RRHH;

use App\Models\RRHH\ContratoEmpleado;
use App\Models\RRHH\IngresoPersonal;
use App\Models\RRHH\PlantillaContrato;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ContratoEmpleadoController extends RRHHBaseController
{
    use \App\Http\Controllers\Api\RRHH\Traits\RRHHCapturesExceptions;

    /**
     * GET /api/rrhh/empleados/{empleadoId}/validar-contrato?plantilla_id=X
     * Devuelve las variables de la plantilla que están vacías en el expediente del empleado.
     */
    public function validarDatos(Request $request, int $empleadoId): JsonResponse
    {
        $faltantes = $this->faltantesContrato(
            $empleadoId,
            $request->query('plantilla_id') ? (int) $request->query('plantilla_id') : null,
            $request->query('tipo_contrato_id') ? (int) $request->query('tipo_contrato_id') : null,
        );

        $agrupados = [];
        foreach ($faltantes as $f) {
            $agrupados[$f['fuente']][] = $f['label'];
        }

        return response()->json([
            'success'   => true,
            'faltantes' => $faltantes,
            'agrupados' => $agrupados,
        ]);
    }

    /** Documentos de respaldo que exige el contrato definitivo (archivos del expediente). */
    public const DOCUMENTOS_DEFINITIVO = [
        'antecedentes_policiales' => 'Antecedentes policiales (solvencia)',
        'antecedentes_penales'    => 'Antecedentes penales',
        'contrato_banco'          => 'Copia del contrato de la cuenta bancaria',
    ];

    /** Datos que exige todo contrato definitivo (indefinido): documentos y generales del colaborador. */
    private const REQUERIDOS_DEFINITIVO = [
        '{{dui}}', '{{isss}}', '{{afp}}',
        '{{genero}}', '{{estado_civil}}', '{{edad}}', '{{nacionalidad}}', '{{profesion}}', '{{domicilio}}',
    ];

    /**
     * Datos faltantes del colaborador para elaborar el contrato:
     * las variables que usa la plantilla y, si el contrato es definitivo, siempre
     * DUI, ISSS, AFP y las generales.
     */
    private function faltantesContrato(int $empleadoId, ?int $plantillaId, ?int $tipoContratoId): array
    {
        $meta = [
            '{{genero}}'          => ['label' => 'Género',                   'fuente' => 'Datos Personales'],
            '{{estado_civil}}'    => ['label' => 'Estado civil',              'fuente' => 'Datos Personales'],
            '{{edad}}'            => ['label' => 'Edad / Fecha de nacimiento','fuente' => 'Datos Personales'],
            '{{nacionalidad}}'    => ['label' => 'Nacionalidad',              'fuente' => 'Datos Personales'],
            '{{profesion}}'       => ['label' => 'Profesión u Oficio',        'fuente' => 'Datos Personales'],
            '{{domicilio}}'       => ['label' => 'Domicilio',                 'fuente' => 'Datos Personales'],
            '{{dui}}'             => ['label' => 'Número de DUI (o NIT si es extranjero)', 'fuente' => 'Documentos'],
            '{{documento_identidad}}' => ['label' => 'Número de DUI (o NIT si es extranjero)', 'fuente' => 'Documentos'],
            '{{dui_expedido_en}}' => ['label' => 'Lugar de expedición DUI',   'fuente' => 'Documentos'],
            '{{dui_fecha_exp}}'   => ['label' => 'Fecha de expedición DUI',   'fuente' => 'Documentos'],
            '{{isss}}'            => ['label' => 'Número de ISSS',            'fuente' => 'Documentos'],
            '{{afp}}'             => ['label' => 'Número de AFP/NUP',         'fuente' => 'Documentos'],
            '{{salario}}'         => ['label' => 'Salario base',              'fuente' => 'Datos de empleado'],
            '{{cargo}}'           => ['label' => 'Cargo',                     'fuente' => 'Datos de empleado'],
            '{{sucursal}}'        => ['label' => 'Sucursal',                  'fuente' => 'Datos de empleado'],
        ];

        $requeridas = [];
        $plantilla  = $plantillaId ? PlantillaContrato::find($plantillaId) : null;
        $tipoContratoId = $tipoContratoId ?: (int) ($plantilla?->tipo_contrato_id);

        // Período de prueba por servicios profesionales: no exige la información completa
        if ($tipoContratoId && DB::connection('rrhh')->table('tipos_contrato')->where('id', $tipoContratoId)->value('es_periodo_prueba')) {
            return [];
        }
        if ($plantilla) {
            preg_match_all('/\{\{(\w+)\}\}/', (string) $plantilla->contenido, $m);
            $requeridas = array_map(fn ($v) => '{{' . $v . '}}', $m[1]);
            $tipoContratoId = $tipoContratoId ?: (int) $plantilla->tipo_contrato_id;
        }
        if ($tipoContratoId && $this->esTipoDefinitivo($tipoContratoId)) {
            $requeridas = array_merge($requeridas, self::REQUERIDOS_DEFINITIVO);
        }
        $requeridas = array_values(array_unique(array_filter($requeridas, fn ($v) => isset($meta[$v]))));
        if (empty($requeridas)) return [];

        $fake = new ContratoEmpleado();
        $fake->empleado_id = $empleadoId;
        $vars = $this->buildVars($fake);

        // Extranjeros: el NIT sustituye al DUI (con él se autoriza el trabajo y se retienen impuestos)
        $usaNit = trim((string) ($vars['{{dui}}'] ?? '')) === '' && trim((string) ($vars['{{nit}}'] ?? '')) !== '';

        $faltantes = [];
        foreach ($requeridas as $var) {
            if ($usaNit && in_array($var, ['{{dui}}', '{{dui_expedido_en}}', '{{dui_fecha_exp}}'], true)) continue;
            if (trim((string) ($vars[$var] ?? '')) === '') {
                $faltantes[] = ['variable' => $var, 'label' => $meta[$var]['label'], 'fuente' => $meta[$var]['fuente']];
            }
        }

        // Definitivo: documentos de respaldo cargados en el expediente
        if ($tipoContratoId && $this->esTipoDefinitivo($tipoContratoId)) {
            $cargados = DB::connection('rrhh')->table('expediente_archivos')
                ->where('empleado_id', $empleadoId)->whereIn('tipo', array_keys(self::DOCUMENTOS_DEFINITIVO))
                ->pluck('tipo')->unique()->all();
            foreach (self::DOCUMENTOS_DEFINITIVO as $tipo => $label) {
                if (!in_array($tipo, $cargados, true)) {
                    $faltantes[] = ['variable' => $tipo, 'label' => $label, 'fuente' => 'Documentos para contrato definitivo'];
                }
            }
        }
        return $faltantes;
    }

    private function esPersonalRrhh(): bool
    {
        return $this->esAdminRrhh() || $this->esAnalistaRrhh()
            || $this->getEffectiveUser()->hasRole('tecnico_planillas', self::RRHH_SYSTEM_ID);
    }

    /** Las jefaturas de sucursal (lejos de casa matriz) elaboran el contrato de servicios profesionales de su personal. */
    private function puedeContratoSucursal(int $empleadoId, int $tipoContratoId): bool
    {
        return $tipoContratoId
            && DB::connection('rrhh')->table('tipos_contrato')->where('id', $tipoContratoId)->value('es_periodo_prueba')
            && $this->esEmpleadoDeRestaurante($empleadoId)
            && in_array($empleadoId, array_map('intval', $this->getSubordinadosIds()), true);
    }

    private function esTipoDefinitivo(int $tipoContratoId): bool
    {
        $tipo = DB::connection('rrhh')->table('tipos_contrato')->where('id', $tipoContratoId)->first();
        return $tipo && !$tipo->es_periodo_prueba && $tipo->duracion_dias === null
            && !str_starts_with((string) ($tipo->codigo ?? ''), 'TEMP');
    }

    /** Mensaje de bloqueo si faltan datos del colaborador para el contrato, o null. */
    private function bloqueoDatosContrato(int $empleadoId, ?int $plantillaId, int $tipoContratoId): ?string
    {
        $f = $this->faltantesContrato($empleadoId, $plantillaId, $tipoContratoId);
        if (empty($f)) return null;
        return 'Faltan datos o documentos del colaborador para el contrato: ' . implode(', ', array_column($f, 'label'))
            . '. Complétalos en su expediente.';
    }

    /** GET /api/rrhh/empleados/{empleadoId}/contratos */
    public function porEmpleado(int $empleadoId): JsonResponse
    {
        $contratos = ContratoEmpleado::with(['tipoContrato', 'plantilla'])
            ->where('empleado_id', $empleadoId)
            ->orderByDesc('fecha_inicio')
            ->get();

        return response()->json(['success' => true, 'data' => $contratos]);
    }

    /** POST /api/rrhh/empleados/{empleadoId}/contratos */
    public function storeParaEmpleado(Request $request, int $empleadoId): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request, $empleadoId) {
            if (!$this->esPersonalRrhh()) {
                return response()->json(['success' => false, 'message' => 'Solo el departamento de RRHH puede elaborar contratos.'], 403);
            }

            $emp = DB::connection('pgsql')
                ->table('empleados as e')
                ->leftJoin('cargos as c', 'c.id', '=', 'e.cargo_id')
                ->where('e.id', $empleadoId)
                ->select('e.nombres', 'e.apellidos', 'c.funciones as cargo_funciones', 'c.horario as cargo_horario')
                ->first();

            abort_unless($emp, 404, 'Empleado no encontrado.');

            $v = $request->validate([
                'tipo_contrato_id' => 'required|integer|exists:rrhh.tipos_contrato,id',
                'plantilla_id'     => 'nullable|integer|exists:rrhh.plantillas_contrato,id',
                'fecha_inicio'     => 'required|date',
                'fecha_fin'        => 'nullable|date|after:fecha_inicio',
                'funciones'        => 'nullable|string|max:5000',
                'horario'          => 'nullable|string|max:200',
                'notas'            => 'nullable|string|max:2000',
            ]);

            // El contrato definitivo solo después de aprobado el período de prueba (AP de contratación)
            if ($msg = $this->bloqueoContratoDefinitivo((int) $v['tipo_contrato_id'], $empleadoId)) {
                return response()->json(['success' => false, 'message' => $msg], 422);
            }
            // Documentación completa: DUI, ISSS, AFP y generales (definitivo) + variables de la plantilla
            if ($msg = $this->bloqueoDatosContrato($empleadoId, isset($v['plantilla_id']) ? (int) $v['plantilla_id'] : null, (int) $v['tipo_contrato_id'])) {
                return response()->json(['success' => false, 'message' => $msg], 422);
            }

            // Auto-poblar funciones/horario desde el perfil del cargo si no se enviaron
            $v['funciones'] = $v['funciones'] ?: $emp->cargo_funciones;
            $v['horario']   = $v['horario']   ?: $emp->cargo_horario;

            $contrato = ContratoEmpleado::create([
                ...$v,
                'empleado_id'     => $empleadoId,
                'empleado_nombre' => trim($emp->nombres . ' ' . $emp->apellidos),
                'estado'          => 'activo',
                'generado_por_id' => Auth::id(),
                'aud_usuario'     => Auth::user()->email,
            ]);

            $contrato->load('tipoContrato');

            return response()->json(['success' => true, 'data' => $contrato], 201);
        });
    }

    /** GET /api/rrhh/ingresos/{ingresoId}/contratos */
    public function porIngreso(int $ingresoId): JsonResponse
    {
        IngresoPersonal::findOrFail($ingresoId);

        $contratos = ContratoEmpleado::with(['tipoContrato'])
            ->where('ingreso_id', $ingresoId)
            ->orderByDesc('fecha_inicio')
            ->get();

        return response()->json(['success' => true, 'data' => $contratos]);
    }

    /** POST /api/rrhh/ingresos/{ingresoId}/contratos */
    public function store(Request $request, int $ingresoId): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request, $ingresoId) {
            $ingreso = IngresoPersonal::findOrFail($ingresoId);
            $tipoSol = (int) $request->input('tipo_contrato_id');
            if (!$this->esPersonalRrhh() && !$this->puedeContratoSucursal((int) $ingreso->empleado_id, $tipoSol)) {
                return response()->json(['success' => false, 'message' => 'Solo RRHH elabora contratos; las jefaturas de sucursal solo el de servicios profesionales de su personal.'], 403);
            }

            $v = $request->validate([
                'tipo_contrato_id' => 'required|integer|exists:rrhh.tipos_contrato,id',
                'plantilla_id'     => 'nullable|integer|exists:rrhh.plantillas_contrato,id',
                'fecha_inicio'     => 'required|date',
                'fecha_fin'        => 'nullable|date|after:fecha_inicio',
                'funciones'        => 'nullable|string|max:5000',
                'horario'          => 'nullable|string|max:200',
                'notas'            => 'nullable|string|max:2000',
            ]);

            // El contrato definitivo solo después de aprobado el período de prueba (AP de contratación)
            if ($msg = $this->bloqueoContratoDefinitivo((int) $v['tipo_contrato_id'], (int) $ingreso->empleado_id)) {
                return response()->json(['success' => false, 'message' => $msg], 422);
            }
            // Documentación completa: DUI, ISSS, AFP y generales (definitivo) + variables de la plantilla
            if ($msg = $this->bloqueoDatosContrato((int) $ingreso->empleado_id, isset($v['plantilla_id']) ? (int) $v['plantilla_id'] : null, (int) $v['tipo_contrato_id'])) {
                return response()->json(['success' => false, 'message' => $msg], 422);
            }

            // Auto-poblar funciones/horario desde el perfil del cargo del empleado si no se enviaron
            if (empty($v['funciones']) || empty($v['horario'])) {
                $cargo = DB::connection('pgsql')
                    ->table('empleados as e')
                    ->leftJoin('cargos as c', 'c.id', '=', 'e.cargo_id')
                    ->where('e.id', $ingreso->empleado_id)
                    ->select('c.funciones', 'c.horario')
                    ->first();

                $v['funciones'] = $v['funciones'] ?: $cargo?->funciones;
                $v['horario']   = $v['horario']   ?: $cargo?->horario;
            }

            $contrato = ContratoEmpleado::create([
                ...$v,
                'empleado_id'      => $ingreso->empleado_id,
                'empleado_nombre'  => $ingreso->empleado_nombre,
                'ingreso_id'       => $ingresoId,
                'estado'           => 'activo',
                'generado_por_id'  => Auth::id(),
                'aud_usuario'      => Auth::user()->email,
            ]);

            $contrato->load('tipoContrato');

            return response()->json(['success' => true, 'data' => $contrato], 201);
        });
    }

    /** PATCH /api/rrhh/contratos/{id}/estado */
    public function actualizarEstado(Request $request, int $id): JsonResponse
    {
        return $this->captureAndRespond($request, function () use ($request, $id) {
            $contrato = ContratoEmpleado::findOrFail($id);

            $v = $request->validate([
                'estado' => 'required|in:' . implode(',', ContratoEmpleado::ESTADOS),
                'notas'  => 'nullable|string|max:2000',
            ]);

            $contrato->update([...$v, 'aud_usuario' => Auth::user()->email]);

            return response()->json(['success' => true, 'data' => $contrato]);
        });
    }

    /**
     * GET /api/rrhh/contratos/{id}/preview
     * Devuelve el contenido de la plantilla con las variables sustituidas.
     */
    public function preview(int $id): JsonResponse
    {
        $contrato = ContratoEmpleado::with(['tipoContrato', 'plantilla', 'ingreso'])->findOrFail($id);

        if (!$contrato->plantilla) {
            return response()->json([
                'success' => false,
                'message' => 'Este contrato no tiene una plantilla asociada.',
            ], 422);
        }

        $contenido = $this->renderPlantilla($contrato->plantilla->contenido, $contrato);

        return response()->json(['success' => true, 'contenido' => $contenido]);
    }

    /**
     * GET /api/rrhh/contratos/{id}/pdf
     * Genera y descarga el PDF del contrato con variables sustituidas.
     */
    public function pdf(int $id): Response
    {
        $contrato = ContratoEmpleado::with(['tipoContrato', 'plantilla', 'ingreso'])->findOrFail($id);

        abort_unless($contrato->plantilla, 422, 'Este contrato no tiene una plantilla asociada.');

        $contenido = $this->renderPlantilla($contrato->plantilla->contenido, $contrato);

        $pdf = Pdf::setOptions([
            'isRemoteEnabled' => true,
            'defaultFont'     => 'helvetica',
            'dpi'             => 96,
        ])->loadView('pdf.contrato', [
            'contenido'    => $contenido,
            'tipoContrato' => $contrato->tipoContrato?->nombre ?? 'Contrato',
        ])->setPaper('letter', 'portrait');

        $nombre = 'Contrato_' . str_replace(' ', '_', $contrato->empleado_nombre) . "_{$id}.pdf";

        return $pdf->download($nombre);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────────

    private function renderPlantilla(string $contenido, ContratoEmpleado $contrato): string
    {
        $vars = $this->buildVars($contrato);

        // Evaluar ternarios: {{variable ? 'texto si' : 'texto no'}}
        $contenido = preg_replace_callback(
            "/\{\{(\w+)\s*\?\s*'(.*?)'\s*:\s*'(.*?)'\}\}/u",
            function ($m) use ($vars) {
                $valor = $vars['{{'.$m[1].'}}'] ?? '';
                return trim($valor) !== '' ? $m[2] : $m[3];
            },
            $contenido
        );

        return str_replace(array_keys($vars), array_values($vars), $contenido);
    }

    private function buildVars(ContratoEmpleado $contrato): array
    {
        $ingreso = $contrato->ingreso;

        // ── Datos desde pgsql ────────────────────────────────────────────────
        $emp = null;
        if ($contrato->empleado_id) {
            $emp = DB::connection('pgsql')
                ->table('empleados as e')
                ->leftJoin('cargos as c',       'c.id', '=', 'e.cargo_id')
                ->leftJoin('sucursales as s',    's.id', '=', 'e.sucursal_id')
                ->leftJoin('departamentos as d', 'd.id', '=', 'e.departamento_id')
                ->where('e.id', $contrato->empleado_id)
                ->select(
                    'e.nombres', 'e.apellidos',
                    'e.salario_base',
                    'c.nombre as cargo',
                    's.nombre as sucursal',
                    'd.nombre as departamento'
                )
                ->first();
        }

        // ── Datos personales desde rrhh ──────────────────────────────────────
        $datosPersonales = null;
        $dui = $isss = $afp = $nit = null;

        if ($contrato->empleado_id) {
            $datosPersonales = DB::connection('rrhh')
                ->table('expediente_datos_personales')
                ->where('empleado_id', $contrato->empleado_id)
                ->first();

            $docs = DB::connection('rrhh')
                ->table('expediente_documentos')
                ->where('empleado_id', $contrato->empleado_id)
                ->get()
                ->keyBy(fn($d) => strtolower($d->tipo));

            $dui  = $docs->get('dui');
            $nit  = $docs->get('nit');   // extranjeros: permiso de trabajo y retenciones con NIT
            $isss = $docs->get('isss');
            $afp  = $docs->get('afp') ?? $docs->get('nup') ?? $docs->get('afp/nup');
        }

        // ── Nombre completo ──────────────────────────────────────────────────
        $nombres    = $emp ? trim($emp->nombres)   : '';
        $apellidos  = $emp ? trim($emp->apellidos) : '';
        $nombreCompleto = $emp
            ? trim($nombres . ' ' . $apellidos)
            : $contrato->empleado_nombre;

        // ── Cargo / sucursal ─────────────────────────────────────────────────
        $cargoNombre    = $emp?->cargo       ?? $ingreso?->cargo_nombre    ?? '';
        $sucursalNombre = $emp?->sucursal    ?? $ingreso?->sucursal_nombre ?? '';
        $deptNombre     = $emp?->departamento ?? '';

        // ── Salario ──────────────────────────────────────────────────────────
        $salarioBase = (float) ($emp?->salario_base ?? 0);
        $salarioFmt  = '$' . number_format($salarioBase, 2);
        $salarioLetras = $salarioBase > 0 ? $this->dineroEnLetras($salarioBase) : '';

        // ── Documentos ───────────────────────────────────────────────────────
        $duiNum       = $dui?->numero ?? '';
        $duiLugar     = $dui?->lugar_exp_texto ?? '';
        $duiFechaExp  = $dui?->fecha_emision
            ? Carbon::parse($dui->fecha_emision)->locale('es')->isoFormat('D [de] MMMM [de] YYYY')
            : '';
        $isssNum   = $isss?->numero ?? '';
        $nitNum    = $nit?->numero ?? '';
        // Documento de identidad para el contrato: DUI (salvadoreños) o NIT (extranjeros)
        $docIdentidad = $duiNum !== '' ? "Documento Único de Identidad número {$duiNum}"
            : ($nitNum !== '' ? "Número de Identificación Tributaria {$nitNum}" : '');
        $afpNum    = $afp?->numero ?? '';

        // ── Estado civil / género ────────────────────────────────────────────
        $estadoCivil = match(strtolower($datosPersonales?->estado_civil ?? '')) {
            'soltero', 'soltera' => 'Soltero/a',
            'casado', 'casada'   => 'Casado/a',
            'divorciado', 'divorciada' => 'Divorciado/a',
            'viudo', 'viuda'     => 'Viudo/a',
            'union_libre'        => 'Unión libre',
            default              => $datosPersonales?->estado_civil ?? '',
        };
        $genero       = ucfirst(strtolower($datosPersonales?->genero ?? ''));
        $nacionalidad = $datosPersonales?->nacionalidad ?? 'salvadoreño/a';

        $profesion = trim($datosPersonales?->profesion ?? '');
        if ($profesion === '') $profesion = 'Empleado';

        $domicilio = trim($datosPersonales?->domicilio ?? '');
        if ($domicilio === '' && $contrato->empleado_id) {
            $dir = DB::connection('rrhh')
                ->table('expediente_direcciones')
                ->where('empleado_id', $contrato->empleado_id)
                ->where('es_principal', true)
                ->first();
            if ($dir) {
                $domicilio = implode(', ', array_filter([
                    trim($dir->municipio ?? ''),
                    trim($dir->departamento_geo ?? ''),
                ]));
            }
        }

        // ── Fechas ───────────────────────────────────────────────────────────
        $fechaInicio      = $contrato->fecha_inicio ? Carbon::parse($contrato->fecha_inicio) : null;
        $fechaFin         = $contrato->fecha_fin    ? Carbon::parse($contrato->fecha_fin)    : null;
        $fechaFirma       = $fechaInicio ?? Carbon::now();
        $fechaNacimiento  = $datosPersonales?->fecha_nacimiento
            ? Carbon::parse($datosPersonales->fecha_nacimiento)
            : null;
        $edad = $fechaNacimiento ? $fechaNacimiento->age . ' años' : '';

        $fmtDate = fn(?Carbon $d) => $d ? $d->format('d/m/Y') : '';
        $fmtDateLetras = fn(?Carbon $d) => $d
            ? $d->locale('es')->isoFormat('D [de] MMMM [de] YYYY')
            : '';

        // ── Año / ciudad ─────────────────────────────────────────────────────
        $anio       = $fechaFirma->year;
        $ciudadFirma = 'San Salvador';

        return [
            '{{nombre}}'              => $nombreCompleto,
            '{{nombres}}'             => $nombres,
            '{{apellidos}}'           => $apellidos,
            '{{cargo}}'               => $cargoNombre,
            '{{sucursal}}'            => $sucursalNombre,
            '{{departamento}}'        => $deptNombre,
            '{{salario}}'             => $salarioFmt,
            '{{salario_letras}}'      => $salarioLetras,
            '{{dui}}'                 => $duiNum,
            '{{nit}}'                 => $nitNum,
            '{{documento_identidad}}' => $docIdentidad,
            '{{dui_expedido_en}}'     => $duiLugar,
            '{{dui_fecha_exp}}'       => $duiFechaExp,
            '{{isss}}'                => $isssNum,
            '{{afp}}'                 => $afpNum,
            '{{estado_civil}}'        => $estadoCivil,
            '{{genero}}'              => $genero,
            '{{edad}}'                => $edad,
            '{{nacionalidad}}'        => $nacionalidad,
            '{{profesion}}'           => $profesion,
            '{{domicilio}}'           => $domicilio,
            '{{fecha_nacimiento}}'    => $fmtDate($fechaNacimiento),
            '{{fecha_inicio}}'        => $fmtDate($fechaInicio),
            '{{fecha_inicio_letras}}' => $fmtDateLetras($fechaInicio),
            '{{fecha_fin}}'           => $fmtDate($fechaFin),
            '{{fecha_fin_letras}}'    => $fmtDateLetras($fechaFin),
            '{{tipo_contrato}}'       => $contrato->tipoContrato?->nombre ?? '',
            '{{fecha_firma}}'         => $fmtDate($fechaFirma),
            '{{fecha_firma_letras}}'  => $fmtDateLetras($fechaFirma),
            '{{anio}}'                => (string) $anio,
            '{{ciudad_firma}}'        => $ciudadFirma,
            '{{patrono}}'             => 'David Arthur Falkenstein Algara',
            '{{nit_patrono}}'         => '0614-120411-105-11',
            '{{funciones}}'           => $contrato->funciones ?? '',
            '{{horario}}'             => $contrato->horario ?? '',
        ];
    }

    /**
     * Convierte un monto en dólares a letras en español.
     * Ej: 408.80 → "cuatrocientos ocho 80/100 dólares"
     */
    private function dineroEnLetras(float $monto): string
    {
        $entero   = (int) $monto;
        $centavos = (int) round(($monto - $entero) * 100);

        return $this->enteroEnLetras($entero) . ' ' . sprintf('%02d', $centavos) . '/100 dólares';
    }

    private function enteroEnLetras(int $n): string
    {
        if ($n === 0) return 'cero';

        $unidades   = ['', 'un', 'dos', 'tres', 'cuatro', 'cinco', 'seis', 'siete', 'ocho', 'nueve',
                        'diez', 'once', 'doce', 'trece', 'catorce', 'quince', 'dieciséis', 'diecisiete',
                        'dieciocho', 'diecinueve'];
        $decenas    = ['', '', 'veinte', 'treinta', 'cuarenta', 'cincuenta', 'sesenta', 'setenta',
                        'ochenta', 'noventa'];
        $centenas   = ['', 'ciento', 'doscientos', 'trescientos', 'cuatrocientos', 'quinientos',
                        'seiscientos', 'setecientos', 'ochocientos', 'novecientos'];

        if ($n < 20)   return $unidades[$n];
        if ($n < 100)  {
            $d = intdiv($n, 10); $u = $n % 10;
            return $decenas[$d] . ($u ? ' y ' . $unidades[$u] : '');
        }
        if ($n === 100) return 'cien';
        if ($n < 1000) {
            $c = intdiv($n, 100); $r = $n % 100;
            return $centenas[$c] . ($r ? ' ' . $this->enteroEnLetras($r) : '');
        }
        if ($n < 2000) {
            $r = $n % 1000;
            return 'mil' . ($r ? ' ' . $this->enteroEnLetras($r) : '');
        }
        if ($n < 1000000) {
            $miles = intdiv($n, 1000); $r = $n % 1000;
            return $this->enteroEnLetras($miles) . ' mil' . ($r ? ' ' . $this->enteroEnLetras($r) : '');
        }

        return (string) $n;
    }
    /**
     * Contrato definitivo (indefinido) para quien estuvo en período de prueba: solo cuando la
     * prueba fue aprobada (AP de contratación). Devuelve el mensaje de bloqueo o null.
     */
    private function bloqueoContratoDefinitivo(int $tipoContratoId, int $empleadoId): ?string
    {
        if (!$this->esTipoDefinitivo($tipoContratoId)) return null;

        $prueba = DB::connection('rrhh')->table('periodos_prueba')->where('empleado_id', $empleadoId)
            ->orderByDesc('fecha_inicio')->orderByDesc('id')->first(['estado']);
        if (!$prueba || $prueba->estado === 'aprobado') return null;

        return 'El contrato definitivo se genera después de aprobado el período de prueba y la AP de contratación. '
            . 'Estado actual del período de prueba: ' . str_replace('_', ' ', $prueba->estado) . '.';
    }
}
