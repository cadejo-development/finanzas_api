<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BrewKpiCatalog extends Model
{
    protected $connection = 'compras';
    protected $table = 'brew_kpi_catalog';

    protected $fillable = [
        'code', 'name', 'og_expected', 'fg_expected', 'ph_expected',
    ];

    protected $casts = [
        'og_expected' => 'float',
        'fg_expected' => 'float',
        'ph_expected' => 'float',
    ];
}
