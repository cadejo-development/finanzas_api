<?php

namespace App\Models\RRHH;

use Illuminate\Database\Eloquent\Model;

class ExpedienteDatosPersonales extends Model
{
    protected $connection = 'rrhh';
    protected $table      = 'expediente_datos_personales';

    protected $fillable = [
        'empleado_id', 'fecha_nacimiento', 'genero', 'estado_civil',
        'nacionalidad', 'grupo_sanguineo', 'lugar_nacimiento',
        'nacimiento_municipio_id', 'profesion', 'domicilio', 'notas', 'aud_usuario',
        'nombre_padre', 'nombre_madre', 'nombre_conyuge',
        'estatura_mts', 'peso_lbs', 'senales_especiales',
        'es_discapacitado', 'tipo_discapacidad',
        'num_seguro_vida', 'num_ansp', 'fecha_titulo_ansp', 'nivel_academico',
    ];

    protected $casts = [
        'fecha_nacimiento'  => 'date',
        'fecha_titulo_ansp' => 'date',
        'es_discapacitado'  => 'boolean',
        'estatura_mts'      => 'decimal:2',
        'peso_lbs'          => 'decimal:2',
    ];
}
