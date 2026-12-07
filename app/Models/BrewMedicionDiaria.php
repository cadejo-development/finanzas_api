<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BrewMedicionDiaria extends Model
{
    protected $connection = 'compras';
    protected $table = 'brew_mediciones_diarias';

    protected $fillable = [
        'fecha', 'agua', 'diesel', 'diesel_recarga',
        'glicol_inicial', 'glicol_final', 'cuarto_frio',
        'co2_ini_t1', 'co2_ini_t2', 'co2_fin_t1', 'co2_fin_t2',
        'co2_t1_recarga', 'co2_t2_recarga',
        'ph_antes', 'ph_despues', 'cloro_antes', 'cloro_despues',
        'registrado_por',
    ];

    protected $casts = [
        'fecha'          => 'date:Y-m-d',
        'diesel_recarga' => 'boolean',
        'co2_t1_recarga' => 'boolean',
        'co2_t2_recarga' => 'boolean',
    ];

    protected function serializeDate(\DateTimeInterface $date): string
    {
        return $date->format('Y-m-d');
    }
}
