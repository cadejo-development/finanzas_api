<?php

namespace App\Models\RRHH;

use Illuminate\Database\Eloquent\Model;

class CambioSalarial extends Model
{
    protected $connection = 'rrhh';
    protected $table = 'cambios_salariales';

    protected $fillable = [
        'empleado_id', 'solicitado_por_id', 'gerente_aprobador_id', 'tipo_aumento_id',
        'salario_anterior', 'salario_nuevo', 'porcentaje',
        'fecha_efectiva', 'justificacion', 'motivo_rechazo', 'estado',
        'aprobacion_token', 'aud_usuario', 'creado_por',
        'documento_ruta', 'documento_nombre', 'documento_mime',
        'test_notif_para',
        'gerente_resuelto_en', 'aprobado_finanzas_en', 'aplicado_en', 'aplicado_por',
    ];

    protected $casts = [
        'salario_anterior' => 'decimal:2',
        'salario_nuevo'    => 'decimal:2',
        'porcentaje'       => 'decimal:2',
        'fecha_efectiva'   => 'date',
        'gerente_resuelto_en'  => 'datetime',
        'aprobado_finanzas_en' => 'datetime',
        'aplicado_en'          => 'datetime',
    ];

    public function tipoAumento()
    {
        return $this->belongsTo(TipoAumentoSalarial::class, 'tipo_aumento_id');
    }
}
