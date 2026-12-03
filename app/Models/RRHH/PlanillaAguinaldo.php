<?php

namespace App\Models\RRHH;

use Illuminate\Database\Eloquent\Model;

class PlanillaAguinaldo extends Model
{
    protected $connection = 'rrhh';
    protected $table      = 'planilla_aguinaldo';

    protected $fillable = [
        'anio', 'estado', 'fecha_corte', 'fecha_pago',
        'exencion_isr', 'descuenta_isss_afp',
        'total_bruto', 'total_isr', 'total_neto', 'total_empleados',
        'creado_por',
    ];

    protected $casts = [
        'fecha_corte'        => 'date',
        'fecha_pago'         => 'date',
        'exencion_isr'       => 'decimal:2',
        'descuenta_isss_afp' => 'boolean',
        'total_bruto'        => 'decimal:2',
        'total_isr'          => 'decimal:2',
        'total_neto'         => 'decimal:2',
    ];

    public function lineas()
    {
        return $this->hasMany(PlanillaAguinaldoLinea::class, 'planilla_aguinaldo_id');
    }
}
