<?php

namespace App\Services\RRHH;

use App\Models\RRHH\PlanillaAguinaldo;
use App\Models\RRHH\PlanillaAguinaldoLinea;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class PlanillaAguinaldoService
{
    // Tabla ISR quincenal El Salvador (Art. 37 Ley ISR) — aplicada al aguinaldo gravado
    // según práctica recomendada: aguinaldo gravado = bruto - exención ($1,500)
    private const TRAMOS_ISR_QUINCENAL = [
        ['desde' => 0,       'hasta' => 202.88,          'fija' => 0,      'pct' => 0,    'exceso' => 0],
        ['desde' => 202.89,  'hasta' => 456.52,           'fija' => 0,      'pct' => 0.10, 'exceso' => 202.88],
        ['desde' => 456.53,  'hasta' => 1142.86,          'fija' => 25.36,  'pct' => 0.20, 'exceso' => 456.52],
        ['desde' => 1142.87, 'hasta' => PHP_FLOAT_MAX,    'fija' => 162.56, 'pct' => 0.30, 'exceso' => 1142.86],
    ];

    private function cc(float $v): float
    {
        return floor($v * 100 + 0.5) / 100;
    }

    private function getConfig(): array
    {
        $rows = DB::connection('rrhh')
            ->table('planilla_config')
            ->where('clave', 'like', 'aguinaldo_%')
            ->get(['clave', 'valor']);

        $cfg = [];
        foreach ($rows as $row) {
            $cfg[$row->clave] = (float) $row->valor;
        }
        return $cfg;
    }

    /** Calcular ISR sobre monto de aguinaldo usando tabla anual. */
    public function calcularISR(float $bruto, float $exencion): float
    {
        $base = max(0.0, $bruto - $exencion);
        if ($base <= 0) return 0.0;

        foreach (self::TRAMOS_ISR_QUINCENAL as $t) {
            if ($base >= $t['desde'] && $base <= $t['hasta']) {
                return $this->cc($t['fija'] + ($base - $t['exceso']) * $t['pct']);
            }
        }
        return 0.0;
    }

    /** Determinar tramo según años de antigüedad. */
    public function determinarTramo(float $anios): string
    {
        if ($anios < 1)  return 'proporcional';
        if ($anios < 3)  return '15dias';
        if ($anios < 10) return '19dias';
        return '21dias';
    }

    /** Días de aguinaldo según tramo. */
    public function diasSegunTramo(string $tramo, float $anios, Carbon $fechaIngreso, Carbon $fechaCorte): float
    {
        return match($tramo) {
            '15dias' => 15.0,
            '19dias' => 19.0,
            '21dias' => 21.0,
            'proporcional' => $this->cc($anios * 15.0),
            default  => 0.0,
        };
    }

    /**
     * Cargar todos los empleados que deben aparecer en la planilla:
     * - Activos al momento del corte (activo=true en pgsql.empleados)
     * - Desvinculados durante el año (estado=aprobado en rrhh.desvinculaciones,
     *   con fecha_efectiva entre inicio del año y fecha_corte)
     *
     * No usa fecha_salida ni tipo_planilla en pgsql.empleados (no existen).
     * Las fechas de salida vienen de rrhh.desvinculaciones.fecha_efectiva.
     */
    private function cargarEmpleados(int $anio, Carbon $fechaCorte): \Illuminate\Support\Collection
    {
        $inicioAnio = Carbon::create($anio, 1, 1)->toDateString();
        $corteStr   = $fechaCorte->toDateString();

        // Desvinculados DENTRO del año (hasta el corte): reciben aguinaldo proporcional
        $desvinculados = DB::connection('rrhh')
            ->table('desvinculaciones')
            ->where('estado', 'aprobado')
            ->where('fecha_efectiva', '>=', $inicioAnio)
            ->where('fecha_efectiva', '<=', $corteStr)
            ->select('empleado_id', 'fecha_efectiva')
            ->get()
            ->keyBy('empleado_id');

        $desvinculadosIds = $desvinculados->keys()->all();

        $empleados = DB::connection('pgsql')
            ->table('empleados as e')
            ->leftJoin('cargos as c', 'c.id', '=', 'e.cargo_id')
            ->leftJoin('sucursales as s', 's.id', '=', 'e.sucursal_id')
            ->leftJoin('departamentos as d', 'd.id', '=', 'e.departamento_id')
            ->where('e.fecha_ingreso', '<=', $corteStr)
            ->where(function ($q) use ($desvinculadosIds) {
                $q->where('e.activo', true);
                if (!empty($desvinculadosIds)) {
                    $q->orWhereIn('e.id', $desvinculadosIds);
                }
            })
            ->select([
                'e.id', 'e.nombres', 'e.apellidos', 'e.codigo',
                'e.fecha_ingreso',
                'e.salario_base',
                'c.nombre as cargo_nombre',
                's.nombre as sucursal_nombre',
                'd.nombre as departamento_nombre',
            ])
            ->orderBy('s.nombre')
            ->orderBy('e.apellidos')
            ->get();

        // Adjuntar fecha_desvinculacion a los empleados que aplique
        return $empleados->map(function ($emp) use ($desvinculados) {
            $desvRow = $desvinculados->get($emp->id);
            $emp->fecha_desvinculacion = $desvRow?->fecha_efectiva;
            return $emp;
        });
    }

    /**
     * Calcular línea de aguinaldo para un empleado.
     */
    public function calcularLinea(object $emp, Carbon $fechaCorte, float $exencionISR, bool $descuentaISSSAFP): array
    {
        $fechaIngreso = Carbon::parse($emp->fecha_ingreso);
        $fechaSalida  = !empty($emp->fecha_desvinculacion) ? Carbon::parse($emp->fecha_desvinculacion) : null;

        // Fecha efectiva de corte: la menor entre fecha_corte y fecha_salida
        $corteEfectivo = $fechaSalida && $fechaSalida->lt($fechaCorte)
            ? $fechaSalida
            : $fechaCorte;

        // +1: el día de ingreso es laborado (conteo inclusivo, igual que CT Art. 196)
        $diasTrabajados  = $fechaIngreso->diffInDays($corteEfectivo) + 1;
        $aniosAntiguedad = $this->cc($diasTrabajados / 365.0);

        $tramo = $this->determinarTramo($aniosAntiguedad);

        // Proporcional: sin redondeo intermedio → cc() se aplica solo al bruto final
        $diasCalculado = $tramo === 'proporcional'
            ? $diasTrabajados / 365.0 * 15.0
            : $this->diasSegunTramo($tramo, $aniosAntiguedad, $fechaIngreso, $corteEfectivo);

        $salarioBase = (float) $emp->salario_base;
        $bruto       = $this->cc($diasCalculado * ($salarioBase / 30.0));

        // ISR
        $isr = $this->calcularISR($bruto, $exencionISR);

        // ISSS/AFP (posición mayoritaria: no aplican; pero si está configurado sí)
        // Para aguinaldo NO calculamos ISSS/AFP — están en la config pero no afectan el neto
        // La decisión final la toma el contador ajustando override por empleado si fuera necesario

        $neto = $this->cc($bruto - $isr);

        return [
            'empleado_id'          => $emp->id,
            'estado'               => 'activo',
            'fecha_ingreso'        => $fechaIngreso->toDateString(),
            'fecha_desvinculacion' => $fechaSalida?->toDateString(),
            'anios_antiguedad'     => $aniosAntiguedad,
            'tramo'                => $tramo,
            'dias_calculado'       => $diasCalculado,
            'dias_override'        => null,
            'salario_base'         => $salarioBase,
            'aguinaldo_bruto'      => $bruto,
            'isr_aguinaldo'        => $isr,
            'aguinaldo_neto'       => $neto,
        ];
    }

    /**
     * Generar planilla de aguinaldo para un año.
     * Si ya existe en borrador, la recalcula.
     */
    public function generar(int $anio, ?string $fechaPago, int $userId): PlanillaAguinaldo
    {
        $cfg         = $this->getConfig();
        $diaCorte    = (int) ($cfg['aguinaldo_fecha_corte_dia'] ?? 12);
        $mesCorte    = (int) ($cfg['aguinaldo_fecha_corte_mes'] ?? 12);
        $exencionISR = (float) ($cfg['aguinaldo_exencion_isr'] ?? 1500.00);
        $descISSSAFP = (bool) ($cfg['aguinaldo_descuenta_isss_afp'] ?? false);

        $fechaCorte = Carbon::create($anio, $mesCorte, $diaCorte)->startOfDay();

        $planilla = PlanillaAguinaldo::firstOrCreate(
            ['anio' => $anio],
            [
                'estado'             => 'activa',
                'fecha_corte'        => $fechaCorte->toDateString(),
                'fecha_pago'         => $fechaPago,
                'exencion_isr'       => $exencionISR,
                'descuenta_isss_afp' => $descISSSAFP,
                'creado_por'         => $userId,
            ]
        );

        // Recalcular: actualizar config snapshot y regenerar líneas
        $planilla->update([
            'estado'             => 'activa',
            'fecha_corte'        => $fechaCorte->toDateString(),
            'fecha_pago'         => $fechaPago ?? $planilla->fecha_pago,
            'exencion_isr'       => $exencionISR,
            'descuenta_isss_afp' => $descISSSAFP,
        ]);

        // Eliminar líneas activas (no excluidas manualmente)
        $planilla->lineas()->where('estado', 'activo')->delete();

        $empleados = $this->cargarEmpleados($anio, $fechaCorte);

        $totalBruto = 0.0;
        $totalISR   = 0.0;
        $totalNeto  = 0.0;
        $count      = 0;

        foreach ($empleados as $emp) {
            // Saltar empleados sin salario
            if (!$emp->salario_base || (float) $emp->salario_base <= 0) {
                continue;
            }

            $linea = $this->calcularLinea($emp, $fechaCorte, $exencionISR, $descISSSAFP);
            $linea['planilla_aguinaldo_id'] = $planilla->id;

            PlanillaAguinaldoLinea::create($linea);

            $totalBruto += $linea['aguinaldo_bruto'];
            $totalISR   += $linea['isr_aguinaldo'];
            $totalNeto  += $linea['aguinaldo_neto'];
            $count++;
        }

        $planilla->update([
            'total_bruto'     => $this->cc($totalBruto),
            'total_isr'       => $this->cc($totalISR),
            'total_neto'      => $this->cc($totalNeto),
            'total_empleados' => $count,
        ]);

        return $planilla->fresh();
    }

    /**
     * Recalcular planilla existente:
     * - Recalcula montos de líneas activas existentes (respeta dias_override)
     * - Agrega empleados nuevos que no estén en la planilla aún
     * - No elimina ni excluye líneas existentes
     */
    public function recalcular(PlanillaAguinaldo $planilla): PlanillaAguinaldo
    {
        $cfg         = $this->getConfig();
        $exencionISR = (float) ($cfg['aguinaldo_exencion_isr'] ?? 1500.00);
        $descISSSAFP = (bool) ($cfg['aguinaldo_descuenta_isss_afp'] ?? false);

        $fechaCorte = Carbon::parse($planilla->fecha_corte);
        $anio       = (int) $planilla->anio;

        // Actualizar config snapshot
        $planilla->update([
            'exencion_isr'       => $exencionISR,
            'descuenta_isss_afp' => $descISSSAFP,
        ]);

        // Empleados ya registrados en la planilla (cualquier estado)
        $idsExistentes = $planilla->lineas()->pluck('empleado_id')->flip();

        // Cargar lista completa de empleados elegibles
        $empleados = $this->cargarEmpleados($anio, $fechaCorte);

        // Agregar los que no están en la planilla todavía
        foreach ($empleados as $emp) {
            if ($idsExistentes->has($emp->id)) continue;
            if (!$emp->salario_base || (float) $emp->salario_base <= 0) continue;

            $linea = $this->calcularLinea($emp, $fechaCorte, $exencionISR, $descISSSAFP);
            $linea['planilla_aguinaldo_id'] = $planilla->id;
            PlanillaAguinaldoLinea::create($linea);
        }

        // Recalcular líneas activas: recalcula dias_calculado, tramo y montos
        // Respeta dias_override si existe (pero actualiza el calculado de fondo)
        $lineasActivas = $planilla->lineas()->where('estado', 'activo')->get();

        $totalBruto = 0.0;
        $totalISR   = 0.0;
        $totalNeto  = 0.0;

        foreach ($lineasActivas as $linea) {
            // Recalcular días desde las fechas almacenadas en la línea
            $fechaIngreso  = Carbon::parse($linea->fecha_ingreso);
            $fechaSalida   = $linea->fecha_desvinculacion ? Carbon::parse($linea->fecha_desvinculacion) : null;
            $corteEfectivo = $fechaSalida && $fechaSalida->lt($fechaCorte) ? $fechaSalida : $fechaCorte;

            $diasTrabajados  = $fechaIngreso->diffInDays($corteEfectivo) + 1;
            $aniosAntiguedad = $this->cc($diasTrabajados / 365.0);
            $tramo           = $this->determinarTramo($aniosAntiguedad);
            $diasCalculado   = $tramo === 'proporcional'
                ? $diasTrabajados / 365.0 * 15.0
                : $this->diasSegunTramo($tramo, $aniosAntiguedad, $fechaIngreso, $corteEfectivo);

            // Días efectivos: override del contador si existe, si no el recalculado
            $diasEfectivos = $linea->dias_override !== null
                ? (float) $linea->dias_override
                : $diasCalculado;

            $salario = (float) $linea->salario_base;
            $bruto   = $this->cc($diasEfectivos * ($salario / 30.0));
            $isr     = $this->calcularISR($bruto, $exencionISR);
            $neto    = $this->cc($bruto - $isr);

            $linea->update([
                'anios_antiguedad' => $aniosAntiguedad,
                'tramo'            => $tramo,
                'dias_calculado'   => $diasCalculado,
                'aguinaldo_bruto'  => $bruto,
                'isr_aguinaldo'    => $isr,
                'aguinaldo_neto'   => $neto,
            ]);

            $totalBruto += $bruto;
            $totalISR   += $isr;
            $totalNeto  += $neto;
        }

        $planilla->update([
            'total_bruto'     => $this->cc($totalBruto),
            'total_isr'       => $this->cc($totalISR),
            'total_neto'      => $this->cc($totalNeto),
            'total_empleados' => $lineasActivas->count(),
        ]);

        return $planilla->fresh();
    }
}
