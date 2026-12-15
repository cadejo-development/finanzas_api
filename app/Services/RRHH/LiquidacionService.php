<?php

namespace App\Services\RRHH;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Propuesta de liquidación al retiro (El Salvador). RRHH revisa y puede ajustar cada monto.
 *
 *  - Indemnización por despido sin causa (Art. 58 CT): 30 días de salario por año de servicio,
 *    proporcional por fracción; salario tope 4 salarios mínimos; mínimo 15 días de salario.
 *  - Prestación por renuncia voluntaria (Ley de 2013): 15 días de salario por año, proporcional
 *    por fracción; salario tope 2 salarios mínimos; requiere 2 años de servicio.
 *  - Vacación proporcional (Art. 177 y 187 CT): 15 días + 30% de recargo, proporcional al tiempo
 *    desde el último aniversario.
 *  - Aguinaldo proporcional (Art. 196-202 CT): 15, 19 o 21 días según antigüedad, proporcional
 *    al tiempo desde el 12 de diciembre anterior.
 *  - Propinas pendientes: las de las quincenas de venta en que laboró y que se pagan después
 *    de su retiro (la venta de la quincena N se paga en la N+1). Van en el cheque del finiquito.
 */
class LiquidacionService
{
    public function __construct(private PlanillaCalculatorService $calc) {}

    public function calcular(int $empleadoId, string $tipo, string $fechaEfectiva): array
    {
        $e = DB::connection('pgsql')->table('empleados')->where('id', $empleadoId)
            ->first(['id', 'fecha_ingreso', 'salario_base']);
        abort_if(!$e, 404, 'Empleado no encontrado.');
        abort_if(!$e->fecha_ingreso, 422, 'El empleado no tiene fecha de ingreso.');

        $cfg     = $this->calc->getConfig();
        $sm      = (float) ($cfg['salario_minimo'] ?? 408.80);
        $salario = round((float) $e->salario_base, 2);
        $diario  = $salario / 30;

        $ingreso = Carbon::parse($e->fecha_ingreso)->startOfDay();
        $fin     = Carbon::parse($fechaEfectiva)->startOfDay();
        $diasServicio = (int) round($ingreso->diffInDays($fin)) + 1;
        $anios        = $diasServicio / 365;

        // ── Indemnización / prestación por renuncia ────────────────────────
        if ($tipo === 'renuncia') {
            $base     = min($salario, 2 * $sm);
            $aplica   = $anios >= 2;
            $indem    = $aplica ? round($base / 30 * 15 * $anios, 2) : 0.0;
            $regla    = 'Prestación por renuncia voluntaria: 15 días por año (tope 2 salarios mínimos; requiere 2 años).';
        } elseif ($tipo === 'abandono') {
            $base     = min($salario, 4 * $sm);
            $aplica   = false;
            $indem    = 0.0;
            $regla    = 'Abandono laboral: sin indemnización (Art. 50 causal 12.ª CT) ni prestación por renuncia voluntaria (D.L. 592 exige renuncia formal con preaviso). Los días trabajados se pagan como salario devengado.';
        } else {
            $base     = min($salario, 4 * $sm);
            $aplica   = true;
            $indem    = round(max($base / 30 * 30 * $anios, $base / 30 * 15), 2);
            $regla    = 'Indemnización por despido sin causa: 30 días por año (tope 4 salarios mínimos; mínimo 15 días).';
        }

        // ── Vacación proporcional ─────────────────────────────────────────
        $aniv = $ingreso->copy()->year($fin->year);
        if ($aniv->greaterThan($fin)) $aniv->subYear();
        if ($aniv->lessThan($ingreso)) $aniv = $ingreso->copy();
        $diasVac = (int) round($aniv->diffInDays($fin)) + 1;
        $vacacion = round($diario * 15 * 1.30 * min($diasVac, 365) / 365, 2);

        // ── Aguinaldo proporcional ────────────────────────────────────────
        $corte = Carbon::create($fin->year, 12, 12);
        if ($corte->greaterThan($fin)) $corte->subYear();
        $desde = $corte->copy()->addDay();
        if ($desde->lessThan($ingreso)) $desde = $ingreso->copy();
        $diasAgui  = max(0, (int) round($desde->diffInDays($fin)) + 1);
        $diasLey   = $anios >= 10 ? 21 : ($anios >= 3 ? 19 : 15);
        $aguinaldo = round($diario * $diasLey * min($diasAgui, 365) / 365, 2);

        // Abandono en periodo de prueba: estaba por honorarios (sin ISSS ni AFP ni prestaciones).
        // Los días trabajados se pagan en la planilla de honorarios con la retención del 10%.
        $esHonorarios = DB::connection('pgsql')->table('empleado_tipo_planilla as etp')
            ->join('tipo_planilla as tp', 'tp.id', '=', 'etp.tipo_planilla_id')
            ->where('etp.empleado_id', $empleadoId)->where('tp.slug', 'honorarios')
            ->where(fn ($q) => $q->whereNull('etp.fecha_inicio')->orWhere('etp.fecha_inicio', '<=', $fin->toDateString()))
            ->where(fn ($q) => $q->whereNull('etp.fecha_fin')->orWhere('etp.fecha_fin', '>=', $fin->toDateString()))
            ->exists();
        // Período de prueba vigente a la fecha de salida
        $enPrueba = DB::connection('rrhh')->table('periodos_prueba')->where('empleado_id', $empleadoId)
            ->where('estado', 'en_prueba')
            ->where(fn ($q) => $q->whereNull('fecha_fin_estimada')->orWhere('fecha_fin_estimada', '>=', $fin->toDateString()))
            ->exists();
        if ($esHonorarios || $enPrueba) {
            // Por honorarios o en período de prueba no hay proporcionales de nada: solo los días laborados
            $aplica = false;
            $indem = 0.0;
            $vacacion = 0.0;
            $aguinaldo = 0.0;
            $regla = 'Por honorarios o en período de prueba: no hay indemnización ni vacación o aguinaldo proporcional. Solo se pagan los días laborados en su planilla (honorarios con retención del 10%).';
        }

        $prop = $this->propinasPendientes($empleadoId, $fin);

        return [
            'es_honorarios'        => $esHonorarios,
            'propinas'             => $prop['total'],
            'aplica_indemnizacion' => $aplica,
            'indemnizacion'        => $indem,
            'vacacion'             => $vacacion,
            'aguinaldo'            => $aguinaldo,
            'detalle' => [
                'salario'          => $salario,
                'salario_minimo'   => $sm,
                'salario_base_indemnizacion' => round($base, 2),
                'fecha_ingreso'    => $ingreso->toDateString(),
                'fecha_efectiva'   => $fin->toDateString(),
                'dias_servicio'    => $diasServicio,
                'anios_servicio'   => round($anios, 4),
                'regla_indemnizacion' => $regla,
                'vacacion_desde'   => $aniv->toDateString(),
                'vacacion_dias'    => $diasVac,
                'aguinaldo_desde'  => $desde->toDateString(),
                'aguinaldo_dias'   => $diasAgui,
                'aguinaldo_dias_ley' => $diasLey,
                // Aguinaldo exento de renta hasta $1,500; el excedente paga renta (no ISSS ni AFP)
                'aguinaldo_tope_exento' => 1500.00,
                'aguinaldo_excedente_renta' => round(max(0, $aguinaldo - 1500), 2),
                'propinas_quincenas'        => $prop['quincenas'],
                'propinas_por_calcular'     => $prop['por_calcular'],
            ],
        ];
    }

    /** Fin de la quincena siguiente a (anio, mes, q): día en que se paga la propina de esa venta. */
    private function finPago(int $anio, int $mes, int $q): Carbon
    {
        return $q === 1
            ? Carbon::create($anio, $mes, 1)->endOfMonth()->startOfDay()
            : Carbon::create($anio, $mes, 1)->addMonthNoOverflow()->day(15)->startOfDay();
    }

    /**
     * Propinas calculadas a su nombre cuyo pago (quincena siguiente a la venta) cae después del retiro.
     * Si la quincena de venta del retiro aún no está calculada, la indica en por_calcular.
     */
    public function propinasPendientes(int $empleadoId, Carbon $fin): array
    {
        $filas = DB::connection('rrhh')->table('propina_detalles as d')
            ->join('propina_periodos as p', 'p.id', '=', 'd.periodo_id')
            ->where('d.empleado_id', $empleadoId)->where('d.incluido', true)
            ->groupBy('p.anio', 'p.mes', 'p.quincena')
            ->selectRaw('p.anio, p.mes, p.quincena, SUM(COALESCE(d.total_propina,0)) AS total')
            ->get();

        $quincenas = []; $total = 0.0;
        foreach ($filas as $r) {
            if ($this->finPago((int) $r->anio, (int) $r->mes, (int) $r->quincena)->lessThanOrEqualTo($fin)) continue; // ya cobrada
            if ((float) $r->total <= 0) continue;
            $quincenas[] = ['anio' => (int) $r->anio, 'mes' => (int) $r->mes, 'quincena' => (int) $r->quincena, 'monto' => round((float) $r->total, 2)];
            $total += (float) $r->total;
        }

        $qSalida = $fin->day <= 15 ? 1 : 2;
        $calculada = DB::connection('rrhh')->table('propina_periodos')
            ->where('anio', $fin->year)->where('mes', $fin->month)->where('quincena', $qSalida)->exists();

        return [
            'total'        => round($total, 2),
            'quincenas'    => $quincenas,
            'por_calcular' => $calculada ? null : ['anio' => $fin->year, 'mes' => $fin->month, 'quincena' => $qSalida],
        ];
    }
}
