<?php

namespace App\Models\RRHH;

use Illuminate\Database\Eloquent\Model;

class ExpedienteCertificaciones extends Model
{
    protected $connection = 'rrhh';
    protected $table      = 'expediente_certificaciones';

    protected $fillable = [
        'empleado_id',
        'constancia_medica', 'fecha_constancia_medica',
        'constancia_psicologica', 'fecha_constancia_psicologica',
        'prueba_poligrafo', 'prueba_alcohol', 'capacitado_seg',
        'fue_policia', 'num_en_inst_policial', 'fecha_rep_policia',
        'solvencia_policial', 'fecha_solvencia_policial',
        'antecedentes_penales', 'fecha_antecedentes_penales',
        'certificado_estudio_original',
        'aud_usuario',
    ];

    protected $casts = [
        'constancia_medica'            => 'boolean',
        'fecha_constancia_medica'      => 'date',
        'constancia_psicologica'       => 'boolean',
        'fecha_constancia_psicologica' => 'date',
        'prueba_poligrafo'             => 'boolean',
        'prueba_alcohol'               => 'boolean',
        'capacitado_seg'               => 'boolean',
        'fue_policia'                  => 'boolean',
        'fecha_rep_policia'            => 'date',
        'solvencia_policial'           => 'boolean',
        'fecha_solvencia_policial'     => 'date',
        'antecedentes_penales'         => 'boolean',
        'fecha_antecedentes_penales'   => 'date',
        'certificado_estudio_original' => 'boolean',
    ];
}
