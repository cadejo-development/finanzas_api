<?php

namespace App\Models\RRHH;

use Illuminate\Database\Eloquent\Model;

class Traslado extends Model
{
    protected $connection = 'rrhh';
    protected $table = 'traslados';

    protected $fillable = [
        'empleado_id', 'solicitado_por_id',
        'sucursal_origen_id', 'sucursal_origen_nombre',
        'cargo_origen_id', 'cargo_origen_nombre',
        'departamento_origen_id', 'departamento_origen_nombre',
        'sucursal_destino_id', 'sucursal_destino_nombre',
        'cargo_destino_id', 'cargo_destino_nombre',
        'departamento_destino_id', 'departamento_destino_nombre', 'plaza_destino_id',
        'fecha_efectiva', 'motivo', 'estado', 'aplicado_at', 'aud_usuario', 'creado_por',
    ];

    protected $casts = [
        'fecha_efectiva' => 'date',
        'aplicado_at'    => 'datetime',
    ];
}
