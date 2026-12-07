<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BrewAuditoriaSeguimiento extends Model
{
    protected $connection = 'compras';
    protected $table = 'brew_auditoria_seguimientos';

    protected $fillable = [
        'brew_auditoria_id', 'criterion_key',
        'fecha_inspeccion', 'resultado', 'nueva_fecha', 'notas',
    ];

    protected $casts = [
        'fecha_inspeccion' => 'date:Y-m-d',
        'nueva_fecha'      => 'date:Y-m-d',
    ];
}
