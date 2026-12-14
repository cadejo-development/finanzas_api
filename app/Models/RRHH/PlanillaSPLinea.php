<?php

namespace App\Models\RRHH;

use Illuminate\Database\Eloquent\Model;

class PlanillaSPLinea extends Model
{
    protected $connection = 'rrhh';
    protected $table      = 'planilla_sp_lineas';

    protected $fillable = [
        'planilla_sp_id', 'empleado_id', 'nombre', 'nit', 'descripcion_servicio',
        'dias_periodo', 'dias_permiso', 'dias_incapacidad', 'dias_trabajados',
        'salario_base', 'monto_honorario',
        'hrs_ext_diurnas', 'hrs_nocturnas', 'hrs_feriadas',
        'monto_hrs_ext', 'monto_hrs_noc', 'monto_hrs_fer',
        'total_ingresos',
        'retencion_isr', 'liquido', 'notas', 'horas_brilo',
    ];

    protected $casts = [
        'salario_base'     => 'decimal:2',
        'monto_honorario'  => 'decimal:2',
        'hrs_ext_diurnas'  => 'decimal:2',
        'hrs_nocturnas'    => 'decimal:2',
        'hrs_feriadas'     => 'decimal:2',
        'monto_hrs_ext'    => 'decimal:2',
        'monto_hrs_noc'    => 'decimal:2',
        'monto_hrs_fer'    => 'decimal:2',
        'total_ingresos'   => 'decimal:2',
        'retencion_isr'    => 'decimal:2',
        'liquido'          => 'decimal:2',
    ];

    public function planilla()
    {
        return $this->belongsTo(PlanillaSP::class, 'planilla_sp_id');
    }
}
