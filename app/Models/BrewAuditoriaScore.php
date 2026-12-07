<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BrewAuditoriaScore extends Model
{
    protected $connection = 'compras';
    protected $table = 'brew_auditoria_scores';
    public $timestamps = false;

    protected $fillable = ['brew_auditoria_id', 'criterion_key', 'choice_index', 'points'];
}
