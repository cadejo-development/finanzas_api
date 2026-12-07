<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BrewTastingOffFlavor extends Model
{
    protected $connection = 'compras';
    protected $table = 'brew_tasting_off_flavors';
    public $timestamps = false;

    protected $fillable = ['brew_tasting_botella_id', 'origen', 'off_flavor'];
}
