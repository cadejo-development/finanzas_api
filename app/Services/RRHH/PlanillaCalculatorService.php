<?php

namespace App\Services\RRHH;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Servicio de cálculo de planillas quincenales.
 * Aplica las tasas laborales de El Salvador (2024/2025):
 *   AFP empleado  7.25%   (tope quincenal configurable)
 *   AFP patronal  8.75%   (mismo tope)
 *   ISSS empleado 3.0%    (tope quincenal configurable, max $30/mes compartido entre Q1+Q2)
 *   ISSS patronal 7.5%    (mismo tope)
 *   INCAF      1.0%    (sin tope, solo patronal)
 *   Renta (ISR)   tabla quincenal vigente en DB
 *
 * Convención de días: El Salvador usa el estándar de 30 días/mes.
 * Cada quincena = 15 días, independiente de los días calendario del mes.
 */
class PlanillaCalculatorService
{
    /** Días estándar por quincena (30-day month standard, El Salvador). */
    public const DIAS_QUINCENA = 15;

    public const  ISSS_MAX_MES  = 30.00; // máximo descuento ISSS empleado por mes (Art. 29 Ley ISSS)
    private const INCAF_MAX_PAT = 5.00;  // máximo aporte INCAF patronal por quincena ($10/mes → $5/quinc)

    // Caché estático a nivel de request (sin depender del driver de caché de Laravel)
    private static array $configCache = [];
    private static array $rentaCache  = [];

    // ─── Configuración ───────────────────────────────────────────────────────

    /**
     * Retorna el mapa clave→valor de planilla_config (cacheado por request).
     */
    public function getConfig(): array
    {
        if (empty(self::$configCache)) {
            $rows = DB::connection('rrhh')
                ->table('planilla_config')
                ->get(['clave', 'valor']);

            foreach ($rows as $row) {
                self::$configCache[$row->clave] = (float) $row->valor;
            }
        }
        return self::$configCache;
    }

    /**
     * Retorna los tramos de renta activos, ordenados por desde (cacheado por request).
     */
    public function getTablaRenta(): array
    {
        if (empty(self::$rentaCache)) {
            self::$rentaCache = DB::connection('rrhh')
                ->table('planilla_tabla_renta')
                ->where('activo', true)
                ->orderBy('desde')
                ->get()
                ->map(fn($r) => (array) $r)
                ->all();
        }
        return self::$rentaCache;
    }

    /**
     * Limpia la caché estática (llamar tras guardar cambios en mantenimiento).
     */
    public function clearCache(): void
    {
        self::$configCache = [];
        self::$rentaCache  = [];
    }

    // ─── Rango de quincena (centralizado) ────────────────────────────────────

    /**
     * Rango de fechas de una quincena.
     * Q1 = días 1–15, Q2 = días 16–fin de mes (para lookup de eventos).
     * Para cálculo salarial usar siempre DIAS_QUINCENA = 15.
     */
    public function rangoQuincena(int $anio, int $mes, int $q): array
    {
        if ($q === 1) {
            $desde = Carbon::create($anio, $mes, 1);
            $hasta = Carbon::create($anio, $mes, 15);
        } else {
            $desde = Carbon::create($anio, $mes, 16);
            $hasta = Carbon::create($anio, $mes)->endOfMonth()->startOfDay();
        }
        return [$desde, $hasta];
    }

    /**
     * Quincena anterior a la dada.
     */
    public function quincenaAnterior(int $anio, int $mes, int $q): array
    {
        if ($q === 2) {
            return [$anio, $mes, 1];
        }
        $fecha = Carbon::create($anio, $mes, 1)->subMonth();
        return [$fecha->year, $fecha->month, 2];
    }

    // ─── Cálculos por empleado ───────────────────────────────────────────────

    /**
     * Redondear al centavo más cercano igual que Excel ROUND().
     * floor(x*100+0.5)/100 evita el quirk de PHP round() que trata valores
     * como 17.884999...998 (< 17.885) como si fueran exactamente 17.885 y
     * los redondea hacia arriba. Este método usa el valor IEEE 754 real.
     */
    private function cc(float $value): float
    {
        return floor($value * 100 + 0.5) / 100;
    }

    /**
     * Salario proporcional según días laborados.
     */
    public function calcularSalarioProporcional(
        float $salario,
        float $diasLaborados,
        int   $diasQuincena
    ): float {
        if ($diasQuincena <= 0) return 0.0;
        return $this->cc($salario * ($diasLaborados / $diasQuincena));
    }

    /**
     * AFP descuento empleado.
     */
    public function calcularAFPEmpleado(float $salario): float
    {
        $cfg  = $this->getConfig();
        $tope = $cfg['afp_tope_quincenal'] ?? 3814.59;
        $pct  = ($cfg['afp_empleado_porcentaje'] ?? 7.25) / 100;
        return $this->cc(min($salario, $tope) * $pct);
    }

    /**
     * AFP aporte patronal.
     */
    public function calcularAFPPatronal(float $salario): float
    {
        $cfg  = $this->getConfig();
        $tope = $cfg['afp_tope_quincenal'] ?? 3814.59;
        $pct  = ($cfg['afp_patronal_porcentaje'] ?? 8.75) / 100;
        return $this->cc(min($salario, $tope) * $pct);
    }

    /**
     * IPSFA descuento empleado (sin tope, aplica al salario completo).
     */
    public function calcularIPSFAEmpleado(float $salario): float
    {
        $pct = ($this->getConfig()['ipsfa_empleado_porcentaje'] ?? 6.0) / 100;
        return $this->cc($salario * $pct);
    }

    /**
     * IPSFA aporte patronal (sin tope, aplica al salario completo).
     */
    public function calcularIPSFAPatronal(float $salario): float
    {
        $pct = ($this->getConfig()['ipsfa_patronal_porcentaje'] ?? 6.0) / 100;
        return $this->cc($salario * $pct);
    }

    /**
     * ISSS descuento empleado.
     * El tope es $30/mes (Art. 29 Ley ISSS). Si se pasa $isssQ1 (lo ya cobrado
     * en la primera quincena del mismo mes), el máximo de esta quincena es
     * max(0, $30 - $isssQ1). Sin $isssQ1 (o Q1) se permite hasta $30.
     */
    public function calcularISSSEmpleado(float $salario, float $isssQ1 = 0.0): float
    {
        $cfg      = $this->getConfig();
        $pct      = ($cfg['isss_empleado_porcentaje'] ?? 3.00) / 100;
        // El tope es de cotización mensual ($30), no de base quincenal.
        // Se calcula sobre todos los ingresos del período; el límite mensual
        // se respeta restando lo ya cobrado en Q1.
        $calc     = $this->cc($salario * $pct);
        $maxQuinc = max(0.0, self::ISSS_MAX_MES - $isssQ1);
        return $this->cc(min($calc, $maxQuinc));
    }

    /**
     * ISSS aporte patronal.
     */
    public function calcularISSSPatronal(float $salario): float
    {
        $cfg = $this->getConfig();
        $pct = ($cfg['isss_patronal_porcentaje'] ?? 7.50) / 100;
        return $this->cc($salario * $pct);
    }

    /**
     * INCAF aporte patronal (1%, tope $5 por quincena = $10/mes).
     */
    public function calcularINCAF(float $salario): float
    {
        $cfg  = $this->getConfig();
        $pct  = ($cfg['insaforp_patronal_porcentaje'] ?? 1.00) / 100;
        $calc = $this->cc($salario * $pct);
        return $this->cc(min($calc, self::INCAF_MAX_PAT));
    }

    /**
     * Renta (ISR) para Q2, calculada de forma mensual acumulada.
     * ISR_mes = renta(baseRentaQ1 + baseRentaQ2); ISR_Q2 = max(0, ISR_mes - rentaQ1).
     * Si no hay datos de Q1 (empleado nuevo o Q1 sin renta), cae en cálculo quincenal normal.
     */
    public function calcularRentaQ2(float $baseRentaQ2, float $baseRentaQ1, float $rentaQ1Paid): float
    {
        // Tabla mensual (umbrales ≈ 2× quincenal; mismas tasas; cuota_fija derivada del límite inferior).
        // No aplica epsilon para 10% — RRHH usa ceil simple. Puede ser negativo (crédito Q2).
        $mesBase = $baseRentaQ1 + $baseRentaQ2;
        if ($mesBase <= 550.00) {
            $isrMensual = 0.0;
        } elseif ($mesBase <= 895.24) {
            $rawCents   = ($mesBase - 550.00) * 0.10 * 100;
            $isrMensual = 17.67 + (int) ceil($rawCents) / 100;
        } elseif ($mesBase <= 2038.10) {
            $rawCents   = ($mesBase - 895.24) * 0.20 * 100;
            $isrMensual = 60.00 + (int) ceil($rawCents) / 100;
        } else {
            $rawCents   = ($mesBase - 2038.10) * 0.30 * 100;
            $isrMensual = 288.58 + (int) ceil($rawCents) / 100;
        }
        return $this->cc($isrMensual - $rentaQ1Paid);
    }

    /**
     * Renta (ISR quincenal) sobre base gravable.
     * base_gravable = salario_proporcional - afp_empleado  (Art. 33 Ley ISR)
     */
    public function calcularRenta(float $baseGravable): float
    {
        if ($baseGravable <= 0) return 0.0;

        $tabla = $this->getTablaRenta();

        foreach ($tabla as $tramo) {
            $desde = (float) $tramo['desde'];
            $hasta = isset($tramo['hasta']) && $tramo['hasta'] !== null
                ? (float) $tramo['hasta']
                : PHP_FLOAT_MAX;

            if ($baseGravable >= $desde && $baseGravable <= $hasta) {
                $cuotaFija    = (float) $tramo['cuota_fija'];
                $porcentaje   = (float) $tramo['porcentaje'] / 100;
                $sobreExceso  = (float) $tramo['sobre_exceso_de'];

                // ROUNDUP al producto intermedio replica Excel: ROUNDUP((base-exceso)*pct,2)
                // 0.10_f64 > 0.10 exacto (IEEE 754 redondea arriba), por eso Brilo obtiene
                // 840.0000000001 para base=359 y ceil da 841. 0.20_f64 < 0.20 (redondea abajo),
                // por eso Brilo da 950.0 sin extra $0.01. Epsilon solo para tramo 10%.
                $rawCents  = ($baseGravable - $sobreExceso) * $porcentaje * 100;
                $epsilon   = ($porcentaje > 0 && $porcentaje <= 0.105) ? 1e-9 : 0.0;
                $pctAmount = ceil($rawCents + $epsilon) / 100;
                $renta = $cuotaFija + $pctAmount;
                return $this->cc(max(0, $renta));
            }
        }

        return 0.0;
    }

    /**
     * Cálculo completo de un empleado para la quincena.
     *
     * @param float $salarioMensual    Salario mensual del empleado (empleados.salario_base)
     * @param float $diasLaborados     Días realmente trabajados (máx DIAS_QUINCENA = 15)
     * @param int   $diasQuincena      Siempre 15 (estándar 30 días/mes, El Salvador)
     * @param array $ordenes           Órdenes de descuento activas [{concepto, monto_quincenal, acreedor_nombre}]
     * @param array $bonificaciones    Bonificaciones aprobadas [{id, concepto, monto}]
     * @param bool  $esPensionado      Pensionados no pagan ISSS (empleado ni patronal), sí AFP
     * @param float $extrasGravados    Suma de ingresos gravados adicionales al salario proporcional
     *                                 (asueto + horas extras + nocturnidades + prima vacaciones + otros).
     *                                 AFP, ISSS y Renta se calculan sobre (salarioProp + bonif + extrasGravados).
     * @return array
     */
    public function calcularPlanillaEmpleado(
        float $salarioMensual,
        float $diasLaborados,
        int   $diasQuincena,
        array $ordenes = [],
        array $bonificaciones = [],
        bool  $esPensionado = false,
        float $extrasGravados = 0.0,
        bool   $usaIpsfa = false,
        bool   $sinPension = false,
        float  $isssQ1 = 0.0,
        ?float $baseRentaQ1 = null,
        ?float $rentaQ1Paid = null
    ): array {
        // Quincenal = mensual / 2 (estándar 30 días/mes)
        $salarioBase = $this->cc($salarioMensual / 2);

        // Proporcional
        $salarioProp = $this->calcularSalarioProporcional($salarioBase, $diasLaborados, $diasQuincena);

        // Bonificaciones — se computan primero para incluirlas en la base gravable
        $totalBonif   = 0.0;
        $detalleBonif = [];
        foreach ($bonificaciones as $bonif) {
            $monto = $this->cc((float) ($bonif['monto'] ?? 0));
            if ($monto > 0) {
                $totalBonif   += $monto;
                $detalleBonif[] = [
                    'tipo'     => 'bonificacion',
                    'id'       => $bonif['id'] ?? null,
                    'concepto' => $bonif['concepto'] ?? 'Bonificación',
                    'monto'    => $monto,
                ];
            }
        }
        $totalBonif = $this->cc($totalBonif);

        // Base gravable total = salario proporcional + bonificaciones + extras (HE, noct, asueto, vac…)
        $totalGravado = $this->cc($salarioProp + $totalBonif + $extrasGravados);

        // Deducciones empleado sobre base gravable total — pensionados exentos de ISSS (Art. 7 Ley ISSS)
        if ($sinPension) {
            $afpEmp = 0.0;
        } elseif ($usaIpsfa) {
            $afpEmp = $this->calcularIPSFAEmpleado($totalGravado);
        } else {
            $afpEmp = $this->calcularAFPEmpleado($totalGravado);
        }
        $isssEmp = $esPensionado ? 0.0 : $this->calcularISSSEmpleado($totalGravado, $isssQ1);

        // Renta = sobre (total gravado − AFP − ISSS) — Art. 29 Ley ISR El Salvador
        // No aplicar cc() aquí: la resta de valores 2dp puede quedar ligeramente arriba
        // del decimal exacto en IEEE 754 (ej. 258.60000001) y cc() la redondearía
        // de vuelta a 258.60 como float ≈ 258.5999, perdiendo el bit que necesita
        // la tabla de renta para redondear correctamente el tramo. Excel no aplica
        // ROUND intermedio a esta diferencia, así que tampoco nosotros.
        $baseRenta = $totalGravado - $afpEmp - $isssEmp;
        $renta = ($baseRentaQ1 !== null && $rentaQ1Paid !== null)
            ? $this->calcularRentaQ2($baseRenta, $baseRentaQ1, $rentaQ1Paid)
            : $this->calcularRenta($baseRenta);

        // Órdenes de descuento
        $otrosDesc    = 0.0;
        $detalleOrden = [];
        foreach ($ordenes as $orden) {
            $monto = $this->cc((float) ($orden['monto_quincenal'] ?? 0));
            if ($monto > 0) {
                $otrosDesc += $monto;
                $detalleOrden[] = [
                    'concepto'        => $orden['concepto'] ?? 'Descuento',
                    'acreedor'        => $orden['acreedor_nombre'] ?? null,
                    'monto_quincenal' => $monto,
                ];
            }
        }
        $otrosDesc = $this->cc($otrosDesc);

        $totalDescEmp = $this->cc($afpEmp + $isssEmp + $renta + $otrosDesc);

        // Neto = total gravado − total descuentos
        $salarioNeto = $this->cc($totalGravado - $totalDescEmp);

        // Cargas patronales sobre la misma base gravable — pensionados exentos de ISSS patronal
        if ($sinPension) {
            $afpPat = 0.0;
        } elseif ($usaIpsfa) {
            $afpPat = $this->calcularIPSFAPatronal($totalGravado);
        } else {
            $afpPat = $this->calcularAFPPatronal($totalGravado);
        }
        $isssPat     = $esPensionado ? 0.0 : $this->calcularISSSPatronal($totalGravado);
        $insaforpPat = $this->calcularINCAF($totalGravado);
        $totalPat    = $this->cc($afpPat + $isssPat + $insaforpPat);
        $costoTotal  = $this->cc($totalGravado + $totalPat);

        return [
            'salario_base'             => $this->cc($salarioMensual),
            'dias_quincena'            => $diasQuincena,
            'dias_laborados'           => $this->cc($diasLaborados),
            'salario_proporcional'     => $salarioProp,
            'afp_empleado'             => $afpEmp,
            'isss_empleado'            => $isssEmp,
            'renta'                    => $renta,
            'otros_descuentos'         => $otrosDesc,
            'bonificaciones'           => $totalBonif,
            'total_descuentos_empleado'=> $totalDescEmp,
            'salario_neto'             => $salarioNeto,
            'afp_patronal'             => $afpPat,
            'isss_patronal'            => $isssPat,
            'insaforp_patronal'        => $insaforpPat,
            'total_patronal'           => $totalPat,
            'costo_total'              => $costoTotal,
            'detalle_descuentos'       => array_merge($detalleOrden, $detalleBonif),
            'base_renta'               => $baseRenta,
        ];
    }

    /**
     * Totales consolidados de todas las líneas.
     *
     * @param array $lineas  Array de resultados de calcularPlanillaEmpleado
     * @return array
     */
    public function calcularTotalesPlanilla(array $lineas): array
    {
        $totalSalarios   = 0.0;
        $totalDescuentos = 0.0;
        $totalPatronal   = 0.0;
        $totalNeto       = 0.0;

        $totalBonificaciones = 0.0;
        foreach ($lineas as $linea) {
            $totalSalarios      += (float) ($linea['salario_proporcional']      ?? 0);
            $totalDescuentos    += (float) ($linea['total_descuentos_empleado'] ?? 0);
            $totalPatronal      += (float) ($linea['total_patronal']            ?? 0);
            $totalNeto          += (float) ($linea['salario_neto']              ?? 0);
            $totalBonificaciones += (float) ($linea['bonificaciones']           ?? 0);
        }

        return [
            'total_salarios'       => $this->cc($totalSalarios),
            'total_descuentos'     => $this->cc($totalDescuentos),
            'total_patronal'       => $this->cc($totalPatronal),
            'total_neto'           => $this->cc($totalNeto),
            'total_bonificaciones' => $this->cc($totalBonificaciones),
        ];
    }
}
