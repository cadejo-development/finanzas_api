<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SuspensionEmpleado extends Model
{
    protected $connection = 'pgsql';
    protected $table      = 'suspensiones_empleado';

    const ESTADOS = ['activa', 'vencida', 'cancelada'];

    protected $fillable = [
        'empleado_id', 'fecha_inicio', 'fecha_fin',
        'motivo', 'documento_url', 'estado',
        'registrado_por_id', 'aud_usuario',
    ];

    protected $casts = [
        'fecha_inicio' => 'date',
        'fecha_fin'    => 'date',
    ];

    public function empleado()
    {
        return $this->belongsTo(Empleado::class);
    }
}
