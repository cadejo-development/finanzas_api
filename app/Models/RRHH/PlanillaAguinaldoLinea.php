<?php

namespace App\Models\RRHH;

use App\Models\Empleado;
use Illuminate\Database\Eloquent\Model;

class PlanillaAguinaldoLinea extends Model
{
    protected $connection = 'rrhh';
    protected $table      = 'planilla_aguinaldo_lineas';

    protected $fillable = [
        'planilla_aguinaldo_id', 'empleado_id', 'estado',
        'fecha_ingreso', 'fecha_desvinculacion',
        'anios_antiguedad', 'tramo',
        'dias_calculado', 'dias_override',
        'salario_base', 'aguinaldo_bruto', 'isr_aguinaldo', 'aguinaldo_neto',
        'notas', 'override_por', 'manual', 'monto_manual', 'descuento_procuraduria',
    ];

    protected $casts = [
        'fecha_ingreso'       => 'date',
        'fecha_desvinculacion'=> 'date',
        'anios_antiguedad'    => 'decimal:4',
        'dias_calculado'      => 'decimal:4',
        'dias_override'       => 'decimal:4',
        'salario_base'        => 'decimal:2',
        'aguinaldo_bruto'     => 'decimal:2',
        'isr_aguinaldo'       => 'decimal:2',
        'aguinaldo_neto'      => 'decimal:2',
        'monto_manual'        => 'decimal:2',
        'descuento_procuraduria' => 'decimal:2',
        'manual'              => 'boolean',
    ];

    public function planilla()
    {
        return $this->belongsTo(PlanillaAguinaldo::class, 'planilla_aguinaldo_id');
    }

    public function empleado()
    {
        return $this->belongsTo(Empleado::class, 'empleado_id');
    }

    /** Días efectivos a usar: override si existe, si no el calculado. */
    public function getDiasAttribute(): float
    {
        return $this->dias_override !== null
            ? (float) $this->dias_override
            : (float) $this->dias_calculado;
    }
}
