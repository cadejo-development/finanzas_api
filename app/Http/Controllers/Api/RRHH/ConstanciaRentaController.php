<?php

namespace App\Http\Controllers\Api\RRHH;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Constancia anual de retenciones de Impuesto sobre la Renta (1 de enero al 31 de diciembre).
 *
 * Suma lo registrado en el portal para el año: planillas quincenales de salarios, planilla de
 * aguinaldo (exento hasta el monto de exención; el excedente es gravado) y planillas de
 * servicios profesionales (sin dependencia, 10%). Si el año aún no termina o alguna planilla
 * está en borrador, el documento sale marcado como PRELIMINAR.
 */
class ConstanciaRentaController extends Controller
{
    private const RRHH_SYSTEM = 5;
    private const EMPRESA     = 'CADEJO BREWING COMPANY, S.A. DE C.V.';
    private const NIT_EMPRESA = '0614-120411-105-1';
    private const DIRECCION   = 'Col. San Benito, Calle La Reforma #222, San Salvador';

    /** GET /rrhh/constancias/renta?anio=2026&empleado_id=123  (sin empleado_id: todos, un PDF de varias páginas) */
    public function pdf(Request $request)
    {
        $v = $request->validate([
            'anio'        => 'required|integer|min:2020|max:2099',
            'empleado_id' => 'nullable|integer',
            'fecha'       => 'nullable|date',
        ]);
        $anio = (int) $v['anio'];
        $datos = $this->calcular($anio, isset($v['empleado_id']) ? (int) $v['empleado_id'] : null);
        abort_if(empty($datos), 404, 'No hay datos de planilla para ese año.');

        $logoB64 = null;
        try {
            $logo = @file_get_contents('https://cadejo-storage.s3.us-east-2.amazonaws.com/public/logo2.png');
            if ($logo) $logoB64 = 'data:image/png;base64,' . base64_encode($logo);
        } catch (\Throwable) {}

        $fecha = isset($v['fecha']) ? Carbon::parse($v['fecha']) : now();
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('rrhh.constancia_renta', [
            'anio'       => $anio,
            'constancias'=> $datos,
            'empresa'    => self::EMPRESA,
            'nitEmpresa' => self::NIT_EMPRESA,
            'direccion'  => self::DIRECCION,
            'firmante'   => $this->firmante(),
            'fechaTexto' => 'San Salvador, ' . $this->fechaEnLetras($fecha) . '.',
            'logoB64'    => $logoB64,
        ])->setPaper('letter');

        $nombre = count($datos) === 1 ? "constancia_renta_{$anio}_{$datos[0]['codigo']}.pdf" : "constancias_renta_{$anio}.pdf";
        return $pdf->download($nombre);
    }

    /** Totales anuales por empleado. */
    private function calcular(int $anio, ?int $empleadoId): array
    {
        $rr = DB::connection('rrhh');

        // Planillas quincenales de salarios
        $sal = $rr->table('planilla_lineas as l')->join('planillas as p', 'p.id', '=', 'l.planilla_id')
            ->where('p.anio', $anio)->where('l.estado', 'activo')
            ->where(fn($q) => $q->where('p.tipo_planilla', 'salarios')->orWhereNull('p.tipo_planilla'))
            ->when($empleadoId, fn($q) => $q->where('l.empleado_id', $empleadoId))
            ->groupBy('l.empleado_id')
            ->selectRaw("l.empleado_id,
                SUM(COALESCE(l.salario_proporcional,0) + COALESCE(l.salario_asueto,0) + COALESCE(l.monto_horas_extras,0)
                    + COALESCE(l.monto_nocturnidades,0)) AS sueldos,
                SUM(COALESCE(l.bonificaciones,0)) AS bonificaciones,
                SUM(COALESCE(l.comisiones,0))     AS comisiones,
                SUM(COALESCE(l.vacaciones,0))     AS vacaciones,
                SUM(COALESCE(l.otros_ingresos,0)) AS otros_no_gravados,
                SUM(COALESCE(l.isss_empleado,0))  AS isss,
                SUM(COALESCE(l.afp_empleado,0))   AS afp,
                SUM(COALESCE(l.renta,0))          AS renta,
                COUNT(DISTINCT p.mes)             AS meses,
                SUM(CASE WHEN p.estado = 'borrador' THEN 1 ELSE 0 END) AS borradores")
            ->get()->keyBy('empleado_id');

        // Aguinaldo
        $agu = $rr->table('planilla_aguinaldo_lineas as l')->join('planilla_aguinaldo as p', 'p.id', '=', 'l.planilla_aguinaldo_id')
            ->where('p.anio', $anio)->where('l.estado', 'activo')
            ->when($empleadoId, fn($q) => $q->where('l.empleado_id', $empleadoId))
            ->get(['l.empleado_id', 'l.aguinaldo_bruto', 'l.isr_aguinaldo', 'p.exencion_isr', 'p.estado'])
            ->keyBy('empleado_id');

        // Servicios profesionales (sin dependencia laboral)
        $sp = $rr->table('planilla_sp_lineas as l')->join('planillas_sp as p', 'p.id', '=', 'l.planilla_sp_id')
            ->where('p.anio', $anio)
            ->when($empleadoId, fn($q) => $q->where('l.empleado_id', $empleadoId))
            ->groupBy('l.empleado_id')
            ->selectRaw('l.empleado_id, SUM(COALESCE(l.total_ingresos, l.monto_honorario, 0)) AS honorarios, SUM(COALESCE(l.retencion_isr,0)) AS isr')
            ->get()->keyBy('empleado_id');

        $ids = collect($sal->keys())->merge($agu->keys())->merge($sp->keys())->unique()->values()->all();
        if (!$ids) return [];

        $emps = DB::connection('pgsql')->table('empleados')->whereIn('id', $ids)
            ->get(['id', 'codigo', 'nombres', 'apellidos'])->keyBy('id');
        $docs = $rr->table('expediente_documentos')->whereIn('empleado_id', $ids)->whereIn('tipo', ['nit', 'dui'])
            ->get(['empleado_id', 'tipo', 'numero'])->groupBy('empleado_id');

        $anioCerrado = now()->year > $anio;
        $out = [];
        foreach ($ids as $id) {
            $e = $emps[$id] ?? null;
            if (!$e) continue;
            $s = $sal[$id] ?? null;
            $a = $agu[$id] ?? null;
            $h = $sp[$id] ?? null;

            $sueldos    = round((float) ($s->sueldos ?? 0), 2);
            $vacaciones = round((float) ($s->vacaciones ?? 0), 2);
            $bonif      = round((float) ($s->bonificaciones ?? 0), 2);
            $comis      = round((float) ($s->comisiones ?? 0), 2);
            $devengado  = round($sueldos + $vacaciones + $bonif + $comis, 2);

            $aguBruto   = round((float) ($a->aguinaldo_bruto ?? 0), 2);
            $exencion   = (float) ($a->exencion_isr ?? 1500);
            $aguExento  = round(min($aguBruto, $exencion), 2);
            $aguGravado = round(max(0, $aguBruto - $exencion), 2);

            $afp   = round((float) ($s->afp ?? 0), 2);
            $isss  = round((float) ($s->isss ?? 0), 2);
            $subtotal     = round($devengado + $aguGravado, 2);
            $gravado      = round($subtotal - $afp, 2);
            $sujeto       = round($gravado - $isss, 2);
            $otrosNoGrav  = round((float) ($s->otros_no_gravados ?? 0), 2);
            $noGravados   = round($aguExento + $otrosNoGrav, 2);

            $rentaDep  = round((float) ($s->renta ?? 0) + (float) ($a->isr_aguinaldo ?? 0), 2);
            $honor     = round((float) ($h->honorarios ?? 0), 2);
            $rentaSin  = round((float) ($h->isr ?? 0), 2);

            $docsE = collect($docs[$id] ?? []);
            $nit = $docsE->firstWhere('tipo', 'nit')->numero ?? $docsE->firstWhere('tipo', 'dui')->numero ?? '';

            $out[] = [
                'codigo' => $e->codigo, 'nombre' => mb_strtoupper(trim($e->apellidos . ' ' . $e->nombres)), 'nit' => $nit,
                'sueldos' => $sueldos, 'vacaciones' => $vacaciones, 'bonificaciones' => $bonif, 'comisiones' => $comis,
                'devengado' => $devengado, 'subtotal_gravado' => $subtotal,
                'aguinaldo_gravado' => $aguGravado, 'aguinaldo_exento' => $aguExento,
                'afp' => $afp, 'isss' => $isss, 'gravado' => $gravado, 'sujeto' => $sujeto,
                'honorarios' => $honor, 'otros_no_gravados' => $otrosNoGrav, 'no_gravados' => $noGravados,
                'renta_dependencia' => $rentaDep, 'renta_sin_dependencia' => $rentaSin,
                'total_retenciones' => round($rentaDep + $rentaSin, 2),
                'meses' => (int) ($s->meses ?? 0),
                'preliminar' => !$anioCerrado || (int) ($s->borradores ?? 0) > 0 || (($a->estado ?? 'cerrada') !== 'cerrada'),
            ];
        }
        usort($out, fn($x, $y) => strcmp($x['nombre'], $y['nombre']));
        return $out;
    }

    private function firmante(): array
    {
        $user = \App\Models\User::whereHas('roles', fn($q) => $q
                ->where('roles.codigo', 'tecnico_planillas')->where('roles.system_id', self::RRHH_SYSTEM))
            ->orderBy('id')->first();
        if (!$user) return ['nombre' => 'Recursos Humanos', 'cargo' => self::EMPRESA];
        $emp = DB::connection('pgsql')->table('empleados as e')->leftJoin('cargos as c', 'c.id', '=', 'e.cargo_id')
            ->where('e.user_id', $user->id)->first(['e.nombres', 'e.apellidos', 'c.nombre as cargo']);
        return [
            'nombre' => $emp ? trim($emp->nombres . ' ' . $emp->apellidos) : $user->name,
            'cargo'  => $emp?->cargo ?: 'Técnico de Planillas',
        ];
    }

    private function fechaCorta(Carbon $f): string
    {
        $m = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
        return $f->day . ' de ' . $m[$f->month] . ' de ' . $f->year;
    }

    private function fechaEnLetras(Carbon $f): string
    {
        $dias = ['', 'uno', 'dos', 'tres', 'cuatro', 'cinco', 'seis', 'siete', 'ocho', 'nueve', 'diez', 'once', 'doce',
                 'trece', 'catorce', 'quince', 'dieciséis', 'diecisiete', 'dieciocho', 'diecinueve', 'veinte',
                 'veintiuno', 'veintidós', 'veintitrés', 'veinticuatro', 'veinticinco', 'veintiséis', 'veintisiete',
                 'veintiocho', 'veintinueve', 'treinta', 'treinta y uno'];
        $meses = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre',
                  'octubre', 'noviembre', 'diciembre'];
        $anios = [2026 => 'dos mil veintiséis', 2027 => 'dos mil veintisiete', 2028 => 'dos mil veintiocho',
                  2029 => 'dos mil veintinueve', 2030 => 'dos mil treinta'];
        return 'el ' . $dias[$f->day] . ' de ' . $meses[$f->month] . ' de ' . ($anios[$f->year] ?? $f->year);
    }
}
