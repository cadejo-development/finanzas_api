<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'rrhh';

    public function up(): void
    {
        $ahora = now();
        $rows = [
            [
                'clave'       => 'ipsfa_empleado_porcentaje',
                'valor'       => 6.00,
                'descripcion' => 'Porcentaje IPSFA descontado al empleado (6.0%)',
                'created_at'  => $ahora,
                'updated_at'  => $ahora,
            ],
            [
                'clave'       => 'ipsfa_patronal_porcentaje',
                'valor'       => 6.00,
                'descripcion' => 'Porcentaje IPSFA aporte patronal (6.0%)',
                'created_at'  => $ahora,
                'updated_at'  => $ahora,
            ],
        ];

        foreach ($rows as $row) {
            DB::connection('rrhh')
                ->table('planilla_config')
                ->updateOrInsert(['clave' => $row['clave']], $row);
        }
    }

    public function down(): void
    {
        DB::connection('rrhh')
            ->table('planilla_config')
            ->whereIn('clave', ['ipsfa_empleado_porcentaje', 'ipsfa_patronal_porcentaje'])
            ->delete();
    }
};
