<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BrewTastingBotella extends Model
{
    protected $connection = 'compras';
    protected $table = 'brew_tasting_botella';

    protected $fillable = [
        'brew_lote_id', 'hito', 'pasteurizacion', 'almacenamiento',
        'fecha_cata', 'catador',
        'cuerpo', 'co2', 'textura',
        'claridad', 'espuma',
        'aroma_lupulo', 'aroma_ferm',
        'dulce', 'acido', 'amargo', 'frescura', 'sabor_ferm',
        'venta', 'nota_general',
    ];

    protected $casts = ['fecha_cata' => 'date:Y-m-d'];

    public function lote()
    {
        return $this->belongsTo(BrewLote::class, 'brew_lote_id');
    }

    public function offFlavors()
    {
        return $this->hasMany(BrewTastingOffFlavor::class, 'brew_tasting_botella_id');
    }
}
