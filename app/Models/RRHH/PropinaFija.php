<?php

namespace App\Models\RRHH;

use Illuminate\Database\Eloquent\Model;

/** Propina fija mensual para una plaza o una persona (la de persona tiene prioridad). Se resta de la bolsa. */
class PropinaFija extends Model
{
    protected $connection = 'rrhh';
    protected $table = 'propina_fijas';
    protected $fillable = [
        'plaza_id', 'empleado_id', 'monto_mensual', 'fecha_desde', 'fecha_hasta',
        'activo', 'motivo', 'registrado_por',
    ];
    protected $casts = [
        'monto_mensual' => 'decimal:2',
        'fecha_desde'   => 'date',
        'fecha_hasta'   => 'date',
        'activo'        => 'boolean',
    ];
}
