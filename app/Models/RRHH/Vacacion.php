<?php

namespace App\Models\RRHH;

use Illuminate\Database\Eloquent\Model;

class Vacacion extends Model
{
    protected $connection = 'rrhh';
    protected $table = 'vacaciones';

    /** Días que se puede adelantar solicitud y goce antes del aniversario. */
    public const DIAS_ADELANTO = 15;

    protected $fillable = [
        'empleado_id', 'jefe_id',
        'fecha_inicio', 'fecha_fin', 'dias',
        'estado', 'observaciones', 'aud_usuario', 'creado_por',
    ];

    protected $casts = [
        'fecha_inicio' => 'date',
        'fecha_fin'    => 'date',
        'dias'         => 'decimal:1',
    ];

    protected static function booted(): void
    {
        // Vacación creada directamente como aprobada (ej: admin aprueba para un subordinado)
        static::created(function (self $v) {
            if ($v->estado === 'aprobado') {
                self::ajustarSaldo($v->empleado_id, (float) $v->dias);
            }
        });

        // Transición a aprobado desde cualquier otro estado, por cualquier código
        static::updated(function (self $v) {
            if ($v->wasChanged('estado')
                && $v->estado === 'aprobado'
                && $v->getOriginal('estado') !== 'aprobado') {
                self::ajustarSaldo($v->empleado_id, (float) $v->dias);
            }
        });
    }

    /**
     * Días usados en el período de vacaciones vigente de cada empleado.
     * El período va de aniversario a aniversario según la fecha de ingreso
     * (ej. ingreso 08/08/2024 → período actual 08/08/2026–07/08/2027).
     * Una vacación cuenta en el período donde empieza, así no se juntan dos períodos.
     * Se permite adelantar solicitud y goce hasta 15 días antes del aniversario:
     * lo que empieza en esos 15 días cuenta en el período nuevo.
     *
     * @param  array<int>  $empleadoIds
     * @return array<int, array{inicio: ?string, fin: ?string, usados: float, programados: float}>
     */
    public static function usadosPeriodoVigente(array $empleadoIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $empleadoIds)));
        if (!$ids) return [];
        $tz  = 'America/El_Salvador';
        $hoy = \Carbon\Carbon::now($tz)->startOfDay();
        $ingresos = \Illuminate\Support\Facades\DB::connection('pgsql')->table('empleados')
            ->whereIn('id', $ids)->pluck('fecha_ingreso', 'id');

        $out = [];
        $rangos = [];
        foreach ($ids as $id) {
            $fi = $ingresos[$id] ?? null;
            if (!$fi) { $out[$id] = ['inicio' => null, 'fin' => null, 'usados' => 0.0, 'programados' => 0.0]; continue; }
            $p = self::periodoDe(\Carbon\Carbon::parse($fi, $tz)->startOfDay(), $hoy);
            $rangos[$id] = [$p['desde'], $p['hasta']];
            $out[$id] = ['inicio' => $p['inicio'], 'fin' => $p['fin'], 'usados' => 0.0, 'programados' => 0.0];
        }
        if ($rangos) {
            $minIni = min(array_column($rangos, 0));
            $rows = self::whereIn('empleado_id', array_keys($rangos))
                ->where('estado', 'aprobado')
                ->where('fecha_inicio', '>=', $minIni)
                ->get(['empleado_id', 'fecha_inicio', 'dias']);
            foreach ($rows as $r) {
                [$i, $f] = $rangos[(int) $r->empleado_id];
                $d = $r->fecha_inicio->toDateString();
                if ($d >= $i && $d <= $f) $out[(int) $r->empleado_id][$d > $hoy->toDateString() ? 'programados' : 'usados'] += (float) $r->dias;
            }
        }
        return $out;
    }

    /**
     * Período al que pertenece una vacación que empieza en $fecha.
     * inicio/fin = aniversario a aniversario; desde/hasta = ventana de conteo
     * (15 días antes del aniversario hasta 15 días antes del siguiente).
     * derecho_desde = primer día en que puede empezar a gozar (aniv. 1 − 15 días).
     */
    public static function periodoDe(\Carbon\Carbon $ingreso, \Carbon\Carbon $fecha): array
    {
        $ing = $ingreso->copy()->startOfDay();
        $ref = $fecha->copy()->startOfDay()->addDays(self::DIAS_ADELANTO);
        $ini = $ing->copy()->year($ref->year);
        if ($ini->gt($ref)) $ini->subYear();
        if ($ini->lt($ing)) $ini = $ing->copy();
        $desde = $ini->equalTo($ing) ? $ing->copy() : $ini->copy()->subDays(self::DIAS_ADELANTO);
        return [
            'inicio' => $ini->toDateString(),
            'fin'    => $ini->copy()->addYear()->subDay()->toDateString(),
            'desde'  => $desde->toDateString(),
            'hasta'  => $ini->copy()->addYear()->subDays(self::DIAS_ADELANTO + 1)->toDateString(),
            'derecho_desde' => $ing->copy()->addYear()->subDays(self::DIAS_ADELANTO)->toDateString(),
        ];
    }

    /**
     * Valida que la vacación quepa en el saldo de SU período (según la fecha de inicio).
     * Cuenta aprobadas y pendientes del mismo período. Devuelve el mensaje de error o null.
     */
    public static function validarSaldo(int $empleadoId, string $fechaInicio, float $dias, ?int $exceptId = null): ?string
    {
        $tz = 'America/El_Salvador';
        $fi = \Illuminate\Support\Facades\DB::connection('pgsql')->table('empleados')->where('id', $empleadoId)->value('fecha_ingreso');
        if (!$fi) return null;
        $fecha = \Carbon\Carbon::parse($fechaInicio, $tz)->startOfDay();
        $p = self::periodoDe(\Carbon\Carbon::parse($fi, $tz), $fecha);
        $fmt = fn ($d) => \Carbon\Carbon::parse($d)->format('d/m/Y');
        if ($fecha->toDateString() < $p['derecho_desde']) {
            return 'Todavía no tiene derecho a vacaciones: puede tomarlas desde el ' . $fmt($p['derecho_desde']) . ' (15 días antes de cumplir 1 año).';
        }
        $q = self::where('empleado_id', $empleadoId)->whereIn('estado', ['aprobado', 'pendiente'])
            ->whereBetween('fecha_inicio', [$p['desde'], $p['hasta']]);
        if ($exceptId) $q->where('id', '<>', $exceptId);
        $ocupados = (float) $q->sum('dias');
        $acum = (float) (SaldoVacaciones::where('empleado_id', $empleadoId)->orderByDesc('anio')->value('dias_acumulados') ?? 0);
        $derecho = 15 + $acum;
        if ($ocupados + $dias > $derecho + 0.001) {
            $quedan = max(0, $derecho - $ocupados);
            return 'Excede el saldo del período ' . $fmt($p['inicio']) . ' – ' . $fmt($p['fin'])
                . ': ya tiene ' . rtrim(rtrim(number_format($ocupados, 1), '0'), '.') . ' días aprobados o pendientes y le quedan '
                . rtrim(rtrim(number_format($quedan, 1), '0'), '.') . '.';
        }
        return null;
    }

    private static function ajustarSaldo(int $empleadoId, float $dias): void
    {
        $saldo = SaldoVacaciones::firstOrCreate(
            ['empleado_id' => $empleadoId, 'anio' => now()->year],
            ['dias_disponibles' => 15, 'dias_usados' => 0, 'dias_acumulados' => 0]
        );
        $saldo->increment('dias_usados', $dias);
    }
}
