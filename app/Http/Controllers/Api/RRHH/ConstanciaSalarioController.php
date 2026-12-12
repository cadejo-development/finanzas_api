<?php

namespace App\Http\Controllers\Api\RRHH;

use App\Http\Controllers\Controller;
use App\Services\RRHH\PlanillaCalculatorService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Constancias de salario con código QR de verificación.
 *
 * Cada constancia se guarda como una "foto" de los datos al momento de emitirla
 * (JSON privado en S3: constancias/{token}.json), con vigencia de 30 días.
 * El QR lleva a una página pública del portal que consulta esa foto mientras
 * esté vigente; vencida, solo informa que ya no está disponible.
 */
class ConstanciaSalarioController extends Controller
{
    private const VIGENCIA_DIAS = 30;
    private const DIRECCION     = 'Col. San Benito, Calle La Reforma #222, San Salvador';
    private const RRHH_SYSTEM   = 5;

    public function __construct(private PlanillaCalculatorService $calc) {}

    /** POST /rrhh/constancias  { empleado_id, dirigido_a? } */
    public function emitir(Request $request): JsonResponse
    {
        $v = $request->validate([
            'empleado_id' => 'required|integer',
            'dirigido_a'  => 'nullable|string|max:120',
            'ocultar_salario' => 'nullable|boolean',
        ]);
        $oculto = (bool) ($v['ocultar_salario'] ?? false);

        $e = DB::connection('pgsql')->table('empleados as e')
            ->leftJoin('cargos as c', 'c.id', '=', 'e.cargo_id')
            ->where('e.id', $v['empleado_id'])
            ->first(['e.id', 'e.codigo', 'e.nombres', 'e.apellidos', 'e.fecha_ingreso', 'e.salario_base',
                     'e.es_pensionado', 'e.activo', 'c.nombre as cargo']);
        abort_if(!$e, 404, 'Empleado no encontrado.');
        abort_if(!$e->activo, 422, 'El empleado no está activo; no se puede emitir constancia de salario.');

        // Contrato vigente: sin fecha fin = permanente
        $contrato = DB::connection('rrhh')->table('contratos_empleado')
            ->where('empleado_id', $e->id)->where('estado', 'activo')
            ->orderByDesc('fecha_inicio')->first(['fecha_fin']);
        $modalidad = ($contrato && $contrato->fecha_fin)
            ? 'Temporal hasta el ' . Carbon::parse($contrato->fecha_fin)->format('d/m/Y')
            : 'Permanente';

        // AFP / IPSFA
        $afp = strtoupper((string) DB::connection('rrhh')->table('expediente_documentos')
            ->where('empleado_id', $e->id)->where('tipo', 'afp')->value('entidad_emisora'));
        $ipsfa = str_contains($afp, 'IPSFA');

        // Deducciones mensuales con la misma lógica de la planilla (quincena completa × 2)
        $salario = round((float) $e->salario_base, 2);
        $q = $this->calc->calcularPlanillaEmpleado($salario, 15, 15, [], [], (bool) $e->es_pensionado, 0.0, $ipsfa);
        $isss  = round(2 * (float) ($q['isss_empleado'] ?? 0), 2);
        $afpM  = round(2 * (float) ($q['afp_empleado'] ?? 0), 2);
        $renta = round(2 * (float) ($q['renta'] ?? 0), 2);

        // Honorarios: último mes con planilla de servicios profesionales (máximo 3 meses atrás)
        $honorarios = 0.0;
        $sp = DB::connection('rrhh')->table('planilla_sp_lineas as l')
            ->join('planillas_sp as p', 'p.id', '=', 'l.planilla_sp_id')
            ->where('l.empleado_id', $e->id)
            ->whereRaw('make_date(p.anio, p.mes, 1) >= ?', [now()->subMonths(3)->startOfMonth()->toDateString()])
            ->groupBy('p.anio', 'p.mes')
            ->orderByDesc('p.anio')->orderByDesc('p.mes')
            ->selectRaw('p.anio, p.mes, SUM(l.monto_honorario) AS total')
            ->first();
        if ($sp) $honorarios = round((float) $sp->total, 2);
        $isrHon = round($honorarios * 0.10, 2);

        // Préstamos y órdenes de descuento activas (cuota mensual)
        $hoy = now()->toDateString();
        $prestamos = round((float) DB::connection('pgsql')->table('ordenes_descuento as od')
            ->join('estados_orden_descuento as es', 'es.id', '=', 'od.estado_id')
            ->where('od.empleado_id', $e->id)->where('es.nombre', 'Activa')
            ->where('od.fecha_inicio', '<=', $hoy)
            ->where(fn($w) => $w->whereNull('od.fecha_fin')->orWhere('od.fecha_fin', '>=', $hoy))
            ->sum(DB::raw('COALESCE(od.monto_q1,0) + COALESCE(od.monto_q2,0)')), 2);

        $ingresos    = round($salario + $honorarios, 2);
        $deducciones = round($isss + $afpM + $renta + $isrHon + $prestamos, 2);

        $emitida = now()->setTimezone('America/El_Salvador');
        $token   = Str::random(40);

        $datos = [
            'token'       => $token,
            'version'     => 1,
            'emitida'     => $emitida->toIso8601String(),
            'vence'       => $emitida->copy()->addDays(self::VIGENCIA_DIAS)->endOfDay()->toIso8601String(),
            'emitida_por' => $request->user()?->id,
            'dirigido_a'  => trim($v['dirigido_a'] ?? '') ?: 'A QUIEN INTERESE',
            // Constancia laboral sin salario: no se guardan ni se muestran montos
            'ocultar_salario' => $oculto,
            'empleado'    => [
                'id'            => $e->id,
                'codigo'        => $e->codigo,
                'nombre'        => mb_strtoupper(trim($e->nombres . ' ' . $e->apellidos), 'UTF-8'),
                'cargo'         => $e->cargo ? mb_strtoupper($e->cargo, 'UTF-8') : null,
                'fecha_ingreso' => $e->fecha_ingreso,
                'modalidad'     => $modalidad,
            ],
            'montos' => [
                'salario'       => $salario,
                'honorarios'    => $honorarios,
                'ingresos'      => $ingresos,
                'isss'          => $isss,
                'afp'           => $afpM,
                'afp_nombre'    => $ipsfa ? 'IPSFA' : 'AFP',
                'renta'         => $renta,
                'isr_honorarios'=> $isrHon,
                'prestamos'     => $prestamos,
                'deducciones'   => $deducciones,
                'liquido'       => round($ingresos - $deducciones, 2),
            ],
            'firmante' => $this->firmante(),
        ];

        if ($oculto) $datos['montos'] = null;

        Storage::disk('s3')->put("constancias/{$token}.json", json_encode($datos, JSON_UNESCAPED_UNICODE), 'private');

        return response()->json(['success' => true, 'data' => $datos], 201);
    }

    /** POST /rrhh/constancias/{token}/pdf  { qr: dataURL png, url } */
    public function pdf(Request $request, string $token)
    {
        $v = $request->validate([
            'qr'  => ['required', 'string', 'max:200000', 'regex:/^data:image\/png;base64,[A-Za-z0-9+\/=]+$/'],
            'url' => ['required', 'url', 'starts_with:https://', 'max:300'],
        ]);
        abort_unless(str_ends_with($v['url'], $token), 422, 'La URL de verificación no corresponde a la constancia.');

        $datos = $this->leer($token);
        abort_if(!$datos, 404, 'Constancia no encontrada.');

        $logoB64 = null;
        try {
            $logo = @file_get_contents('https://cadejo-storage.s3.us-east-2.amazonaws.com/public/logo2.png');
            if ($logo) $logoB64 = 'data:image/png;base64,' . base64_encode($logo);
        } catch (\Throwable) {}

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('rrhh.constancia_salario', [
            'd'       => $datos,
            'qr'      => $v['qr'],
            'url'     => $v['url'],
            'logoB64' => $logoB64,
            'fechaLetras' => $this->fechaEnLetras(Carbon::parse($datos['emitida'])),
        ])->setPaper('letter', 'portrait');

        return $pdf->download('constancia_salario_' . $datos['empleado']['codigo'] . '_' . Carbon::parse($datos['emitida'])->format('Ymd') . '.pdf');
    }

    /** GET /public/constancias/{token} — verificación pública (QR) */
    public function verificar(string $token): JsonResponse
    {
        if (!preg_match('/^[A-Za-z0-9]{40}$/', $token)) {
            return response()->json(['success' => false, 'estado' => 'no_encontrada'], 404);
        }
        $d = $this->leer($token);
        if (!$d) return response()->json(['success' => false, 'estado' => 'no_encontrada'], 404);

        $vence = Carbon::parse($d['vence']);
        if (now()->greaterThan($vence)) {
            return response()->json(['success' => true, 'estado' => 'vencida', 'data' => [
                'emitida' => $d['emitida'], 'vence' => $d['vence'],
            ]]);
        }

        return response()->json(['success' => true, 'estado' => 'vigente', 'data' => [
            'emitida'  => $d['emitida'],
            'vence'    => $d['vence'],
            'empleado' => [
                'nombre'        => $d['empleado']['nombre'],
                'cargo'         => $d['empleado']['cargo'],
                'fecha_ingreso' => $d['empleado']['fecha_ingreso'],
                'modalidad'     => $d['empleado']['modalidad'],
            ],
            'ocultar_salario' => (bool) ($d['ocultar_salario'] ?? false),
            'montos'   => empty($d['montos']) ? null : [
                'ingresos'    => $d['montos']['ingresos'],
                'deducciones' => $d['montos']['deducciones'],
                'liquido'     => $d['montos']['liquido'],
            ],
            'firmante' => $d['firmante'],
        ]]);
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    private function leer(string $token): ?array
    {
        if (!preg_match('/^[A-Za-z0-9]{40}$/', $token)) return null;
        $path = "constancias/{$token}.json";
        try {
            if (!Storage::disk('s3')->exists($path)) return null;
            return json_decode(Storage::disk('s3')->get($path), true) ?: null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Usuario con rol tecnico_planillas → nombre, cargo y correo. */
    private function firmante(): array
    {
        $user = \App\Models\User::whereHas('roles', fn($q) => $q
                ->where('roles.codigo', 'tecnico_planillas')->where('roles.system_id', self::RRHH_SYSTEM))
            ->orderBy('id')->first();
        if (!$user) return ['nombre' => 'Recursos Humanos', 'cargo' => 'Cadejo Brewing Company', 'correo' => null, 'direccion' => self::DIRECCION];

        $emp = DB::connection('pgsql')->table('empleados as e')
            ->leftJoin('cargos as c', 'c.id', '=', 'e.cargo_id')
            ->where('e.user_id', $user->id)
            ->first(['e.nombres', 'e.apellidos', 'c.nombre as cargo']);

        return [
            'nombre'    => $emp ? trim($emp->nombres . ' ' . $emp->apellidos) : $user->name,
            'cargo'     => $emp?->cargo ?: 'Técnico de Planillas',
            'correo'    => $user->email,
            'direccion' => self::DIRECCION,
        ];
    }

    /** "a los nueve días del mes de noviembre de 2026" */
    private function fechaEnLetras(Carbon $f): string
    {
        $dias = ['', 'un', 'dos', 'tres', 'cuatro', 'cinco', 'seis', 'siete', 'ocho', 'nueve', 'diez', 'once', 'doce',
                 'trece', 'catorce', 'quince', 'dieciséis', 'diecisiete', 'dieciocho', 'diecinueve', 'veinte',
                 'veintiún', 'veintidós', 'veintitrés', 'veinticuatro', 'veinticinco', 'veintiséis', 'veintisiete',
                 'veintiocho', 'veintinueve', 'treinta', 'treinta y un'];
        $meses = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre',
                  'octubre', 'noviembre', 'diciembre'];
        $d = $f->day;
        return 'a ' . ($d === 1 ? 'el primer día' : 'los ' . $dias[$d] . ' días') . ' del mes de ' . $meses[$f->month] . ' de ' . $f->year;
    }
}
