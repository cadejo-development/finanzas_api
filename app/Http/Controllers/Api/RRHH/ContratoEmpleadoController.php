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
        $plantillaId = $request->query('plantilla_id');

        if (!$plantillaId) {
            return response()->json(['success' => true, 'faltantes' => []]);
        }

        $plantilla = PlantillaContrato::find($plantillaId);
        if (!$plantilla) {
            return response()->json(['success' => true, 'faltantes' => []]);
        }

        // Extraer todas las {{variables}} usadas en la plantilla
        preg_match_all('/\{\{(\w+)\}\}/', $plantilla->contenido, $matches);
        $usedVars = array_unique(array_map(fn($v) => '{{'.$v.'}}', $matches[1]));

        // Resolver variables con un contrato ficticio (sin persistir)
        $fakeContrato          = new ContratoEmpleado();
        $fakeContrato->empleado_id = $empleadoId;
        $vars = $this->buildVars($fakeContrato);

        // Metadatos: qué label y dónde se completa cada variable
        $meta = [
            '{{genero}}'          => ['label' => 'Género',                   'fuente' => 'Datos Personales'],
            '{{estado_civil}}'    => ['label' => 'Estado civil',              'fuente' => 'Datos Personales'],
            '{{edad}}'            => ['label' => 'Edad / Fecha de nacimiento','fuente' => 'Datos Personales'],
            '{{nacionalidad}}'    => ['label' => 'Nacionalidad',              'fuente' => 'Datos Personales'],
            '{{profesion}}'       => ['label' => 'Profesión u Oficio',        'fuente' => 'Datos Personales'],
            '{{domicilio}}'       => ['label' => 'Domicilio',                 'fuente' => 'Datos Personales'],
            '{{dui}}'             => ['label' => 'Número de DUI',             'fuente' => 'Documentos'],
            '{{dui_expedido_en}}' => ['label' => 'Lugar de expedición DUI',   'fuente' => 'Documentos'],
            '{{dui_fecha_exp}}'   => ['label' => 'Fecha de expedición DUI',   'fuente' => 'Documentos'],
            '{{isss}}'            => ['label' => 'Número de ISSS',            'fuente' => 'Documentos'],
            '{{afp}}'             => ['label' => 'Número de AFP/NUP',         'fuente' => 'Documentos'],
            '{{salario}}'         => ['label' => 'Salario base',              'fuente' => 'Datos de empleado'],
            '{{cargo}}'           => ['label' => 'Cargo',                     'fuente' => 'Datos de empleado'],
            '{{sucursal}}'        => ['label' => 'Sucursal',                  'fuente' => 'Datos de empleado'],
        ];

        // Variables que el usuario llena en el formulario — no validar aquí
        $formVars = ['{{funciones}}', '{{horario}}', '{{fecha_inicio}}', '{{fecha_fin}}',
                     '{{fecha_inicio_letras}}', '{{fecha_fin_letras}}', '{{notas}}',
                     '{{nombres}}', '{{apellidos}}', '{{tipo_contrato}}',
                     '{{fecha_firma}}', '{{fecha_firma_letras}}', '{{anio}}', '{{ciudad_firma}}',
                     '{{patrono}}', '{{nit_patrono}}', '{{nombre}}',
                     '{{salario_letras}}', '{{departamento}}'];

        $faltantes = [];
        foreach ($usedVars as $var) {
            if (in_array($var, $formVars) || !isset($meta[$var])) continue;
            if (trim($vars[$var] ?? '') === '') {
                $faltantes[] = [
                    'variable' => $var,
                    'label'    => $meta[$var]['label'],
                    'fuente'   => $meta[$var]['fuente'],
                ];
            }
        }

        // Agrupar por fuente para el frontend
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
            if (!$this->esAdminRrhh() && !$this->esAnalistaRrhh()) {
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
            if (!$this->esAdminRrhh() && !$this->esAnalistaRrhh()) {
                return response()->json(['success' => false, 'message' => 'Solo el departamento de RRHH puede elaborar contratos.'], 403);
            }

            $ingreso = IngresoPersonal::findOrFail($ingresoId);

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
        $dui = $isss = $afp = null;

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
        $tipo = DB::connection('rrhh')->table('tipos_contrato')->where('id', $tipoContratoId)->first();
        $esDefinitivo = $tipo && !$tipo->es_periodo_prueba && $tipo->duracion_dias === null
            && !str_starts_with((string) ($tipo->codigo ?? ''), 'TEMP');
        if (!$esDefinitivo) return null;

        $prueba = DB::connection('rrhh')->table('periodos_prueba')->where('empleado_id', $empleadoId)
            ->orderByDesc('fecha_inicio')->orderByDesc('id')->first(['estado']);
        if (!$prueba || $prueba->estado === 'aprobado') return null;

        return 'El contrato definitivo se genera después de aprobado el período de prueba y la AP de contratación. '
            . 'Estado actual del período de prueba: ' . str_replace('_', ' ', $prueba->estado) . '.';
    }
}
