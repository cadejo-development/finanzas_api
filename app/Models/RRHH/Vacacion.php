<?php

namespace App\Models\RRHH;

use Illuminate\Database\Eloquent\Model;

class Vacacion extends Model
{
    protected $connection = 'rrhh';
    protected $table = 'vacaciones';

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
     *
     * @param  array<int>  $empleadoIds
     * @return array<int, array{inicio: ?string, fin: ?string, usados: float}>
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
            if (!$fi) { $out[$id] = ['inicio' => null, 'fin' => null, 'usados' => 0.0]; continue; }
            $ing = \Carbon\Carbon::parse($fi, $tz)->startOfDay();
            $ini = $ing->copy()->year($hoy->year);
            if ($ini->gt($hoy)) $ini->subYear();
            if ($ini->lt($ing)) $ini = $ing->copy();
            $fin = $ini->copy()->addYear()->subDay();
            $rangos[$id] = [$ini->toDateString(), $fin->toDateString()];
            $out[$id] = ['inicio' => $ini->toDateString(), 'fin' => $fin->toDateString(), 'usados' => 0.0];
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
                if ($d >= $i && $d <= $f) $out[(int) $r->empleado_id]['usados'] += (float) $r->dias;
            }
        }
        return $out;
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
