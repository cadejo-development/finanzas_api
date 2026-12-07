<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BrewAuditoria extends Model
{
    protected $connection = 'compras';
    protected $table = 'brew_auditorias';

    protected $fillable = ['ubicacion', 'fecha', 'auditor', 'responsable'];

    protected $casts = ['fecha' => 'date:Y-m-d'];

    protected function serializeDate(\DateTimeInterface $date): string
    {
        return $date->format('Y-m-d');
    }

    public function scores()
    {
        return $this->hasMany(BrewAuditoriaScore::class, 'brew_auditoria_id');
    }

    public function findings()
    {
        return $this->hasMany(BrewAuditoriaFinding::class, 'brew_auditoria_id');
    }

    public function seguimientos()
    {
        return $this->hasMany(BrewAuditoriaSeguimiento::class, 'brew_auditoria_id')
                    ->orderBy('fecha_inspeccion');
    }
}
