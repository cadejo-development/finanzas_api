<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'rrhh';

    public function up(): void
    {
        $items = [
            [
                'clave'       => 'aguinaldo_exencion_isr',
                'valor'       => '1500.00',
                'descripcion' => 'Exención ISR sobre aguinaldo (Decreto transitorio anual). Verificar DO cada año.',
            ],
            [
                'clave'       => 'aguinaldo_descuenta_isss_afp',
                'valor'       => '0',
                'descripcion' => 'Si se retiene ISSS/AFP sobre el aguinaldo (0=No, 1=Sí). Consultar con contador.',
            ],
            [
                'clave'       => 'aguinaldo_fecha_corte_dia',
                'valor'       => '12',
                'descripcion' => 'Día del mes para calcular antigüedad al corte de aguinaldo (Art. 197 CT).',
            ],
            [
                'clave'       => 'aguinaldo_fecha_corte_mes',
                'valor'       => '12',
                'descripcion' => 'Mes para calcular antigüedad al corte de aguinaldo (Art. 197 CT).',
            ],
        ];

        foreach ($items as $item) {
            $exists = DB::connection('rrhh')
                ->table('planilla_config')
                ->where('clave', $item['clave'])
                ->exists();

            if (!$exists) {
                DB::connection('rrhh')->table('planilla_config')->insert(array_merge(
                    $item,
                    ['created_at' => now(), 'updated_at' => now()]
                ));
            }
        }
    }

    public function down(): void
    {
        DB::connection('rrhh')
            ->table('planilla_config')
            ->whereIn('clave', [
                'aguinaldo_exencion_isr',
                'aguinaldo_descuenta_isss_afp',
                'aguinaldo_fecha_corte_dia',
                'aguinaldo_fecha_corte_mes',
            ])
            ->delete();
    }
};
