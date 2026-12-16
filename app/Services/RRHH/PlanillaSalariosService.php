<?php

namespace App\Services\RRHH;

use App\Models\Asueto;
use App\Models\RRHH\AusenciaInjustificada;
use App\Models\RRHH\DiaSuspension;
use App\Models\RRHH\Incapacidad;
use App\Models\RRHH\Permiso;
use App\Models\RRHH\Planilla;
use App\Models\RRHH\PlanillaLinea;
use App\Models\RRHH\Vacacion;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Lógica centralizada para planillas de tipo salarios.
 *
 * Todo ajuste de fórmulas, tipos de movimientos o reglas de negocio
 * para planillas de salarios debe hacerse aquí; los controllers quedan
 * como wrappers de entrada/salida.
 */
class PlanillaSalariosService
{
    // ─── Constantes de fórmulas (Art. CT-SV) ──────────────────────────────────

    /** Horas laborales en un mes estándar (30 días × 8 h). Denominador de tarifa-hora. */
    public const HORAS_MES = 240;

    /** Factor recargo nocturno sobre tarifa-hora base (Art. 161 CT-SV). */
    public const FACTOR_NOCTURNIDAD = 0.25;

    /** Factor de hora extra (el doble de la tarifa normal). */
    public const FACTOR_HORA_EXTRA = 2.0;

    /** Prima de vacaciones sobre la quincena (Art. 177 CT-SV). */
    public const FACTOR_PRIMA_VACACIONES = 0.30;

    public function __construct(private PlanillaCalculatorService $calc) {}

    /** Redondear al centavo igual que Excel ROUND() — replica PlanillaCalculatorService::cc(). */
    private function cc(float $value): float
    {
        // Aproximación a dos decimales (redondeo aritmético: 0.005 sube), regla única para todo el cálculo.
        // Reglamento de Recaudación de Cotizaciones al SAP (SSF), art. 38: "aproximación de dos decimales".
        // round() de PHP corrige el error binario (p. ej. 1.005 → 1.01, 18.125 → 18.13).
        return round($value, 2);
    }

    // ─── Fórmulas atómicas ─────────────────────────────────────────────────────

    public function montoHorasExtras(float $salBase, float $horas): float
    {
        return $horas > 0
            ? $this->cc(($salBase / self::HORAS_MES) * self::FACTOR_HORA_EXTRA * $horas)
            : 0.0;
    }

    public function montoNocturnidades(float $salBase, float $horas): float
    {
        return $horas > 0
            ? $this->cc(($salBase / self::HORAS_MES) * self::FACTOR_NOCTURNIDAD * $horas)
            : 0.0;
    }

    public function montoAsueto(float $salBase, int $dias): float
    {
        return $dias > 0 ? $this->cc(($salBase / 30) * $dias) : 0.0;
    }

    /**
     * Prima de vacaciones = 30 % sobre el salario de la quincena (Art. 177 CT-SV).
     * Solo se paga cuando el empleado cumple su aniversario de ingreso en el período.
     */
    public function primaVacaciones(float $salBase): float
    {
        return $this->cc(($salBase / 2) * self::FACTOR_PRIMA_VACACIONES);
    }

    /**
     * Calcula si corresponde pagar prima de vacaciones y retorna el monto.
     * Retorna 0.0 si el empleado no cumple aniversario en la quincena dada,
     * si tuvo 0 días laborados, o si el pago ya fue realizado este año.
     * Soporta pago diferido: si el aniversario cayó en quincena sin días y el empleado
     * ya regresó (diasLab > 0), aplica la prima en la quincena actual.
     *
     * @param float $diasLab  -1 = desconocido (solo verifica quincena actual, legacy)
     */
    public function calcularMontoVacaciones(array $emp, Carbon $fechaInicio, Carbon $fechaFin, float $diasLab = -1.0): float
    {
        $fechaIngreso = $emp['fecha_ingreso'] ?? null;
        if (!$fechaIngreso) return 0.0;

        $salBase = (float) ($emp['salario_base'] ?? 0);
        $eid     = (int) ($emp['id'] ?? 0);

        $aniversario = $this->aniversarioVacacionesAplicable($eid, $fechaIngreso, $fechaInicio, $fechaFin, $diasLab);
        return $aniversario ? $this->primaVacaciones($salBase) : 0.0;
    }

    /**
     * Determina si corresponde pagar prima de vacaciones y retorna la fecha del aniversario.
     * Retorna null si: diasLab=0, no hay aniversario en el período relevante, o ya fue pagado.
     *
     * Lógica:
     *  1. Normal: aniversario cae en la quincena actual.
     *  2. Diferido: aniversario cayó en quincena reciente (≤62 días) donde el empleado tuvo
     *     0 días laborados, el empleado ahora regresa (diasLab > 0) y el pago no se realizó.
     *
     * @param float $diasLab  -1 = desconocido (solo verifica caso normal, comportamiento legacy)
     */
    private function aniversarioVacacionesAplicable(
        int $eid,
        ?string $fechaIngreso,
        Carbon $fechaInicio,
        Carbon $fechaFin,
        float $diasLab
    ): ?Carbon {
        if (!$fechaIngreso) return null;

        $ingreso = Carbon::parse($fechaIngreso);
        if ($ingreso->gte($fechaInicio)) return null;

        // Sin días laborados: no pagar prima este período
        if ($diasLab === 0.0) return null;

        $anioQ = $fechaInicio->year;
        try {
            $aniversario = Carbon::create($anioQ, $ingreso->month, $ingreso->day);
        } catch (\Exception $e) {
            $aniversario = Carbon::create($anioQ, $ingreso->month, 28);
        }

        if (!$aniversario) return null;

        // Guardia: el empleado debe haber completado al menos 1 año al fin del período.
        // Si addYear(fecha_ingreso) > fechaFin, aún no cumple el año → no aplica prima.
        if ($ingreso->copy()->addYear()->gt($fechaFin)) return null;

        // Caso 1 — normal: aniversario en la quincena actual
        if ($aniversario->between($fechaInicio, $fechaFin)) {
            return $aniversario;
        }

        // Caso 2 — diferido: aniversario en quincena pasada sin pago
        // Aplica si el empleado trabaja días esta quincena y el aniversario es anterior.
        // Límite de 365 días para no rescatar aniversarios de años muy anteriores.
        if ($diasLab > 0 && $eid > 0 && $aniversario->lt($fechaInicio)) {
            if ((int) $aniversario->diffInDays($fechaInicio) <= 365) {
                // ¿Ya se realizó el pago de prima este año de aniversario?
                $yaPagado = DB::connection('rrhh')
                    ->table('planilla_movimientos')
                    ->where('empleado_id', $eid)
                    ->where('tipo', 'pago_vacaciones')
                    ->where('estado', 'activo')
                    ->whereYear('fecha_inicio', $aniversario->year)
                    ->exists();

                if (!$yaPagado) {
                    // Criterio A: quincena con 0 días que cubre el aniversario
                    $enQuincenaSinDias = DB::connection('rrhh')
                        ->table('planilla_lineas as pl')
                        ->join('planillas as p', 'p.id', '=', 'pl.planilla_id')
                        ->where('pl.empleado_id', $eid)
                        ->where('pl.dias_laborados', 0)
                        ->where('pl.estado', 'activo')
                        ->where('p.tipo_planilla', 'salarios')
                        ->where('p.fecha_inicio', '<=', $aniversario->toDateString())
                        ->where('p.fecha_fin', '>=', $aniversario->toDateString())
                        ->exists();

                    // Criterio B: incapacidad que cubre el aniversario exactamente
                    // (el empleado estaba de licencia el día de su aniversario)
                    $enLicencia = !$enQuincenaSinDias && DB::connection('rrhh')
                        ->table('incapacidades')
                        ->where('empleado_id', $eid)
                        ->where('fecha_inicio', '<=', $aniversario->toDateString())
                        ->where('fecha_fin', '>=', $aniversario->toDateString())
                        ->exists();

                    // Criterio C: incapacidad que empezó dentro de los 45 días
                    // POST-aniversario y aún es reciente (terminó después del inicio
                    // de esta quincena menos 30 días). Cubre casos como maternidad que
                    // inicia poco después del aniversario y dura varios meses.
                    $enLicenciaPostAniversario = !$enQuincenaSinDias && !$enLicencia
                        && DB::connection('rrhh')
                            ->table('incapacidades')
                            ->where('empleado_id', $eid)
                            ->where('fecha_inicio', '>', $aniversario->toDateString())
                            ->where('fecha_inicio', '<=', $aniversario->copy()->addDays(45)->toDateString())
                            ->where('fecha_fin', '>=', $fechaInicio->copy()->subDays(30)->toDateString())
                            ->exists();

                    if ($enQuincenaSinDias || $enLicencia || $enLicenciaPostAniversario) {
                        return $aniversario;
                    }
                }
            }
        }

        return null;
    }

    // ─── Cálculo de línea de empleado ─────────────────────────────────────────

    /**
     * Calcula todos los campos de una línea de planilla para un empleado.
     *
     * @param  array       $emp            Fila del empleado (id, salario_base, es_pensionado,
     *                                     fecha_ingreso, geo_departamento_id, fecha_ingreso_efectiva?)
     * @param  array       $ctx            Contexto cargado por cargarContexto()
     * @param  Carbon      $fechaInicio    Inicio del período de pago
     * @param  Carbon      $fechaFin       Fin del período de pago
     * @param  Carbon|null $hastaEfectivo  Para desvinculados: último día real en la planilla
     * @param  float|null  $extOverride    Override manual de horas extras (null = usar control de horarios)
     * @param  float|null  $noctOverride   Override manual de nocturnidades (null = usar control de horarios)
     * @return array       Listo para merge en PlanillaLinea::create()
     */
    public function calcularLinea(
        array $emp,
        array $ctx,
        Carbon $fechaInicio,
        Carbon $fechaFin,
        ?Carbon $hastaEfectivo = null,
        ?float $extOverride = null,
        ?float $noctOverride = null,
        ?float $diasLaboradosOverride = null
    ): array {
        $eid          = (int) $emp['id'];
        $salBase      = (float) ($emp['salario_base'] ?? 0);
        $diasQuincena = $ctx['diasQuincena'];

        $hastaEfectivo = $hastaEfectivo ?? $fechaFin;

        // Empleado que sale de prueba a mitad de quincena: su inicio real en salarios
        $fechaIngresoEfectiva = isset($emp['fecha_ingreso_efectiva'])
            ? Carbon::parse($emp['fecha_ingreso_efectiva'])
            : null;
        $desdeEfectivo = ($fechaIngresoEfectiva && $fechaIngresoEfectiva->gt($fechaInicio))
            ? $fechaIngresoEfectiva
            : $fechaInicio;

        $diasEfectivos = min($diasQuincena, max(0, $desdeEfectivo->diffInDays($hastaEfectivo) + 1));

        $diasNoTrab = $this->calcDiasNoTrabajados(
            $eid,
            $ctx['permisos'], $ctx['incapacidades'], $ctx['vacaciones'],
            $ctx['ausencias'], $ctx['suspensiones'],
            $desdeEfectivo, $hastaEfectivo,
            $ctx['septimosAplicados'][$eid] ?? []
        );

        // Override manual de días laborados (ajuste_dias movement)
        $diasLab = $diasLaboradosOverride !== null
            ? min($diasQuincena, max(0.0, $diasLaboradosOverride))
            : min($diasQuincena, max(0, $diasEfectivos - $diasNoTrab));

        $esPensionado = (bool) ($emp['es_pensionado'] ?? false);

        // ── Pre-calcular todos los extras gravados ANTES de AFP/ISSS/Renta ─────
        // Asuetos: empleados con horario 'normal' ese día cobran 100% extra
        $geoDptoEmp    = $emp['geo_departamento_id'] ?? null;
        $diasAsueto    = $this->contarAsuetosEmpleado($eid, $geoDptoEmp, $ctx['asuetos'], $ctx['horariosAsueto']);
        $salarioAsueto = $this->montoAsueto($salBase, $diasAsueto);

        // Horas extras (override manual tiene prioridad sobre control de horarios)
        $horasExt = $extOverride !== null ? $extOverride : (float) ($ctx['horasExtrasMap'][$eid] ?? 0);
        $montoExt = $this->montoHorasExtras($salBase, $horasExt);

        // Nocturnidades (Art. 161 CT-SV)
        $horasNoct = $noctOverride !== null ? $noctOverride : (float) ($ctx['nocturnidadesMap'][$eid] ?? 0);
        $montoNoct = $this->montoNocturnidades($salBase, $horasNoct);

        // Prima de vacaciones (Art. 177 CT-SV)
        $montoVacaciones = $this->calcularMontoVacaciones($emp, $fechaInicio, $fechaFin, (float) $diasLab);

        // Total extras gravados: suma de los valores ya redondeados con cc() (ROUND, no CEIL)
        // para replicar el comportamiento de Excel: ROUND individual por componente, luego
        // un único ROUND final en totalGravado. No aplicar cc() adicional aquí ni usar
        // aritmética raw (que diverge porque raw < cc()-redondeado cuando el 3er decimal ≥ 5).
        $extrasGravados = $salarioAsueto + $montoExt + $montoNoct + $montoVacaciones;

        // Si no devengó salario: no aplicar órdenes de descuento ese período
        $ordenesEmp = $diasLab > 0 ? ($ctx['ordenesMap'][$eid] ?? []) : [];
        $usaIpsfa   = isset($ctx['ipsfaSet'][$eid]);
        $sinPension = isset($ctx['sinPensionSet'][$eid]);
        $cargasQ1    = $ctx['cargasQ1Map'][$eid] ?? null;
        $rentaQ1Dat  = $ctx['rentaQ1Data'][$eid] ?? null;
        $resultado = $this->calc->calcularPlanillaEmpleado(
            $salBase, (float) $diasLab, $diasQuincena,
            $ordenesEmp,
            $ctx['bonificacionesMap'][$eid] ?? [],
            $esPensionado,
            $extrasGravados,
            $usaIpsfa,
            $sinPension,
            $cargasQ1,
            $rentaQ1Dat ? $rentaQ1Dat['base_renta_q1'] : null,
            $rentaQ1Dat ? $rentaQ1Dat['renta']         : null
        );

        // Poblar campos de extras para display/auditoría
        // El salario_neto ya los incluye desde calcularPlanillaEmpleado — NO agregar de nuevo
        $resultado['dias_asueto']              = $diasAsueto;
        $resultado['salario_asueto']           = $salarioAsueto;
        $resultado['horas_extras']             = $this->cc($horasExt);
        $resultado['horas_extras_override']    = $extOverride;
        $resultado['monto_horas_extras']       = $montoExt;
        $resultado['horas_nocturnas']          = $this->cc($horasNoct);
        $resultado['horas_nocturnas_override'] = $noctOverride;
        $resultado['monto_nocturnidades']      = $montoNoct;
        $resultado['vacaciones']               = $montoVacaciones;

        // Días de suspensión disciplinaria — se anotan en detalle para trazabilidad
        $diasSusp = $ctx['suspensiones']
            ->filter(fn($s) => $s->amonestacion?->empleado_id === $eid)
            ->count();
        if ($diasSusp > 0) {
            $detalle = json_decode($resultado['detalle_descuentos'] ?? '[]', true) ?: [];
            $detalle[] = [
                'concepto' => "Suspensión disciplinaria ({$diasSusp} día(s))",
                'tipo'     => 'suspension',
                'dias'     => $diasSusp,
                'monto'    => 0,
            ];
            $resultado['detalle_descuentos'] = json_encode($detalle);
        }

        return $resultado;
    }

    /**
     * Recalcula salario_neto de una línea ya guardada (para ajustes post-creación).
     * Suma proporcional + asueto + bonificaciones + extras + nocturnidades + vacaciones − total_descuentos.
     */
    public function recalcularNetoLinea(PlanillaLinea $linea): float
    {
        return $this->cc(
            (float) $linea->salario_proporcional
            + (float) ($linea->salario_asueto        ?? 0)
            + (float) ($linea->bonificaciones         ?? 0)
            + (float) ($linea->monto_horas_extras     ?? 0)
            + (float) ($linea->monto_nocturnidades    ?? 0)
            + (float) ($linea->vacaciones             ?? 0)
            - (float) $linea->total_descuentos_empleado
        );
    }

    // ─── Totales de planilla ───────────────────────────────────────────────────

    public function recalcularTotalesPlanilla(Planilla $planilla): void
    {
        $lineas = PlanillaLinea::where('planilla_id', $planilla->id)->where('estado', 'activo')->get();

        $totals = [
            'total_salarios'   => $lineas->sum(fn($l) => (float) $l->salario_proporcional),
            'total_descuentos' => $lineas->sum(fn($l) => (float) $l->total_descuentos_empleado),
            'total_patronal'   => $lineas->sum(fn($l) => (float) $l->total_patronal),
            'total_neto'       => $lineas->sum(fn($l) => (float) $l->salario_neto),
        ];

        $planilla->update(array_map(fn($v) => $this->cc($v), $totals));
    }

    // ─── Carga de contexto ─────────────────────────────────────────────────────

    /**
     * Carga todos los datos del período necesarios para calcular líneas de empleados.
     * El array retornado se pasa directamente a calcularLinea() y snapshotMovimientosEmpleado().
     *
     * @param  array  $empIds       IDs de los empleados a incluir
     * @param  int    $anio, $mes, $quincena   Período de PAGO
     * @param  Carbon $fechaInicio, $fechaFin  Rango del período de pago
     */
    public function cargarContexto(
        array $empIds,
        int $anio,
        int $mes,
        int $quincena,
        Carbon $fechaInicio,
        Carbon $fechaFin
    ): array {
        // Asueto trabajado se paga en quincena vencida (siguiente período).
        // Buscamos asuetos de la quincena ANTERIOR para pagarlos en ésta.
        [$prevAnio, $prevMes, $prevQ] = $this->calc->quincenaAnterior($anio, $mes, $quincena);
        [$prevInicio, $prevFin]       = $this->calc->rangoQuincena($prevAnio, $prevMes, $prevQ);

        $asuetos = $this->getAsuetosEnRango($prevInicio, $prevFin);

        // Solo faltas dentro del período en que la persona estaba contratada:
        // nada antes de su ingreso ni después de su último día (renuncia, despido, abandono).
        $rangos = $this->rangosContratados($empIds, $fechaInicio, $fechaFin);
        $ausencias = $this->faltasEnRango($this->sinDiasIncapacitados($this->getAusencias($empIds, $fechaInicio, $fechaFin)
            ->concat($this->getFaltasPendientes('ausencia', $empIds, $anio, $mes, $quincena, $fechaInicio))),
            $rangos, fn($a) => (int) $a->empleado_id);
        $suspensiones = $this->faltasEnRango($this->getSuspensiones($empIds, $fechaInicio, $fechaFin)
            ->concat($this->getFaltasPendientes('suspension', $empIds, $anio, $mes, $quincena, $fechaInicio)),
            $rangos, fn($s) => (int) ($s->amonestacion?->empleado_id ?? $s->empleado_id ?? 0));

        return [
            'diasQuincena'      => PlanillaCalculatorService::DIAS_QUINCENA,
            'permisos'          => $this->getPermisos($empIds, $fechaInicio, $fechaFin),
            'incapacidades'     => $this->getIncapacidades($empIds, $fechaInicio, $fechaFin),
            'vacaciones'        => $this->getVacaciones($empIds, $fechaInicio, $fechaFin),
            // Incluye las ausencias/suspensiones de quincenas anteriores que se marcaron después de
            // aprobar esa planilla (p. ej. el 15): quedan pendientes y se descuentan en ésta.
            // La incapacidad prevalece sobre la falta: no se descuenta una ausencia en un día incapacitado.
            'ausencias'         => $ausencias,
            'suspensiones'      => $suspensiones,
            // Semanas cuyo séptimo ya se cobró en otra planilla (semana partida entre quincenas)
            'septimosAplicados' => $this->getSeptimosAplicados($empIds, $anio, $mes, $quincena, $fechaInicio),
            'asuetos'           => $asuetos,
            'horariosAsueto'    => $this->getHorariosNormalEnAsuetos($empIds, $asuetos),
            'horasExtrasMap'    => $this->getHorasExtrasMap($empIds, $anio, $mes, $quincena),
            'nocturnidadesMap'  => $this->getNocturnidadesMap($empIds, $anio, $mes, $quincena),
            'ordenesMap'        => $this->getOrdenesActivasMap($empIds, $fechaInicio->toDateString(), $quincena),
            'bonificacionesMap' => $this->getBonificacionesMap($empIds, $fechaInicio, $fechaFin),
            'ipsfaSet'          => $this->getIpsfaEmpleadosSet($empIds),
            'sinPensionSet'     => $this->getSinPensionEmpleadosSet($empIds),
            // Base e ISSS/INCAF de Q1 del mismo mes — solo Q2 (tope mensual de base $1,000)
            'cargasQ1Map'       => $quincena === 2
                ? $this->getCargasQ1Map($empIds, $anio, $mes)
                : [],
            // Renta y base gravable de Q1 — para ISR mensual acumulado en Q2
            'rentaQ1Data'       => $quincena === 2
                ? $this->getRentaQ1Data($empIds, $anio, $mes)
                : [],
        ];
    }

    /**
     * Retorna un set (array_flip'd) de emp_ids que tienen AFP registrada como IPSFA.
     */
    private function getIpsfaEmpleadosSet(array $empIds): array
    {
        if (empty($empIds)) return [];
        $rows = DB::connection('rrhh')
            ->table('expediente_documentos')
            ->whereIn('empleado_id', $empIds)
            ->where('tipo', 'afp')
            ->whereRaw("UPPER(entidad_emisora) LIKE '%IPSFA%'")
            ->pluck('empleado_id')
            ->toArray();
        return array_flip($rows);
    }

    /**
     * Retorna un set (array_flip'd) de emp_ids marcados como SIN_PENSION.
     * Empleados que no descuentan AFP ni IPSFA (p.ej. pensionados IPSFA que ya no cotizan).
     */
    private function getSinPensionEmpleadosSet(array $empIds): array
    {
        if (empty($empIds)) return [];
        $rows = DB::connection('rrhh')
            ->table('expediente_documentos')
            ->whereIn('empleado_id', $empIds)
            ->where('tipo', 'afp')
            ->where('entidad_emisora', 'SIN_PENSION')
            ->pluck('empleado_id')
            ->toArray();
        return array_flip($rows);
    }

    /**
     * Retorna renta y base gravable de Q1 del mismo mes, keyed por empleado_id.
     * Se usa para calcular ISR mensual acumulado en Q2.
     */
    private function getRentaQ1Data(array $empIds, int $anio, int $mes): array
    {
        if (empty($empIds)) return [];
        $rows = DB::connection('rrhh')
            ->table('planilla_lineas as pl')
            ->join('planillas as p', 'p.id', '=', 'pl.planilla_id')
            ->whereIn('pl.empleado_id', $empIds)
            ->where('p.anio', $anio)->where('p.mes', $mes)
            ->where('p.quincena', 1)->where('p.tipo_planilla', 'salarios')
            ->where('pl.estado', 'activo')
            ->selectRaw("pl.empleado_id, pl.renta,
                (pl.salario_proporcional
                 + COALESCE(pl.bonificaciones,0)
                 + COALESCE(pl.monto_horas_extras,0)
                 + COALESCE(pl.monto_nocturnidades,0)
                 + COALESCE(pl.salario_asueto,0)
                 + COALESCE(pl.vacaciones,0)
                 + COALESCE(pl.comisiones,0)
                 + COALESCE(pl.otros_ingresos,0)
                 - pl.afp_empleado - pl.isss_empleado) AS base_renta_q1")
            ->get();
        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row->empleado_id] = [
                'renta'         => (float) ($row->renta ?? 0.0),
                'base_renta_q1' => (float) ($row->base_renta_q1 ?? 0.0),
            ];
        }
        return $map;
    }

    /**
     * Base gravada de una línea de planilla (mismos componentes que totalGravado).
     * Usado para la base ISSS/INCAF de Q1 en el tope mensual.
     */
    public const SQL_GRAVADO_LINEA = "(pl.salario_proporcional
                 + COALESCE(pl.bonificaciones,0)
                 + COALESCE(pl.monto_horas_extras,0)
                 + COALESCE(pl.monto_nocturnidades,0)
                 + COALESCE(pl.salario_asueto,0)
                 + COALESCE(pl.vacaciones,0)
                 + COALESCE(pl.comisiones,0))";

    /**
     * Datos de la Q1 del mismo mes para aplicar el tope MENSUAL de ISSS/INCAF en Q2,
     * keyed por empleado_id: ['base', 'isss_empleado', 'isss_patronal', 'insaforp_patronal'].
     * Empleados sin Q1 (ingresos de la Q2) no aparecen → se calculan con tope quincenal.
     */
    public function getCargasQ1Map(array $empIds, int $anio, int $mes): array
    {
        if (empty($empIds)) return [];
        $rows = DB::connection('rrhh')
            ->table('planilla_lineas as pl')
            ->join('planillas as p', 'p.id', '=', 'pl.planilla_id')
            ->whereIn('pl.empleado_id', $empIds)
            ->where('p.anio', $anio)
            ->where('p.mes', $mes)
            ->where('p.quincena', 1)
            ->where('p.tipo_planilla', 'salarios')
            ->where('pl.estado', 'activo')
            ->selectRaw('pl.empleado_id, pl.isss_empleado, pl.isss_patronal, pl.insaforp_patronal, '
                . self::SQL_GRAVADO_LINEA . ' AS base_q1')
            ->get();
        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row->empleado_id] = [
                'base'              => (float) ($row->base_q1 ?? 0.0),
                'isss_empleado'     => (float) ($row->isss_empleado ?? 0.0),
                'isss_patronal'     => (float) ($row->isss_patronal ?? 0.0),
                'insaforp_patronal' => (float) ($row->insaforp_patronal ?? 0.0),
            ];
        }
        return $map;
    }

    // ─── Resolución de empleados elegibles ────────────────────────────────────

    /**
     * Retorna los empleados activos (y desvinculados en el período) elegibles para
     * una planilla del tipo indicado, con la lógica de periodo de prueba aplicada.
     *
     * @return array ['empleados' => array[], 'desvinculados' => Collection]
     */
    public function resolverEmpleados(
        ?int $sucursalId,
        Carbon $fechaInicio,
        Carbon $fechaFin,
        string $tipoPlanilla = 'salarios'
    ): array {

        $fechaInicioStr = $fechaInicio->toDateString();
        $fechaFinStr    = $fechaFin->toDateString();

        // Desvinculados DENTRO del período: proporcional hasta su fecha de salida
        $desvinculados = DB::connection('rrhh')
            ->table('desvinculaciones')
            ->where('estado', 'aprobado')
            ->where('fecha_efectiva', '>=', $fechaInicioStr)
            ->where('fecha_efectiva', '<=', $fechaFinStr)
            ->select('empleado_id', 'fecha_efectiva')
            ->get()
            ->keyBy('empleado_id');

        // Desvinculados DESPUÉS del período: trabajaron todo el período, quincena completa
        $desvinculadosDespues = DB::connection('rrhh')
            ->table('desvinculaciones')
            ->where('estado', 'aprobado')
            ->where('fecha_efectiva', '>', $fechaFinStr)
            ->pluck('empleado_id')
            ->unique()
            ->all();

        $desvinculadosIds       = $desvinculados->keys()->all();
        $desvinculadosDespuesIds = $desvinculadosDespues;

        $query = DB::connection('pgsql')
            ->table('empleados as e')
            ->leftJoin('sucursales as s', 's.id', '=', 'e.sucursal_id')
            ->where(function ($q) use ($desvinculadosIds, $desvinculadosDespuesIds) {
                $q->where('e.activo', true);
                if (!empty($desvinculadosIds)) {
                    $q->orWhereIn('e.id', $desvinculadosIds);
                }
                // Empleados que se desvincularon después del período: seguían activos durante él
                if (!empty($desvinculadosDespuesIds)) {
                    $q->orWhereIn('e.id', $desvinculadosDespuesIds);
                }
            })
            ->select('e.id', 'e.salario_base', 's.geo_departamento_id', 'e.es_pensionado', 'e.fecha_ingreso');

        if ($tipoPlanilla === 'honorarios') {
            // NULL en fecha_inicio se trata como "desde siempre" para tolerar backfill incompleto
            $honorariosIds = DB::connection('pgsql')
                ->table('empleado_tipo_planilla as etp')
                ->join('tipo_planilla as tp', 'tp.id', '=', 'etp.tipo_planilla_id')
                ->where('tp.slug', 'honorarios')
                ->where(function ($q) use ($fechaFinStr) {
                    $q->whereNull('etp.fecha_inicio')->orWhere('etp.fecha_inicio', '<=', $fechaFinStr);
                })
                ->where(function ($q) use ($fechaInicioStr) {
                    $q->whereNull('etp.fecha_fin')
                      ->orWhere('etp.fecha_fin', '>=', $fechaInicioStr);
                })
                ->pluck('etp.empleado_id');

            $query->whereIn('e.id', $honorariosIds);
        } else {

            // NULL en fecha_inicio se trata como "desde siempre" para tolerar backfill incompleto
            $query->join('empleado_tipo_planilla as etp', 'etp.empleado_id', '=', 'e.id')
                  ->join('tipo_planilla as tp', function ($join) use ($tipoPlanilla) {
                      $join->on('tp.id', '=', 'etp.tipo_planilla_id')
                           ->where('tp.slug', '=', $tipoPlanilla);
                  })
                  ->where(function ($q) use ($fechaFinStr) {
                      $q->whereNull('etp.fecha_inicio')->orWhere('etp.fecha_inicio', '<=', $fechaFinStr);
                  })
                  ->where(function ($q) use ($fechaInicioStr) {
                      $q->whereNull('etp.fecha_fin')
                        ->orWhere('etp.fecha_fin', '>=', $fechaInicioStr);
                  });

            // Excluir empleados con salario_base = 0 o NULL de planillas de salarios
            $query->where('e.salario_base', '>', 0);
        }

        if ($sucursalId) {
            $query->where('e.sucursal_id', $sucursalId);
        }

        $empleados = $query->get()->map(fn ($r) => (array) $r)->all();

        // Bajas vigentes ANTES del período: no entran aunque aún figuren activos (su última
        // planilla ya pasó). Si reingresó después de esa baja, sí entra.
        if (!empty($empleados)) {
            $ultimaBaja = DB::connection('rrhh')->table('desvinculaciones')
                ->whereIn('empleado_id', array_map(fn ($e) => (string) $e['id'], $empleados))
                ->where(function ($q) {
                    $q->whereNull('estado')->orWhereNotIn('estado', ['pendiente_gerencia_ops', 'pendiente_rrhh', 'retractada', 'rechazado']);
                })
                ->groupBy('empleado_id')
                ->selectRaw('empleado_id, MAX(fecha_efectiva) AS f')
                ->pluck('f', 'empleado_id');
            $empleados = array_values(array_filter($empleados, function ($e) use ($ultimaBaja, $fechaInicioStr) {
                $baja = $ultimaBaja[(string) $e['id']] ?? null;
                if (!$baja) return true;
                $baja = substr((string) $baja, 0, 10);
                if ($baja >= $fechaInicioStr) return true;                       // sale en o después del período
                return !empty($e['fecha_ingreso']) && $e['fecha_ingreso'] > $baja; // reingreso posterior
            }));
        }

        $excluidosPrueba = [];
        if ($tipoPlanilla !== 'honorarios') {
            [$empleados, $excluidosPrueba] = $this->aplicarInicioSalarios($empleados, $fechaInicio, $fechaFin);
        }

        return [
            'empleados'        => $empleados,
            'desvinculados'    => $desvinculados,
            'excluidos_prueba' => $excluidosPrueba,
        ];
    }

    /**
     * Primer día pagado en la planilla de salarios dentro del período.
     *  - Con período de prueba: solo si la prueba está APROBADA, desde el día siguiente a su fin
     *    (los días de prueba se pagan por honorarios). Prueba sin aprobar → no va en salarios.
     *  - Sin período de prueba: desde su fecha de ingreso.
     * Devuelve [empleado_id => 'Y-m-d' | null(no va en salarios)]; ausente = quincena completa.
     */
    public function inicioEnSalarios(array $empleados, Carbon $fechaInicio, Carbon $fechaFin): array
    {
        $ids = array_values(array_unique(array_map(fn ($e) => (int) $e['id'], $empleados)));
        if (!$ids) return [];

        $pruebas = [];
        $colIni = \Illuminate\Support\Facades\Schema::connection('rrhh')->hasColumn('periodos_prueba', 'fecha_inicio_salarios');
        foreach (DB::connection('rrhh')->table('periodos_prueba')->whereIn('empleado_id', $ids)
            ->orderBy('fecha_inicio')->orderBy('id')
            ->get(array_merge(['empleado_id', 'estado', 'fecha_fin_estimada'], $colIni ? ['fecha_inicio_salarios'] : [])) as $p) {
            $pruebas[(int) $p->empleado_id] = $p; // queda la más reciente
        }

        $ini = $fechaInicio->toDateString();
        $fin = $fechaFin->toDateString();
        $mapa = [];
        foreach ($empleados as $e) {
            $id = (int) $e['id'];
            $desde = null;
            if (isset($pruebas[$id])) {
                $p = $pruebas[$id];
                if (!empty($p->fecha_inicio_salarios)) {
                    // Fecha fijada por RRHH: manda sobre la regla de prueba
                    $desde = Carbon::parse($p->fecha_inicio_salarios)->toDateString();
                    if ($desde > $fin)     $mapa[$id] = null;
                    elseif ($desde > $ini) $mapa[$id] = $desde;
                    continue;
                }
                if ($p->estado !== 'aprobado') { $mapa[$id] = null; continue; }
                if ($p->fecha_fin_estimada) {
                    $desde = Carbon::parse($p->fecha_fin_estimada)->addDay()->toDateString();
                }
            }
            if ($desde === null && !empty($e['fecha_ingreso'])) {
                $desde = Carbon::parse($e['fecha_ingreso'])->toDateString();
            }
            if ($desde === null) continue;
            if ($desde > $fin)      $mapa[$id] = null;
            elseif ($desde > $ini)  $mapa[$id] = $desde;
        }
        return $mapa;
    }

    /** Aplica inicioEnSalarios: devuelve [empleados que van (con fecha_ingreso_efectiva), ids que no van]. */
    public function aplicarInicioSalarios(array $empleados, Carbon $fechaInicio, Carbon $fechaFin): array
    {
        $mapa = $this->inicioEnSalarios($empleados, $fechaInicio, $fechaFin);
        $van = [];
        $fuera = [];
        foreach ($empleados as $e) {
            $id = (int) $e['id'];
            if (array_key_exists($id, $mapa)) {
                if ($mapa[$id] === null) { $fuera[] = $id; continue; }
                $e['fecha_ingreso_efectiva'] = $mapa[$id];
            }
            $van[] = $e;
        }
        return [$van, $fuera];
    }

    // ─── Snapshot de movimientos ───────────────────────────────────────────────

    /**
     * Regenera el snapshot de movimientos para toda la planilla.
     * Borra solo los movimientos 'activo'; los 'anulado' se conservan.
     */
    public function snapshotMovimientos(
        int $planillaId,
        array $empleados,
        array $ctx,
        Carbon $fechaInicio,
        Carbon $fechaFin,
        array $excluirIds = []
    ): void {
        // Tipos creados manualmente que NO se auto-generan desde control de horarios:
        // se preservan para que sobrevivan al recalcular.
        $tiposManuales = ['ajuste_dias', 'bonificacion_manual', 'comision', 'asueto_manual', 'otro_ingreso'];

        DB::connection('rrhh')
            ->table('planilla_movimientos')
            ->where('planilla_id', $planillaId)
            ->where('estado', 'activo')
            ->whereNotIn('tipo', $tiposManuales)
            ->when(!empty($excluirIds), fn($q) => $q->whereNotIn('empleado_id', $excluirIds))
            ->delete();

        foreach ($empleados as $emp) {
            $this->snapshotMovimientosEmpleado(
                $planillaId,
                (int) $emp['id'],
                (float) ($emp['salario_base'] ?? 0),
                $emp['fecha_ingreso'] ?? null,
                $ctx,
                $fechaInicio,
                $fechaFin
            );
        }
    }

    /**
     * Genera el snapshot de movimientos para un único empleado.
     * Respeta los movimientos 'anulado' existentes (no los recrea ni modifica).
     */
    public function snapshotMovimientosEmpleado(
        int $planillaId,
        int $eid,
        float $salBase,
        ?string $fechaIngreso,
        array $ctx,
        Carbon $fechaInicio,
        Carbon $fechaFin
    ): void {
        // Fingerprints de movimientos anulados: no se recrean ni se modifican
        $anuladosSet = DB::connection('rrhh')
            ->table('planilla_movimientos')
            ->where('planilla_id', $planillaId)
            ->where('empleado_id', $eid)
            ->where('estado', 'anulado')
            ->get(['tipo', 'referencia_id', 'concepto'])
            ->mapWithKeys(fn($r) => [$r->tipo . '|' . ($r->referencia_id ?? $r->concepto) => true])
            ->all();

        $tiposManuales = ['ajuste_dias', 'bonificacion_manual', 'comision', 'asueto_manual', 'otro_ingreso'];

        DB::connection('rrhh')
            ->table('planilla_movimientos')
            ->where('planilla_id', $planillaId)
            ->where('empleado_id', $eid)
            ->where('estado', 'activo')
            ->whereNotIn('tipo', $tiposManuales)
            ->delete();

        $rows = [];

        // Días laborados del empleado en esta planilla (para suprimir ODDs/vacaciones en ausencia total)
        $lineaDiasLab  = DB::connection('rrhh')
            ->table('planilla_lineas')
            ->where('planilla_id', $planillaId)
            ->where('empleado_id', $eid)
            ->where('estado', 'activo')
            ->value('dias_laborados');
        $diasLaborados = $lineaDiasLab !== null ? (float) $lineaDiasLab : -1.0;

        // Permisos
        foreach ($ctx['permisos']->where('empleado_id', $eid) as $p) {
            $categoria = $p->tipoPermiso?->categoria ?? 'con_goce';
            $tipo      = $categoria === 'sin_goce' ? 'permiso_sin_goce' : 'permiso_con_goce';
            $dias      = (float) ($p->dias ?? ($p->horas_solicitadas ? $p->horas_solicitadas / 8 : 0));
            if ($dias <= 0) continue;
            $rows[] = [
                'planilla_id'  => $planillaId,
                'empleado_id'  => $eid,
                'tipo'         => $tipo,
                'concepto'     => $p->tipoPermiso?->nombre ?? 'Permiso',
                'fecha_inicio' => $p->fecha,
                'fecha_fin'    => $p->fecha,
                'dias'         => $categoria === 'sin_goce' ? -$dias : 0,
                'monto'        => null,
                'referencia_id'=> $p->id,
                'created_at'   => now(),
                'updated_at'   => now(),
            ];
        }

        // Incapacidades
        foreach ($ctx['incapacidades']->where('empleado_id', $eid) as $inc) {
            $diasEnQ = $this->diasSolapados($inc->fecha_inicio, $inc->fecha_fin, $fechaInicio, $fechaFin);
            if ($diasEnQ <= 0) continue;
            if ($inc->tipo_institucion !== 'isss') { // privada o sin institución
                $diasDesc = $diasEnQ;
            } else {
                // ISSS: cadejo paga los primeros 3 días de la incapacidad.
                // Contamos solo los días cubiertos por ISSS (día 4 en adelante) que caen dentro de la quincena.
                $primerDiaIsss   = Carbon::parse($inc->fecha_inicio)->addDays(3);
                $efectivoInicio  = $primerDiaIsss->max($fechaInicio);
                $efectivoFin     = Carbon::parse($inc->fecha_fin)->min($fechaFin);
                $diasDesc        = $efectivoInicio->lte($efectivoFin)
                    ? (int) $efectivoInicio->diffInDays($efectivoFin) + 1
                    : 0;
            }
            $tipo = $inc->tipo_institucion === 'isss' ? 'incapacidad_isss' : 'incapacidad_privada';
            $rows[] = [
                'planilla_id'  => $planillaId,
                'empleado_id'  => $eid,
                'tipo'         => $tipo,
                'concepto'     => 'Incapacidad ' . strtoupper($inc->tipo_institucion ?? ''),
                'fecha_inicio' => $inc->fecha_inicio,
                'fecha_fin'    => $inc->fecha_fin,
                'dias'         => -$diasDesc,
                'monto'        => null,
                'referencia_id'=> $inc->id,
                'created_at'   => now(),
                'updated_at'   => now(),
            ];
        }

        // Vacaciones
        foreach ($ctx['vacaciones']->where('empleado_id', $eid) as $v) {
            $diasEnQ = $this->diasSolapados($v->fecha_inicio, $v->fecha_fin, $fechaInicio, $fechaFin);
            if ($diasEnQ <= 0) continue;
            $rows[] = [
                'planilla_id'  => $planillaId,
                'empleado_id'  => $eid,
                'tipo'         => 'vacacion',
                'concepto'     => 'Vacaciones',
                'fecha_inicio' => $v->fecha_inicio,
                'fecha_fin'    => $v->fecha_fin,
                'dias'         => -$diasEnQ,
                'monto'        => null,
                'referencia_id'=> $v->id,
                'created_at'   => now(),
                'updated_at'   => now(),
            ];
        }

        // Ausencias injustificadas
        foreach ($ctx['ausencias']->where('empleado_id', $eid) as $a) {
            $rows[] = [
                'planilla_id'  => $planillaId,
                'empleado_id'  => $eid,
                'tipo'         => 'ausencia',
                'concepto'     => !empty($a->pendiente_anterior) ? 'Ausencia injustificada (quincena anterior)' : 'Ausencia injustificada',
                'fecha_inicio' => $a->fecha,
                'fecha_fin'    => $a->fecha,
                'dias'         => -1,
                'monto'        => null,
                'referencia_id'=> $a->id,
                'created_at'   => now(),
                'updated_at'   => now(),
            ];
        }

        // Pérdida de séptimo (una por semana lunes-domingo con ausencia injustificada o suspensión)
        foreach (array_diff(self::semanasConAusencia(collect($ctx['ausencias']->where('empleado_id', $eid)->all())
            ->concat($ctx['suspensiones']->filter(fn($s) => $s->amonestacion?->empleado_id === $eid)->all())),
            array_keys($ctx['septimosAplicados'][$eid] ?? [])) as $lunes) {
            $rows[] = [
                'planilla_id'  => $planillaId,
                'empleado_id'  => $eid,
                'tipo'         => 'ausencia',
                'concepto'     => 'Pérdida de séptimo',
                'fecha_inicio' => $lunes,
                'fecha_fin'    => Carbon::parse($lunes)->addDays(6)->toDateString(),
                'dias'         => -1,
                'monto'        => null,
                'referencia_id'=> null,
                'created_at'   => now(),
                'updated_at'   => now(),
            ];
        }

        // Suspensiones disciplinarias
        foreach ($ctx['suspensiones']->filter(fn($s) => $s->amonestacion?->empleado_id === $eid) as $s) {
            $rows[] = [
                'planilla_id'  => $planillaId,
                'empleado_id'  => $eid,
                'tipo'         => 'suspension',
                'concepto'     => !empty($s->pendiente_anterior) ? 'Suspensión disciplinaria (quincena anterior)' : 'Suspensión disciplinaria',
                'fecha_inicio' => $s->fecha,
                'fecha_fin'    => $s->fecha,
                'dias'         => -1,
                'monto'        => null,
                'referencia_id'=> $s->id,
                'created_at'   => now(),
                'updated_at'   => now(),
            ];
        }

        // Asuetos (positivos — trabajó en día de asueto)
        $geoDptoEmp = null; // No disponible aquí; se omite filtro departamental para el snapshot
        foreach ($ctx['asuetos'] as $asueto) {
            $fechaStr = $asueto->fecha instanceof Carbon
                ? $asueto->fecha->toDateString()
                : substr((string) $asueto->fecha, 0, 10);
            $fechasNormal = $ctx['horariosAsueto'][$eid] ?? [];
            if (!in_array($fechaStr, $fechasNormal)) continue;
            $montoAsueto = $this->cc($salBase / 30);
            $rows[] = [
                'planilla_id'  => $planillaId,
                'empleado_id'  => $eid,
                'tipo'         => 'asueto',
                'concepto'     => 'Asueto trabajado',
                'fecha_inicio' => $fechaStr,
                'fecha_fin'    => $fechaStr,
                'dias'         => 1,
                'monto'        => $montoAsueto,
                'referencia_id'=> $asueto->id,
                'created_at'   => now(),
                'updated_at'   => now(),
            ];
        }

        // Leer overrides de la línea ya calculada (existen porque calcularLinea corre antes del snapshot)
        $lineaOverrides = DB::connection('rrhh')
            ->table('planilla_lineas')
            ->where('planilla_id', $planillaId)
            ->where('empleado_id', $eid)
            ->where('estado', 'activo')
            ->select('horas_extras_override', 'horas_nocturnas_override')
            ->first();
        $extOverrideSnap  = ($lineaOverrides && $lineaOverrides->horas_extras_override  !== null)
            ? (float) $lineaOverrides->horas_extras_override  : null;
        $noctOverrideSnap = ($lineaOverrides && $lineaOverrides->horas_nocturnas_override !== null)
            ? (float) $lineaOverrides->horas_nocturnas_override : null;

        // Horas extras aprobadas (tarifa doble, Art. 161 CT-SV)
        $horasExt = $extOverrideSnap !== null ? $extOverrideSnap : (float) ($ctx['horasExtrasMap'][$eid] ?? 0);
        if ($horasExt > 0) {
            $montoExt = $this->montoHorasExtras($salBase, $horasExt);
            $rows[] = [
                'planilla_id'  => $planillaId,
                'empleado_id'  => $eid,
                'tipo'         => 'horas_extras',
                'concepto'     => "Horas extras aprobadas ({$horasExt}h)",
                'fecha_inicio' => null,
                'fecha_fin'    => null,
                'dias'         => $horasExt,
                'monto'        => $montoExt,
                'referencia_id'=> null,
                'created_at'   => now(),
                'updated_at'   => now(),
            ];
        }

        // Nocturnidades (25% sobre tarifa hora base, Art. 161 CT-SV)
        $horasNoct = $noctOverrideSnap !== null ? $noctOverrideSnap : (float) ($ctx['nocturnidadesMap'][$eid] ?? 0);
        if ($horasNoct > 0) {
            $montoNoct = $this->montoNocturnidades($salBase, $horasNoct);
            $rows[] = [
                'planilla_id'  => $planillaId,
                'empleado_id'  => $eid,
                'tipo'         => 'nocturnidad',
                'concepto'     => "Recargo nocturno ({$horasNoct}h)",
                'fecha_inicio' => null,
                'fecha_fin'    => null,
                'dias'         => 0,
                'monto'        => $montoNoct,
                'referencia_id'=> null,
                'created_at'   => now(),
                'updated_at'   => now(),
            ];
        }

        // Órdenes de descuento activas (se omiten si el empleado no devengó salario)
        if ($diasLaborados !== 0.0) {
            // Acreedor_ids ya anulados manualmente — no recrear en el snapshot.
            $anulados = DB::connection('rrhh')
                ->table('planilla_movimientos')
                ->where('planilla_id', $planillaId)
                ->where('empleado_id', $eid)
                ->where('tipo', 'orden_descuento')
                ->where('estado', 'anulado')
                ->whereNotNull('referencia_id')
                ->pluck('referencia_id')
                ->map(fn($v) => (int) $v)
                ->toArray();

            foreach ($ctx['ordenesMap'][$eid] ?? [] as $ord) {
                $monto      = (float) $ord['monto_quincenal'];
                $acreedorId = isset($ord['acreedor_id']) ? (int) $ord['acreedor_id'] : null;
                if ($monto <= 0) continue;
                // Si ya existe un movimiento anulado para este acreedor, respetar la anulación.
                if ($acreedorId !== null && in_array($acreedorId, $anulados, true)) continue;
                $acreedor = $ord['acreedor_nombre'] ?? null;
                $concepto = $ord['concepto'] ?? 'Orden de descuento';
                $rows[] = [
                    'planilla_id'  => $planillaId,
                    'empleado_id'  => $eid,
                    'tipo'         => 'orden_descuento',
                    'concepto'     => $acreedor ? "{$acreedor} — {$concepto}" : $concepto,
                    'fecha_inicio' => null,
                    'fecha_fin'    => null,
                    'dias'         => 0,
                    'monto'        => -$monto,
                    'referencia_id'=> $acreedorId,
                    'created_at'   => now(),
                    'updated_at'   => now(),
                ];
            }
        }

        // Pago de vacaciones al cumplir aniversario (Art. 177 CT-SV).
        // Se omite si no devengó salario; se difiere si retorna de licencia prolongada.
        $aniversarioVac = $this->aniversarioVacacionesAplicable(
            $eid, $fechaIngreso, $fechaInicio, $fechaFin, $diasLaborados
        );
        if ($aniversarioVac !== null) {
            $rows[] = [
                'planilla_id'   => $planillaId,
                'empleado_id'   => $eid,
                'tipo'          => 'pago_vacaciones',
                'concepto'      => "Pago vacaciones ({$aniversarioVac->year})",
                'fecha_inicio'  => $aniversarioVac->toDateString(),
                'fecha_fin'     => $aniversarioVac->toDateString(),
                'dias'          => 0,
                'monto'         => $this->primaVacaciones($salBase),
                'referencia_id' => null,
                'created_at'    => now(),
                'updated_at'    => now(),
            ];
        }

        // Filtrar los que ya tienen un movimiento anulado con el mismo fingerprint
        $rows = array_values(array_filter($rows, function ($row) use ($anuladosSet) {
            $key = $row['tipo'] . '|' . ($row['referencia_id'] ?? $row['concepto']);
            return !isset($anuladosSet[$key]);
        }));

        if (!empty($rows)) {
            DB::connection('rrhh')->table('planilla_movimientos')->insert($rows);
        }
    }

    // ─── Consultas de datos del período ───────────────────────────────────────

    public function getPermisos(array $empIds, Carbon $desde, Carbon $hasta): \Illuminate\Support\Collection
    {
        return Permiso::with('tipoPermiso')
            ->whereIn('empleado_id', $empIds)
            ->where('estado', 'aprobado')
            ->whereBetween('fecha', [$desde->toDateString(), $hasta->toDateString()])
            ->get();
    }

    /** Quita las ausencias injustificadas que caen en un día cubierto por una incapacidad del mismo empleado. */
    public function sinDiasIncapacitados(\Illuminate\Support\Collection $ausencias): \Illuminate\Support\Collection
    {
        if ($ausencias->isEmpty()) return $ausencias;
        $fechas = $ausencias->map(fn ($a) => Carbon::parse($a->fecha)->toDateString());
        $inc = Incapacidad::whereIn('empleado_id', $ausencias->pluck('empleado_id')->unique()->values()->all())
            ->where('fecha_inicio', '<=', $fechas->max())
            ->where('fecha_fin', '>=', $fechas->min())
            ->get(['empleado_id', 'fecha_inicio', 'fecha_fin']);
        if ($inc->isEmpty()) return $ausencias;
        return $ausencias->reject(function ($a) use ($inc) {
            $d = Carbon::parse($a->fecha)->toDateString();
            return $inc->contains(fn ($i) => (int) $i->empleado_id === (int) $a->empleado_id
                && Carbon::parse($i->fecha_inicio)->toDateString() <= $d
                && Carbon::parse($i->fecha_fin)->toDateString() >= $d);
        })->values();
    }

    public function getIncapacidades(array $empIds, Carbon $desde, Carbon $hasta): \Illuminate\Support\Collection
    {
        return Incapacidad::whereIn('empleado_id', $empIds)
            ->where('fecha_inicio', '<=', $hasta->toDateString())
            ->where('fecha_fin',    '>=', $desde->toDateString())
            ->get();
    }

    public function getVacaciones(array $empIds, Carbon $desde, Carbon $hasta): \Illuminate\Support\Collection
    {
        return Vacacion::whereIn('empleado_id', $empIds)
            ->where('estado', 'aprobado')
            ->where('fecha_inicio', '<=', $hasta->toDateString())
            ->where('fecha_fin',    '>=', $desde->toDateString())
            ->get();
    }

    /** Lunes (Y-m-d) de cada semana distinta con al menos una ausencia injustificada. */
    /**
     * Rango contratado de cada empleado dentro de la quincena: [desde, hasta] (Y-m-d).
     * desde = fecha de ingreso si cae dentro; hasta = último día laborado de una desvinculación aprobada.
     */
    public function rangosContratados(array $empIds, Carbon $fechaInicio, Carbon $fechaFin): array
    {
        if (empty($empIds)) return [];
        $ini = $fechaInicio->toDateString();
        $fin = $fechaFin->toDateString();
        $r = [];
        $ing = DB::connection('pgsql')->table('empleados')->whereIn('id', $empIds)->pluck('fecha_ingreso', 'id');
        foreach ($empIds as $id) {
            $fi = $ing[$id] ?? null;
            $r[(int) $id] = [$fi && substr((string) $fi, 0, 10) > $ini ? substr((string) $fi, 0, 10) : $ini, $fin];
        }
        try {
            DB::connection('rrhh')->table('desvinculaciones')
                ->whereIn('empleado_id', $empIds)->where('estado', 'aprobado')
                ->whereBetween('fecha_efectiva', [$ini, $fin])
                ->get(['empleado_id', 'fecha_efectiva'])
                ->each(function ($d) use (&$r) {
                    $u = substr((string) $d->fecha_efectiva, 0, 10);
                    $id = (int) $d->empleado_id;
                    if (isset($r[$id]) && $u < $r[$id][1]) $r[$id][1] = $u;
                });
        } catch (\Throwable) {}
        return $r;
    }

    /** Quita faltas fuera del rango contratado (las pendientes de quincenas anteriores se respetan). */
    public function faltasEnRango(\Illuminate\Support\Collection $faltas, array $rangos, callable $empDe): \Illuminate\Support\Collection
    {
        return $faltas->filter(function ($f) use ($rangos, $empDe) {
            if (!empty($f->pendiente_anterior)) return true;
            $rg = $rangos[$empDe($f)] ?? null;
            if (!$rg || empty($f->fecha)) return true;
            $d = Carbon::parse($f->fecha)->toDateString();
            return $d >= $rg[0] && $d <= $rg[1];
        })->values();
    }

    public static function semanasConAusencia($ausencias): array
    {
        $sem = [];
        foreach ($ausencias as $a) {
            $sem[Carbon::parse($a->fecha)->startOfWeek(Carbon::MONDAY)->toDateString()] = true;
        }
        return array_keys($sem);
    }

    public function getAusencias(array $empIds, Carbon $desde, Carbon $hasta): \Illuminate\Support\Collection
    {
        return AusenciaInjustificada::whereIn('empleado_id', $empIds)
            ->whereBetween('fecha', [$desde->toDateString(), $hasta->toDateString()])
            ->whereNull('cubierta_por_incapacidad_id') // regularizada o cubierta por incapacidad: no se descuenta
            ->get();
    }

    /**
     * Ausencias o días de suspensión de quincenas anteriores (últimos 2 meses) que NO se aplicaron
     * en ninguna planilla y cuya planilla de origen ya está aprobada: se marcaron después de correrla
     * (la planilla se corre entre el 12 y el 14). Se descuentan en la planilla actual.
     */
    public const FALTAS_PENDIENTES_DESDE = '2026-12-01';

    public function getFaltasPendientes(string $tipo, array $empIds, int $anio, int $mes, int $quincena, Carbon $fechaInicio): \Illuminate\Support\Collection
    {
        if (empty($empIds)) return collect();
        // Vigente desde la 1.ª quincena de diciembre 2026: no se arrastran faltas anteriores
        $desde = $fechaInicio->copy()->subMonths(2)->startOfDay()->max(Carbon::parse(self::FALTAS_PENDIENTES_DESDE));
        if ($desde->gte($fechaInicio)) return collect();
        $hasta = $fechaInicio->copy()->subDay();

        $items = $tipo === 'ausencia'
            ? $this->getAusencias($empIds, $desde, $hasta)
            : $this->getSuspensiones($empIds, $desde, $hasta);
        if ($items->isEmpty()) return collect();

        // Ya aplicadas en alguna planilla distinta de la actual
        $aplicadas = DB::connection('rrhh')->table('planilla_movimientos as m')
            ->join('planillas as p', 'p.id', '=', 'm.planilla_id')
            ->where('m.tipo', $tipo)->whereNotNull('m.referencia_id')
            ->whereNot(fn ($q) => $q->where('p.anio', $anio)->where('p.mes', $mes)->where('p.quincena', $quincena))
            ->whereIn('m.referencia_id', $items->pluck('id')->all())
            ->pluck('m.referencia_id')->map(fn ($v) => (int) $v)->flip()->all();

        // Quincenas anteriores con planilla aprobada o cerrada
        $aprobadas = DB::connection('rrhh')->table('planillas')->whereIn('estado', ['aprobada', 'cerrada'])
            ->where(fn ($q) => $q->where('anio', '<', $anio)->orWhere(fn ($q2) => $q2->where('anio', $anio)->where('mes', '<=', $mes)))
            ->get(['anio', 'mes', 'quincena'])
            ->mapWithKeys(fn ($p) => ["{$p->anio}-{$p->mes}-{$p->quincena}" => true])->all();

        return $items->filter(function ($it) use ($aplicadas, $aprobadas) {
            if (isset($aplicadas[(int) $it->id])) return false;
            $f = Carbon::parse($it->fecha);
            return isset($aprobadas[$f->year . '-' . $f->month . '-' . ($f->day <= 15 ? 1 : 2)]);
        })->each(fn ($it) => $it->pendiente_anterior = true)->values();
    }

    /** Semanas (lunes) cuyo séptimo ya se cobró en otra planilla, por empleado. */
    public function getSeptimosAplicados(array $empIds, int $anio, int $mes, int $quincena, Carbon $fechaInicio): array
    {
        if (empty($empIds)) return [];
        $rows = DB::connection('rrhh')->table('planilla_movimientos as m')
            ->join('planillas as p', 'p.id', '=', 'm.planilla_id')
            ->whereIn('m.empleado_id', $empIds)
            ->where('m.tipo', 'ausencia')->where('m.concepto', 'Pérdida de séptimo')->where('m.estado', 'activo')
            ->where('m.fecha_inicio', '>=', $fechaInicio->copy()->subMonths(2)->toDateString())
            ->whereNot(fn ($q) => $q->where('p.anio', $anio)->where('p.mes', $mes)->where('p.quincena', $quincena))
            ->get(['m.empleado_id', 'm.fecha_inicio']);
        $map = [];
        foreach ($rows as $r) $map[(int) $r->empleado_id][Carbon::parse($r->fecha_inicio)->toDateString()] = true;
        return $map;
    }

    public function getSuspensiones(array $empIds, Carbon $desde, Carbon $hasta): \Illuminate\Support\Collection
    {
        if (empty($empIds)) return collect([]);

        return DiaSuspension::with('amonestacion')
            ->whereHas('amonestacion', fn($q) => $q
                ->whereIn('empleado_id', $empIds)
                ->where('estado', 'aprobado')
                ->where('aplica_suspension', true)
                ->where('invalidada', false)
            )
            ->whereBetween('fecha', [$desde->toDateString(), $hasta->toDateString()])
            ->get();
    }

    public function getAsuetosEnRango(Carbon $desde, Carbon $hasta): \Illuminate\Support\Collection
    {
        return Asueto::where('activo', true)
            ->whereBetween('fecha', [$desde->toDateString(), $hasta->toDateString()])
            ->get(['id', 'fecha', 'tipo', 'geo_departamento_id']);
    }

    public function getHorariosNormalEnAsuetos(array $empIds, \Illuminate\Support\Collection $asuetos): array
    {
        if (empty($empIds) || $asuetos->isEmpty()) return [];

        $fechas = $asuetos
            ->map(fn($a) => $a->fecha instanceof Carbon ? $a->fecha->toDateString() : substr((string) $a->fecha, 0, 10))
            ->unique()->values()->all();

        $map = [];
        DB::connection('pgsql')
            ->table('horarios_empleado')
            ->whereIn('empleado_id', $empIds)
            ->whereIn('fecha', $fechas)
            ->where('tipo', 'normal')
            ->select('empleado_id', 'fecha')
            ->get()
            ->each(function ($r) use (&$map) {
                $map[(int) $r->empleado_id][] = substr((string) $r->fecha, 0, 10);
            });

        return $map;
    }

    public function contarAsuetosEmpleado(
        int $empId,
        ?int $geoDptoId,
        \Illuminate\Support\Collection $asuetos,
        array $horariosAsueto
    ): int {
        $fechasNormal = $horariosAsueto[$empId] ?? [];
        if (empty($fechasNormal)) return 0;

        $count = 0;
        foreach ($asuetos as $asueto) {
            $fecha = $asueto->fecha instanceof Carbon
                ? $asueto->fecha->toDateString()
                : substr((string) $asueto->fecha, 0, 10);

            $aplica = $asueto->tipo === 'nacional'
                || ($asueto->tipo === 'departamental'
                    && $geoDptoId
                    && (int) $asueto->geo_departamento_id === $geoDptoId);

            if ($aplica && in_array($fecha, $fechasNormal)) {
                $count++;
            }
        }
        return $count;
    }

    public function getOrdenesActivasMap(array $empIds, string $fecha, int $quincena = 1): array
    {
        if (empty($empIds)) return [];

        $montoCol = $quincena === 1 ? 'monto_q1' : 'monto_q2';

        $rows = DB::connection('pgsql')
            ->table('ordenes_descuento as od')
            ->join('estados_orden_descuento as e', 'e.id', '=', 'od.estado_id')
            ->join('acreedores as a', 'a.id', '=', 'od.acreedor_id')
            ->whereIn('od.empleado_id', $empIds)
            ->where('e.nombre', 'Activa')
            ->where('od.fecha_inicio', '<=', $fecha)
            ->where(function ($q) use ($fecha) {
                $q->whereNull('od.fecha_fin')
                  ->orWhere('od.fecha_fin', '>=', $fecha);
            })
            ->select(
                'od.empleado_id',
                'od.id as orden_id',
                'od.acreedor_id',
                'od.referencia',
                DB::raw("od.{$montoCol} as monto_quincenal"),
                'a.nombre as acreedor_nombre'
            )
            ->get();

        $map = [];
        foreach ($rows as $o) {
            $eid   = (int) $o->empleado_id;
            $monto = (float) $o->monto_quincenal;
            if ($monto <= 0) continue;
            if (!isset($map[$eid])) $map[$eid] = [];
            $map[$eid][] = [
                'concepto'        => $o->referencia ?? 'Orden de descuento',
                'monto_quincenal' => $monto,
                'acreedor_nombre' => $o->acreedor_nombre,
                'acreedor_id'     => (int) $o->acreedor_id,
                'orden_id'        => (int) $o->orden_id,
            ];
        }
        return $map;
    }

    public function getBonificacionesMap(array $empIds, Carbon $desde, Carbon $hasta): array
    {
        if (empty($empIds)) return [];

        $rows = DB::connection('pgsql')
            ->table('bonificaciones as b')
            ->join('estados_bonificacion as e', 'e.id', '=', 'b.estado_id')
            ->join('tipos_bonificacion as t', 't.id', '=', 'b.tipo_bonificacion_id')
            ->whereIn('b.empleado_id', $empIds)
            ->where('e.nombre', 'Aprobada')
            ->whereBetween('b.fecha_aplicar', [$desde->toDateString(), $hasta->toDateString()])
            ->select('b.id', 'b.empleado_id', 'b.monto', 'b.descripcion', 't.nombre as tipo_nombre')
            ->get();

        $map = [];
        foreach ($rows as $b) {
            $eid = (int) $b->empleado_id;
            if (!isset($map[$eid])) $map[$eid] = [];
            $map[$eid][] = [
                'id'       => $b->id,
                'concepto' => $b->descripcion ?: $b->tipo_nombre,
                'monto'    => (float) $b->monto,
            ];
        }
        return $map;
    }

    public function getHorasExtrasMap(array $empIds, int $anioP, int $mesP, int $quincenaP): array
    {
        if (empty($empIds)) return [];

        // Las extras se pagan en quincena vencida: la planilla P paga la quincena de trabajo anterior
        if ($quincenaP === 1) {
            $mesTrab  = $mesP === 1 ? 12 : $mesP - 1;
            $anioTrab = $mesP === 1 ? $anioP - 1 : $anioP;
            $qTrab    = 2;
            $desde    = Carbon::create($anioTrab, $mesTrab, 16);
            $hasta    = Carbon::create($anioTrab, $mesTrab)->endOfMonth()->startOfDay();
        } else {
            $anioTrab = $anioP; $mesTrab = $mesP; $qTrab = 1;
            $desde = Carbon::create($anioP, $mesP, 1);
            $hasta = Carbon::create($anioP, $mesP, 15);
        }

        $ext = $this->extrasSemanales($empIds, $desde, $hasta, $anioTrab, $mesTrab, $qTrab);
        $result = [];
        foreach ($ext as $eid => $x) $result[$eid] = $x['a_pagar'];

        // Desde dic-2026 las extras de cada quincena las aprueba Gerencia de Operaciones
        if ($desde->toDateString() >= self::APROBACION_EXTRAS_DESDE) {
            $apr = DB::connection('rrhh')->table('aprobaciones_horas_extras')
                ->where('anio', $anioTrab)->where('mes', $mesTrab)->where('quincena', $qTrab)
                ->whereIn('empleado_id', $empIds)->get()->keyBy('empleado_id');
            foreach ($result as $eid => $h) {
                $a = $apr[$eid] ?? null;
                $result[$eid] = ($a && $a->estado === 'aprobada') ? min($h, (float) $a->horas_calculadas) : 0.0;
            }
        }

        return array_map(fn($h) => $this->cc($h), $result);
    }

    /** Quincenas trabajadas desde esta fecha requieren aprobación de extras de Gerencia de Operaciones. */
    public const APROBACION_EXTRAS_DESDE = '2026-12-01';

    /**
     * Horas extras por semana dentro de una quincena de trabajo [desde, hasta].
     * Por semana (lunes a domingo) cuenta solo los turnos dentro de la quincena; extra = lo que pasa
     * del límite semanal (44 h, menos las horas compensatorias que se dan esa semana).
     * Compensatorio 1x1: las horas compensadas de una semana no se pagan y se descuentan
     * del límite de la semana siguiente; si esa semana no se reduce el horario, salen como extras ahí.
     * El descuento del límite se aplica en la parte de la semana que tiene 4 días o más dentro de la quincena.
     *
     * @return array [eid => ['semanas' => [lunes => [...]], 'extras' => float, 'compensadas' => float, 'a_pagar' => float]]
     */
    public function extrasSemanales(array $empIds, Carbon $desde, Carbon $hasta, int $anio, int $mes, int $quincena): array
    {
        if (empty($empIds)) return [];
        $d = $desde->toDateString(); $h = $hasta->toDateString();

        $horarios = DB::connection('pgsql')->table('horarios_empleado')
            ->whereIn('empleado_id', $empIds)
            ->whereBetween('fecha', [$d, $h])
            ->where('tipo', 'normal')->whereNotNull('hora_inicio')->whereNotNull('hora_fin')
            ->get(['empleado_id', 'fecha', 'hora_inicio', 'hora_fin']);

        $origen = []; $reduce = [];
        foreach ($this->compensatoriosRango($empIds, $desde, $hasta, $anio, $mes, $quincena) as $c) {
            $eid = (int) $c->empleado_id;
            if ((int) $c->anio === $anio && (int) $c->mes === $mes && (int) $c->quincena === $quincena) {
                $lo = substr((string) $c->semana_origen, 0, 10);
                $origen[$eid][$lo] = ($origen[$eid][$lo] ?? 0) + (float) $c->horas;
            }
            $lc = substr((string) $c->semana_compensa, 0, 10);
            $reduce[$eid][$lc] = ($reduce[$eid][$lc] ?? 0) + (float) $c->horas;
        }

        $toMins = fn(string $t): int => (int) explode(':', $t)[0] * 60 + (int) (explode(':', $t)[1] ?? 0);
        $horas = [];
        foreach ($horarios as $t) {
            $i = $toMins($t->hora_inicio); $f = $toMins($t->hora_fin);
            if ($f <= $i) $f += 1440;
            $lun = Carbon::parse($t->fecha)->startOfWeek(Carbon::MONDAY)->toDateString();
            $horas[(int) $t->empleado_id][$lun] = ($horas[(int) $t->empleado_id][$lun] ?? 0) + ($f - $i) / 60.0;
        }

        $out = [];
        foreach ($horas as $eid => $semanas) {
            ksort($semanas);
            $tot = ['semanas' => [], 'extras' => 0.0, 'compensadas' => 0.0, 'a_pagar' => 0.0];
            foreach ($semanas as $lun => $hs) {
                $l = Carbon::parse($lun);
                $ini = max($lun, $d); $finS = min($l->copy()->addDays(6)->toDateString(), $h);
                $dias = Carbon::parse($ini)->diffInDays(Carbon::parse($finS)) + 1;
                $red = $dias >= 4 ? min(44.0, (float) ($reduce[$eid][$lun] ?? 0)) : 0.0;
                $umbral = 44.0 - $red;
                $ex = max(0.0, $hs - $umbral);
                $comp = min($ex, (float) ($origen[$eid][$lun] ?? 0));
                $tot['semanas'][$lun] = [
                    'inicio' => $lun, 'fin' => $l->copy()->addDays(6)->toDateString(),
                    'horas' => round($hs, 2), 'umbral' => round($umbral, 2), 'reduccion' => round($red, 2),
                    'extras' => round($ex, 2), 'compensadas' => round($comp, 2), 'a_pagar' => round($ex - $comp, 2),
                ];
                $tot['extras'] += $ex; $tot['compensadas'] += $comp; $tot['a_pagar'] += $ex - $comp;
            }
            $tot['extras'] = round($tot['extras'], 2); $tot['compensadas'] = round($tot['compensadas'], 2); $tot['a_pagar'] = round($tot['a_pagar'], 2);
            $out[$eid] = $tot;
        }
        return $out;
    }

    /** Compensatorios activos generados en la quincena o que se descuentan en semanas que la tocan. */
    public function compensatoriosRango(array $empIds, Carbon $desde, Carbon $hasta, int $anio, int $mes, int $quincena): \Illuminate\Support\Collection
    {
        if (empty($empIds)) return collect();
        // Tolerar despliegues donde la tabla aún no se creó
        if (!\Illuminate\Support\Facades\Schema::connection('rrhh')->hasTable('compensatorios_horas')) return collect();
        $lunIni = $desde->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
        return DB::connection('rrhh')->table('compensatorios_horas')
            ->whereIn('empleado_id', $empIds)->where('estado', 'activo')
            ->where(function ($q) use ($anio, $mes, $quincena, $lunIni, $hasta) {
                $q->where(fn ($w) => $w->where('anio', $anio)->where('mes', $mes)->where('quincena', $quincena))
                  ->orWhereBetween('semana_compensa', [$lunIni, $hasta->toDateString()]);
            })
            ->orderBy('semana_origen')->get();
    }

    /**
     * Regla de período de prueba (ingresos desde PRUEBA_HORAS_DIFERIDAS_DESDE):
     * en prueba se paga por honorarios SIN extras ni nocturnas; esas horas se pagan
     * como salario en la primera planilla de salarios del empleado.
     */
    public const PRUEBA_HORAS_DIFERIDAS_DESDE = '2026-12-01';

    public static function difiereHorasPrueba($fechaIngreso): bool
    {
        if (!$fechaIngreso) return false;
        return substr((string) $fechaIngreso, 0, 10) >= self::PRUEBA_HORAS_DIFERIDAS_DESDE;
    }

    /**
     * Para quienes entran por primera vez a salarios (no estuvieron en la planilla de salarios
     * anterior) y su prueba inició desde el corte: inicio de su prueba (para sumar las horas diferidas).
     * @return array<int,string> empleado_id => fecha desde
     */
    private function desdePruebaDiferida(array $empIds, Carbon $desdeVentana): array
    {
        if (empty($empIds)) return [];
        $pruebas = DB::connection('rrhh')->table('periodos_prueba')
            ->whereIn('empleado_id', $empIds)
            ->where('fecha_inicio', '>=', self::PRUEBA_HORAS_DIFERIDAS_DESDE)
            ->where('fecha_inicio', '<', $desdeVentana->toDateString())
            ->orderBy('fecha_inicio')->get(['empleado_id', 'fecha_inicio'])
            ->keyBy('empleado_id');
        if ($pruebas->isEmpty()) return [];

        // ¿Ya estuvo en alguna planilla de salarios con período antes de esta ventana? Entonces ya se le pagaron.
        $yaEnSalarios = DB::connection('rrhh')->table('planilla_lineas as l')
            ->join('planillas as p', 'p.id', '=', 'l.planilla_id')
            ->whereIn('l.empleado_id', $pruebas->keys()->all())
            ->where('p.fecha_fin', '<=', $desdeVentana->toDateString())
            ->pluck('l.empleado_id')->map(fn ($x) => (int) $x)->unique()->all();

        $out = [];
        foreach ($pruebas as $eid => $pr) {
            if (!in_array((int) $eid, $yaEnSalarios, true)) $out[(int) $eid] = substr((string) $pr->fecha_inicio, 0, 10);
        }
        return $out;
    }

    /**
     * Días con incapacidad registrada por empleado: [empleado_id => ['Y-m-d' => true]].
     * Esos días no se laboran: no generan nocturnidad.
     */
    public static function diasIncapacidad(array $empIds, string $desde, string $hasta): array
    {
        if (empty($empIds)) return [];
        $out = [];
        $rows = DB::connection('rrhh')->table('incapacidades')
            ->whereIn('empleado_id', $empIds)
            ->where('fecha_inicio', '<=', $hasta)
            ->where('fecha_fin', '>=', $desde)
            ->get(['empleado_id', 'fecha_inicio', 'fecha_fin']);
        foreach ($rows as $r) {
            $cur = Carbon::parse(max(substr((string) $r->fecha_inicio, 0, 10), $desde));
            $end = Carbon::parse(min(substr((string) $r->fecha_fin, 0, 10), $hasta));
            while ($cur->lte($end)) { $out[(int) $r->empleado_id][$cur->toDateString()] = true; $cur->addDay(); }
        }
        return $out;
    }

    public function getNocturnidadesMap(array $empIds, int $anioP, int $mesP, int $quincenaP): array
    {
        if (empty($empIds)) return [];

        if ($quincenaP === 1) {
            $mesTrab  = $mesP === 1 ? 12 : $mesP - 1;
            $anioTrab = $mesP === 1 ? $anioP - 1 : $anioP;
            $desde    = Carbon::create($anioTrab, $mesTrab, 16);
            $hasta    = Carbon::create($anioTrab, $mesTrab)->endOfMonth()->startOfDay();
        } else {
            $desde = Carbon::create($anioP, $mesP, 1);
            $hasta = Carbon::create($anioP, $mesP, 15);
        }

        // Horas de prueba diferidas: se suman en la primera planilla de salarios
        $diferidos = $this->desdePruebaDiferida($empIds, $desde);
        $desdeMin  = $diferidos ? min(min($diferidos), $desde->toDateString()) : $desde->toDateString();

        $horarios = DB::connection('pgsql')
            ->table('horarios_empleado')
            ->whereIn('empleado_id', $empIds)
            ->whereBetween('fecha', [$desdeMin, $hasta->toDateString()])
            ->where('tipo', 'normal')
            ->whereNotNull('hora_inicio')
            ->whereNotNull('hora_fin')
            ->get(['empleado_id', 'fecha', 'hora_inicio', 'hora_fin'])
            ->filter(function ($h) use ($diferidos, $desde) {
                $f = substr((string) $h->fecha, 0, 10);
                if ($f >= $desde->toDateString()) return true;
                $d = $diferidos[(int) $h->empleado_id] ?? null;
                return $d && $f >= $d;
            });

        $result  = [];
        $toMins  = fn(string $t): int => (int) explode(':', $t)[0] * 60 + (int) (explode(':', $t)[1] ?? 0);
        // Los días de incapacidad no se laboran: no suman nocturnidad
        $incap = self::diasIncapacidad($empIds, $desdeMin, $hasta->toDateString());

        foreach ($horarios as $h) {
            $eid    = (int) $h->empleado_id;
            if (isset($incap[$eid][substr((string) $h->fecha, 0, 10)])) continue;
            $inicio = $toMins($h->hora_inicio);
            $fin    = $toMins($h->hora_fin);
            if ($fin <= $inicio) $fin += 1440;

            $noct = 0;
            $z1s = max($inicio, 19 * 60); $z1e = min($fin, 24 * 60);
            if ($z1e > $z1s) $noct += $z1e - $z1s;
            if ($fin > 1440) $noct += min($fin, 1440 + 6 * 60) - 1440;

            $result[$eid] = ($result[$eid] ?? 0.0) + $noct / 60.0;
        }

        return array_map(fn($h) => $this->cc($h), $result);
    }

    // ─── Helpers ──────────────────────────────────────────────────────────────

    /**
     * Calcula días no trabajados (con descuento) para un empleado en la quincena.
     * Las vacaciones NO descuentan del salario proporcional (Art. 177 CT-SV).
     */
    public function calcDiasNoTrabajados(
        int $eid,
        $permisos, $incapacidades, $vacaciones, $ausencias, $suspensiones,
        Carbon $desde, Carbon $hasta,
        array $septimosAplicados = []
    ): float {
        $total = 0.0;

        foreach ($permisos->where('empleado_id', $eid) as $p) {
            if ($p->tipoPermiso && $p->tipoPermiso->categoria === 'sin_goce') {
                $total += (float) ($p->dias ?? ($p->horas_solicitadas ? $p->horas_solicitadas / 8 : 0));
            }
        }

        foreach ($incapacidades->where('empleado_id', $eid) as $inc) {
            $diasEnQ = $this->diasSolapados($inc->fecha_inicio, $inc->fecha_fin, $desde, $hasta);
            if ($diasEnQ <= 0) continue;
            // Privada (o sin institución): descuenta todos los días. ISSS: Cadejo paga los primeros 3.
            if ($inc->tipo_institucion !== 'isss') {
                $total += $diasEnQ;
            } else {
                // Cadejo paga los primeros 3 días; ISSS cubre el día 4 en adelante.
                // Intersectar los días cubiertos por ISSS con el rango de la quincena.
                $primerDiaIsss  = Carbon::parse($inc->fecha_inicio)->addDays(3);
                $efectivoInicio = $primerDiaIsss->max($desde);
                $efectivoFin    = Carbon::parse($inc->fecha_fin)->min($hasta);
                $total += $efectivoInicio->lte($efectivoFin)
                    ? (int) $efectivoInicio->diffInDays($efectivoFin) + 1
                    : 0;
            }
        }

        // Las vacaciones NO descuentan del salario proporcional (Art. 177 CT-SV).

        // Solo faltas entre el inicio efectivo y el último día (las pendientes anteriores sí cuentan)
        $dentro = fn($f) => !empty($f->pendiente_anterior) || empty($f->fecha)
            || (Carbon::parse($f->fecha)->toDateString() >= $desde->toDateString() && Carbon::parse($f->fecha)->toDateString() <= $hasta->toDateString());
        $ausencias    = $ausencias->filter($dentro);
        $suspensiones = $suspensiones->filter($dentro);

        foreach ($ausencias->where('empleado_id', $eid) as $a) {
            $total += 1;
        }
        // Pérdida de séptimo: 1 día por cada semana (lunes a domingo) con ausencia injustificada
        // o suspensión disciplinaria (Art. 174 CT). Ausencia y suspensión en la misma semana = un solo séptimo.
        $total += count(array_diff(self::semanasConAusencia(collect($ausencias->where('empleado_id', $eid)->all())
            ->concat($suspensiones->filter(fn($s) => $s->amonestacion?->empleado_id === $eid)->all())), array_keys($septimosAplicados)));

        $total += $suspensiones
            ->filter(fn($s) => $s->amonestacion?->empleado_id === $eid)
            ->count();

        return $this->cc($total);
    }

    public function diasSolapados($inicio, $fin, Carbon $desde, Carbon $hasta): int
    {
        $start = max(Carbon::parse($inicio), $desde);
        $end   = min(Carbon::parse($fin), $hasta);
        return max(0, $start->diffInDays($end) + 1);
    }
}
