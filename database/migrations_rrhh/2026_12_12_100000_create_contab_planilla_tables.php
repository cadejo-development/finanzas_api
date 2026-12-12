<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Configuración contable de planillas (partida para importar en BRILO):
 *  - contab_cuentas: cuenta por concepto (gasto, retenciones, cuotas patronales, por pagar).
 *  - contab_ceco_departamento: centro / sub-centro de costo de BRILO por departamento.
 *  - contab_cuenta_acreedor: cuenta por acreedor de órdenes de descuento.
 */
return new class extends Migration
{
    public function getConnection(): string { return 'rrhh'; }

    public function up(): void
    {
        $s = Schema::connection('rrhh');

        if (!$s->hasTable('contab_cuentas')) {
            $s->create('contab_cuentas', function (Blueprint $t) {
                $t->id();
                $t->string('clave', 60)->unique();
                $t->string('grupo', 40);
                $t->string('nombre', 150);
                $t->string('cuenta', 50)->nullable();
                $t->unsignedSmallInteger('orden')->default(0);
                $t->timestamps();
            });

            $rows = [
                // Gasto (debe, por centro de costo)
                ['gasto', 'gasto_salarios',       'Sueldos y salarios (incluye asuetos)',      '43010126'],
                ['gasto', 'gasto_bonificaciones', 'Bonificaciones',                            '43010126'],
                ['gasto', 'gasto_horas_extras',   'Horas extras y nocturnidad',                '43010150'],
                ['gasto', 'gasto_vacaciones',     'Vacaciones',                                '43010133'],
                ['gasto', 'gasto_comisiones',     'Comisiones',                                '43010135'],
                ['gasto', 'gasto_indemnizacion',  'Indemnización y compensaciones (liquidación)', '43010134'],
                ['gasto', 'gasto_aguinaldo',      'Aguinaldos',                                '43010173'],
                ['gasto', 'gasto_q25',            'Quincena 25',                               '43010180'],
                ['gasto', 'gasto_honorarios',     'Honorarios profesionales',                  '43010127'],
                ['gasto', 'gasto_pat_isss',       'Cuota patronal ISSS (gasto)',               '43010146'],
                ['gasto', 'gasto_pat_crecer',     'Cuota patronal AFP Crecer (gasto)',         '43010147'],
                ['gasto', 'gasto_pat_confia',     'Cuota patronal AFP Confía (gasto)',         '43010148'],
                ['gasto', 'gasto_pat_ipsfa',      'Cuota patronal IPSFA (gasto)',              '43010149'],
                ['gasto', 'gasto_pat_incaf',      'Cuota INCAF (gasto)',                       '43010151'],
                // Retenciones al empleado (haber)
                ['retencion', 'ret_isss',          'Cotización ISSS',                          '21090201'],
                ['retencion', 'ret_crecer',        'Cotización AFP Crecer',                    '21090202'],
                ['retencion', 'ret_confia',        'Cotización AFP Confía',                    '21090203'],
                ['retencion', 'ret_ipsfa',         'Cotización IPSFA',                         '21090204'],
                ['retencion', 'ret_renta',         'Retención ISR personal permanente',        '210401'],
                ['retencion', 'ret_renta_eventual','Retención ISR personal eventual (honorarios)', '210402'],
                ['retencion', 'ret_otros_desc',    'Descuentos sin acreedor configurado (anticipos/préstamos a empleados)', '11020202'],
                // Cuotas patronales por pagar (haber)
                ['patronal', 'pat_isss',   'Cuota patronal ISSS por pagar',        '21090301'],
                ['patronal', 'pat_crecer', 'Cuota patronal AFP Crecer por pagar',  '21090302'],
                ['patronal', 'pat_confia', 'Cuota patronal AFP Confía por pagar',  '21090303'],
                ['patronal', 'pat_ipsfa',  'Cuota patronal IPSFA por pagar',       '21090304'],
                ['patronal', 'pat_incaf',  'Cuota patronal INCAF por pagar',       '21090305'],
                // Por pagar (haber)
                ['pagar', 'pagar_salarios',       'Sueldos y comisiones por pagar',  '2109010101'],
                ['pagar', 'pagar_indemnizacion',  'Compensaciones por pagar (liquidaciones)', '22030101'],
                ['pagar', 'pagar_vacaciones',     'Vacaciones por pagar',            '2109010102'],
                ['pagar', 'pagar_aguinaldo',      'Aguinaldos por pagar',            '2109010103'],
                ['pagar', 'pagar_propinas',       'Propinas por pagar a empleados',  '2109010106'],
                ['pagar', 'pagar_q25',            'Quincena 25 por pagar',           '2109010108'],
                // Datos de la partida en BRILO
                ['partida', 'tipo_partida',       'Código tipo de partida en BRILO', null],
            ];
            $now = now();
            foreach ($rows as $i => [$g, $k, $n, $c]) {
                DB::connection('rrhh')->table('contab_cuentas')->insert([
                    'clave' => $k, 'grupo' => $g, 'nombre' => $n, 'cuenta' => $c, 'orden' => $i,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        if (!$s->hasTable('contab_ceco_departamento')) {
            $s->create('contab_ceco_departamento', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('departamento_id')->unique();
                $t->string('ceco', 50)->nullable();
                $t->string('subceco', 50)->nullable();
                $t->timestamps();
            });
        }

        if (!$s->hasTable('contab_cuenta_acreedor')) {
            $s->create('contab_cuenta_acreedor', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('acreedor_id')->unique();
                $t->string('cuenta', 50)->nullable();
                $t->string('ceco', 50)->nullable();
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        $s = Schema::connection('rrhh');
        $s->dropIfExists('contab_cuenta_acreedor');
        $s->dropIfExists('contab_ceco_departamento');
        $s->dropIfExists('contab_cuentas');
    }
};
