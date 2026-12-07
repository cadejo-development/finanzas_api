<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BrewAuditoriaFinding extends Model
{
    protected $connection = 'compras';
    protected $table = 'brew_auditoria_findings';

    protected $fillable = [
        'brew_auditoria_id', 'criterion_key',
        'corrective', 'owner_area', 'owner_person',
        'due_date', 'status', 'closed_at',
    ];

    protected $casts = [
        'due_date'  => 'date:Y-m-d',
        'closed_at' => 'date:Y-m-d',
    ];
}
