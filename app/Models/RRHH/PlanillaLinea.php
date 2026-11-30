<?php

namespace App\Models\RRHH;

use App\Models\Empleado;
use Illuminate\Database\Eloquent\Model;

class PlanillaLinea extends Model
{
    protected $connection = 'rrhh';
    protected $table      = 'planilla_lineas';

    protected $fillable = [
        'planilla_id', 'empleado_id', 'estado',
        'salario_base', 'dias_quincena', 'dias_laborados', 'salario_proporcional',
        'afp_empleado', 'isss_empleado', 'renta', 'otros_descuentos', 'bonificaciones',
        'total_descuentos_empleado', 'salario_neto',
        'afp_patronal', 'isss_patronal', 'insaforp_patronal', 'total_patronal',
        'costo_total', 'detalle_descuentos', 'notas',
        'dias_asueto', 'salario_asueto',
        'horas_extras', 'horas_extras_override', 'monto_horas_extras',
        'horas_nocturnas', 'horas_nocturnas_override', 'monto_nocturnidades',
        'vacaciones',
        'comisiones',
        'otros_ingresos',
    ];

    protected $casts = [
        'salario_base'              => 'decimal:2',
        'dias_laborados'            => 'decimal:2',
        'salario_proporcional'      => 'decimal:2',
        'afp_empleado'              => 'decimal:2',
        'isss_empleado'             => 'decimal:2',
        'renta'                     => 'decimal:2',
        'otros_descuentos'          => 'decimal:2',
        'bonificaciones'            => 'decimal:2',
        'total_descuentos_empleado' => 'decimal:2',
        'salario_neto'              => 'decimal:2',
        'afp_patronal'              => 'decimal:2',
        'isss_patronal'             => 'decimal:2',
        'insaforp_patronal'         => 'decimal:2',
        'total_patronal'            => 'decimal:2',
        'costo_total'               => 'decimal:2',
        'detalle_descuentos'        => 'array',
        'dias_asueto'               => 'decimal:2',
        'salario_asueto'            => 'decimal:2',
        'horas_extras'              => 'decimal:2',
        'horas_extras_override'     => 'decimal:2',
        'monto_horas_extras'        => 'decimal:2',
        'horas_nocturnas'           => 'decimal:2',
        'horas_nocturnas_override'  => 'decimal:2',
        'monto_nocturnidades'       => 'decimal:2',
        'vacaciones'                => 'decimal:2',
        'comisiones'                => 'decimal:2',
        'otros_ingresos'            => 'decimal:2',
    ];

    public function planilla()
    {
        return $this->belongsTo(Planilla::class, 'planilla_id');
    }

    public function empleado()
    {
        return $this->belongsTo(Empleado::class, 'empleado_id');
    }
}
