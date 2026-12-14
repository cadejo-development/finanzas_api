<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BrewKpiRecord extends Model
{
    protected $connection = 'compras';
    protected $table = 'brew_kpi_records';

    protected $fillable = [
        'brew_lote_id', 'lot_code', 'year', 'exit_month', 'style', 'yeast',
        'og', 'og_expected', 'fg', 'fg_expected', 'ph', 'ph_expected',
        'tasting', 'attenuation', 'abv',
        'score_og', 'score_fg', 'score_ph', 'score_tasting', 'total',
    ];

    protected $casts = [
        'year' => 'integer',
        'og' => 'float',
        'og_expected' => 'float',
        'fg' => 'float',
        'fg_expected' => 'float',
        'ph' => 'float',
        'ph_expected' => 'float',
        'tasting' => 'float',
        'attenuation' => 'float',
        'abv' => 'float',
        'score_og' => 'float',
        'score_fg' => 'float',
        'score_ph' => 'float',
        'score_tasting' => 'float',
        'total' => 'float',
    ];

    public function lote()
    {
        return $this->belongsTo(BrewLote::class, 'brew_lote_id');
    }
}
