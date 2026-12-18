<?php

namespace App\Models\RRHH;

use Illuminate\Database\Eloquent\Model;

class PropinaConfigSucursal extends Model
{
    protected $connection = 'rrhh';
    protected $table = 'propina_config_sucursal';

    protected $fillable = [
        'sucursal_id', 'nombre_grupo',
        'pct_propina_sobre_venta', 'pct_distribucion_empleados', 'monto_fijo_mensual',
        'dias_quincena_1', 'dias_quincena_2',
        'activa', 'notas',
        'puntos_tabla', 'escalon_venta', 'pct_piso', 'quincenas_piso',
    ];

    protected $casts = [
        'pct_propina_sobre_venta'     => 'decimal:4',
        'pct_distribucion_empleados'  => 'decimal:4',
        'activa'                      => 'boolean',
    ];
}
