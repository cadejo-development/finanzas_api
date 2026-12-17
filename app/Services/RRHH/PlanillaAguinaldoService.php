<?php

namespace App\Services\RRHH;

use App\Models\RRHH\PlanillaAguinaldo;
use App\Models\RRHH\PlanillaAguinaldoLinea;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class PlanillaAguinaldoService
{
    // Tasas marginales anuales Art. 37 Ley ISR El Salvador
    // Se aplica la tasa del bracket del salario anual al aguinaldo gravado
    private const BRACKETS_ANUALES = [
        ['hasta' => 4064.00,          'pct' => 0.00],
        ['hasta' => 9142.86,          'pct' => 0.10],
        ['hasta' => 22857.14,         'pct' => 0.20],
        ['hasta' => PHP_FLOAT_MAX,    'pct' => 0.30],
    ];

    private function cc(float $v): float
    {
        return round($v, 2); // aproximación a dos decimales (misma regla que salarios)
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

    /**
     * ISR sobre aguinaldo gravado usando tasa marginal del salario anual (Art. 37 Ley ISR).
     * Lógica: la misma tasa que grava el salario del empleado aplica al excedente del aguinaldo.
     * aguinaldo gravado = bruto - exención ($1,500 per DL 669-673/2026)
     */
    public function calcularISR(float $bruto, float $exencion, float $salarioMensual = 0.0): float
    {
        $gravado = max(0.0, $bruto - $exencion);
        if ($gravado <= 0) return 0.0;

        $salarioAnual = $salarioMensual * 12;
        $tasa = 0.0;
        foreach (self::BRACKETS_ANUALES as $b) {
            if ($salarioAnual <= $b['hasta']) {
                $tasa = $b['pct'];
                break;
            }
        }

        return $this->cc($gravado * $tasa);
    }

    /**
     * Años completos de servicio al corte (por calendario, contando el día del corte).
     * Ej.: ingreso 13-dic-2025, corte 12-dic-2026 → 1 año; ingreso 14-dic-2025 → 0 (proporcional).
     */
    public function aniosCumplidos(Carbon $ingreso, Carbon $corte): int
    {
        $fin = $corte->copy()->addDay();
        $anios = $fin->year - $ingreso->year;
        if ($fin->format("m-d") < $ingreso->format("m-d")) $anios--;
        return max(0, $anios);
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
     * Empleados que entran automáticamente en la planilla de aguinaldo:
     * - activos (activo=true en pgsql.empleados),
     * - sin desvinculación aprobada con fecha efectiva hasta el corte
     *   (a los desvinculados el aguinaldo proporcional se les paga en el finiquito),
     * - en planilla de salarios a la fecha de corte, o en honorarios por su período de prueba
     *   (los demás de honorarios prestan servicios y no tienen aguinaldo; se agregan a mano).
     */
    public function idsElegibles(Carbon $fechaCorte): array
    {
        return $this->cargarEmpleados((int) $fechaCorte->year, $fechaCorte)->pluck('id')->map(fn($i) => (int) $i)->all();
    }

    private function cargarEmpleados(int $anio, Carbon $fechaCorte, $fechaPago = null): \Illuminate\Support\Collection
    {
        $corteStr   = $fechaCorte->toDateString();

        // Última desvinculación aprobada (hasta el corte) de cada empleado
        $desv = DB::connection('rrhh')
            ->table('desvinculaciones')
            ->where('estado', 'aprobado')
            ->where('fecha_efectiva', '<=', $corteStr)
            ->selectRaw('empleado_id, MAX(fecha_efectiva) as fecha_efectiva')
            ->groupBy('empleado_id')
            ->pluck('fecha_efectiva', 'empleado_id');

        // Tipo de planilla vigente al corte: los de honorarios (sin salarios) no entran
        $tipos = DB::connection('pgsql')
            ->table('empleado_tipo_planilla as etp')
            ->join('tipo_planilla as tp', 'tp.id', '=', 'etp.tipo_planilla_id')
            ->whereIn('tp.slug', ['salarios', 'honorarios'])
            ->where(fn ($q) => $q->whereNull('etp.fecha_inicio')->orWhere('etp.fecha_inicio', '<=', $corteStr))
            ->where(fn ($q) => $q->whereNull('etp.fecha_fin')->orWhere('etp.fecha_fin', '>=', $corteStr))
            ->get(['etp.empleado_id', 'tp.slug', 'etp.fecha_inicio']);
        $conSalarios  = $tipos->where('slug', 'salarios')->pluck('empleado_id')->flip();
        $honorarios   = $tipos->where('slug', 'honorarios')->reject(fn ($t) => $conSalarios->has($t->empleado_id));

        // Los que están en honorarios por su período de prueba sí entran: su honorario
        // empezó con el período de prueba (en prueba o aprobado al corte).
        $enPrueba = DB::connection('rrhh')->table('periodos_prueba')
            ->whereIn('empleado_id', $honorarios->pluck('empleado_id')->unique()->values()->all() ?: [0])
            ->whereIn('estado', ['en_prueba', 'aprobado'])
            ->where('fecha_inicio', '<=', $corteStr)
            ->get(['empleado_id', 'fecha_inicio', 'fecha_fin_estimada'])
            ->groupBy('empleado_id');
        $porPrueba = function ($t) use ($enPrueba) {
            if (!isset($enPrueba[$t->empleado_id])) return false;
            $hIni = $t->fecha_inicio ? substr((string) $t->fecha_inicio, 0, 10) : null;
            foreach ($enPrueba[$t->empleado_id] as $p) {
                $pIni = Carbon::parse($p->fecha_inicio)->subDays(7)->toDateString();
                $pFin = $p->fecha_fin_estimada ? Carbon::parse($p->fecha_fin_estimada)->toDateString() : '9999-12-31';
                if ($hIni === null || ($hIni >= $pIni && $hIni <= $pFin)) return true;
            }
            return false;
        };
        $soloHonorarios = $honorarios->reject($porPrueba)->pluck('empleado_id')->unique()->values()->all();

        $desvinculados = collect();

        $empleados = DB::connection('pgsql')
            ->table('empleados as e')
            ->leftJoin('cargos as c', 'c.id', '=', 'e.cargo_id')
            ->leftJoin('sucursales as s', 's.id', '=', 'e.sucursal_id')
            ->leftJoin('departamentos as d', 'd.id', '=', 'e.departamento_id')
            ->where('e.activo', true)
            ->when(!empty($soloHonorarios), fn ($q) => $q->whereNotIn('e.id', $soloHonorarios))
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

        // Ingreso real: al pasar del período de prueba (honorarios) a salarios, empleados.fecha_ingreso
        // queda con la fecha de entrada a salarios; el ingreso real es el inicio del período de prueba.
        $inicioPrueba = DB::connection('rrhh')->table('periodos_prueba')
            ->whereIn('empleado_id', $empleados->pluck('id')->all() ?: [0])
            ->whereIn('estado', ['en_prueba', 'aprobado'])
            ->selectRaw('empleado_id, MIN(fecha_inicio) as ini')->groupBy('empleado_id')
            ->pluck('ini', 'empleado_id');
        // Honorario de prueba que terminó al entrar a salarios (fecha_fin = día anterior o el mismo día)
        $honPrevio = DB::connection('pgsql')->table('empleado_tipo_planilla as etp')
            ->join('tipo_planilla as tp', 'tp.id', '=', 'etp.tipo_planilla_id')
            ->where('tp.slug', 'honorarios')
            ->whereIn('etp.empleado_id', $empleados->pluck('id')->all() ?: [0])
            ->whereNotNull('etp.fecha_inicio')->whereNotNull('etp.fecha_fin')
            ->get(['etp.empleado_id', 'etp.fecha_inicio', 'etp.fecha_fin'])
            ->groupBy('empleado_id');
        foreach ($empleados as $e) {
            $ing = substr((string) $e->fecha_ingreso, 0, 10);
            $ini = isset($inicioPrueba[$e->id]) ? substr((string) $inicioPrueba[$e->id], 0, 10) : null;
            foreach ($honPrevio[$e->id] ?? [] as $h) {
                $hFin = substr((string) $h->fecha_fin, 0, 10);
                $hIni = substr((string) $h->fecha_inicio, 0, 10);
                if ($hFin >= Carbon::parse($ing)->subDays(2)->toDateString() && $hIni < $ing && (!$ini || $hIni < $ini)) {
                    $ini = $hIni;
                }
            }
            if ($ini && $ini < $ing) $e->fecha_ingreso = $ini;
        }
        $pago = $fechaPago ? substr((string) $fechaPago, 0, 10) : null;

        $empleados = $empleados
            ->filter(fn ($e) => substr((string) $e->fecha_ingreso, 0, 10) <= $corteStr)
            // Pagado antes del corte: quien ingresó el día del pago o después no estaba en la planilla pagada
            ->reject(fn ($e) => $pago && $pago < $corteStr && substr((string) $e->fecha_ingreso, 0, 10) >= $pago)
            // Desvinculado después de su ingreso actual: su proporcional va en el finiquito.
            // (Si se recontrató después de la desvinculación, sí entra.)
            ->reject(fn ($e) => isset($desv[$e->id]) && substr((string) $desv[$e->id], 0, 10) >= substr((string) $e->fecha_ingreso, 0, 10))
            ->values();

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

        $tramo = $this->determinarTramo($this->aniosCumplidos($fechaIngreso, $corteEfectivo));

        // Proporcional: sin redondeo intermedio → cc() se aplica solo al bruto final
        $diasCalculado = $tramo === 'proporcional'
            ? $diasTrabajados / 365.0 * 15.0
            : $this->diasSegunTramo($tramo, $aniosAntiguedad, $fechaIngreso, $corteEfectivo);

        $salarioBase = (float) $emp->salario_base;
        $bruto       = $this->cc($diasCalculado * ($salarioBase / 30.0));

        // ISR: tasa marginal según salario anual aplicada al gravado
        $isr = $this->calcularISR($bruto, $exencionISR, $salarioBase);

        // ISSS/AFP (posición mayoritaria: no aplican; pero si está configurado sí)
        // Para aguinaldo NO calculamos ISSS/AFP — están en la config pero no afectan el neto
        // La decisión final la toma el contador ajustando override por empleado si fuera necesario

        $pgr  = $this->descuentoProcuraduria((int) $emp->id, $bruto - $isr);
        $neto = $this->cc($bruto - $isr - $pgr);

        return [
            'descuento_procuraduria' => $pgr,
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

        // Eliminar líneas activas calculadas (se conservan las excluidas y las agregadas a mano)
        $planilla->lineas()->where('estado', 'activo')->where('manual', false)->delete();
        $idsManual = $planilla->lineas()->pluck('empleado_id')->flip();

        $empleados = $this->cargarEmpleados($anio, $fechaCorte, $planilla->fresh()->fecha_pago);

        $totalBruto = 0.0;
        $totalISR   = 0.0;
        $totalNeto  = 0.0;
        $count      = 0;

        foreach ($empleados as $emp) {
            // Saltar empleados sin salario o que ya tienen línea (manual o excluida)
            if (!$emp->salario_base || (float) $emp->salario_base <= 0) {
                continue;
            }
            if ($idsManual->has($emp->id)) {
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

        $this->totales($planilla);

        return $planilla->fresh();
    }

    /** Totales de la planilla desde sus líneas activas. */
    public function totales(PlanillaAguinaldo $planilla): void
    {
        $t = DB::connection('rrhh')->table('planilla_aguinaldo_lineas')
            ->where('planilla_aguinaldo_id', $planilla->id)->where('estado', 'activo')
            ->selectRaw('SUM(aguinaldo_bruto) b, SUM(isr_aguinaldo) i, SUM(aguinaldo_neto) n, COUNT(*) c')->first();
        $planilla->update([
            'total_bruto'     => $this->cc((float) ($t->b ?? 0)),
            'total_isr'       => $this->cc((float) ($t->i ?? 0)),
            'total_neto'      => $this->cc((float) ($t->n ?? 0)),
            'total_empleados' => (int) ($t->c ?? 0),
        ]);
    }

    /**
     * Monto de una línea: el indicado a mano o días × salario/30.
     * Devuelve [bruto, isr, neto, descuento_procuraduria].
     */
    public function montos(float $dias, float $salario, ?float $montoManual, float $exencionISR, ?int $empleadoId = null): array
    {
        $bruto = $montoManual !== null ? $this->cc($montoManual) : $this->cc($dias * ($salario / 30.0));
        $isr   = $this->calcularISR($bruto, $exencionISR, $salario);
        $pgr   = $empleadoId ? $this->descuentoProcuraduria($empleadoId, $bruto - $isr) : 0.0;
        return [$bruto, $isr, $this->cc($bruto - $isr - $pgr), $pgr];
    }

    /** Empleados con orden de Procuraduría (PGR) activa, cargados una vez por cálculo. */
    private ?array $idsPgr = null;

    /**
     * Procuraduría (PGR): se retiene el % configurado (30% por ley) del aguinaldo
     * a quien tiene orden de PGR activa a la fecha de pago, y se traslada según la orden.
     */
    public function descuentoProcuraduria(int $empleadoId, float $base): float
    {
        if ($base <= 0) return 0.0;
        if ($this->idsPgr === null) {
            $hoy = now()->toDateString();
            $this->idsPgr = DB::connection('pgsql')->table('ordenes_descuento as od')
                ->join('estados_orden_descuento as e', 'e.id', '=', 'od.estado_id')
                ->join('acreedores as a', 'a.id', '=', 'od.acreedor_id')
                ->where('e.nombre', 'Activa')
                ->where('a.nombre', 'ilike', '%procuradur%')
                ->where('od.fecha_inicio', '<=', $hoy)
                ->where(fn ($q) => $q->whereNull('od.fecha_fin')->orWhere('od.fecha_fin', '>=', $hoy))
                ->pluck('od.empleado_id')->map(fn ($i) => (int) $i)->flip()->all();
        }
        if (!isset($this->idsPgr[$empleadoId])) return 0.0;
        $pct = (float) ($this->getConfig()['aguinaldo_pct_procuraduria'] ?? 30);
        return $this->cc($base * $pct / 100);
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
        $empleados = $this->cargarEmpleados($anio, $fechaCorte, $planilla->fecha_pago);

        // Reactivar los que se excluyeron automáticamente y ahora sí entran por la regla
        $notaAuto = 'Excluido: inactivo, desvinculado o de honorarios';
        $idsElig = $empleados->pluck('id')->map(fn($i) => (int) $i)->flip();
        foreach ($planilla->lineas()->where('estado', 'excluido')->where('manual', false)->get() as $l) {
            if ($idsElig->has((int) $l->empleado_id) && str_contains((string) $l->notas, $notaAuto)) {
                $nota = trim(str_replace([' | ' . $notaAuto, $notaAuto], '', (string) $l->notas));
                $l->update(['estado' => 'activo', 'notas' => $nota !== '' ? $nota : null]);
            }
        }

        // Agregar los que no están en la planilla todavía
        foreach ($empleados as $emp) {
            if ($idsExistentes->has($emp->id)) continue;
            if (!$emp->salario_base || (float) $emp->salario_base <= 0) continue;

            $linea = $this->calcularLinea($emp, $fechaCorte, $exencionISR, $descISSSAFP);
            $linea['planilla_aguinaldo_id'] = $planilla->id;
            PlanillaAguinaldoLinea::create($linea);
        }

        // Los que ya no entran (inactivos, desvinculados, honorarios) se excluyen,
        // salvo las líneas agregadas a mano.
        $elegibles = $empleados->pluck('id')->map(fn($i) => (int) $i)->flip();
        foreach ($planilla->lineas()->where('estado', 'activo')->where('manual', false)->get() as $l) {
            if (!$elegibles->has((int) $l->empleado_id)) {
                $l->update([
                    'estado' => 'excluido',
                    'notas'  => trim(($l->notas ? $l->notas . ' | ' : '') . 'Excluido: inactivo, desvinculado o de honorarios'),
                ]);
            }
        }

        // Recalcular líneas activas: recalcula dias_calculado, tramo y montos
        // Respeta dias_override y el monto indicado a mano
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
            $tramo           = $this->determinarTramo($this->aniosCumplidos($fechaIngreso, $corteEfectivo));
            $diasCalculado   = $tramo === 'proporcional'
                ? $diasTrabajados / 365.0 * 15.0
                : $this->diasSegunTramo($tramo, $aniosAntiguedad, $fechaIngreso, $corteEfectivo);

            // Días efectivos: override del contador si existe, si no el recalculado
            $diasEfectivos = $linea->dias_override !== null
                ? (float) $linea->dias_override
                : $diasCalculado;

            $salario = (float) $linea->salario_base;
            [$bruto, $isr, $neto, $pgr] = $this->montos((float) $diasEfectivos, $salario,
                $linea->monto_manual !== null ? (float) $linea->monto_manual : null, $exencionISR, (int) $linea->empleado_id);

            $linea->update([
                'descuento_procuraduria' => $pgr,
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

        $this->totales($planilla);

        return $planilla->fresh();
    }
}
