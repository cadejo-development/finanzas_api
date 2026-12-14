<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Forma de pago con cheque (la marca solo RRHH). Quien la tiene activa sale del archivo
 * del banco y no necesita cuenta bancaria; a los demás la cuenta les es obligatoria.
 */
return new class extends Migration
{
    protected $connection = 'rrhh';

    public function up(): void
    {
        if (!Schema::connection('rrhh')->hasTable('empleado_pago_cheque')) {
            Schema::connection('rrhh')->create('empleado_pago_cheque', function (Blueprint $t) {
                $t->id();
                $t->bigInteger('empleado_id')->unique();
                $t->boolean('activo')->default(true);
                $t->string('motivo', 255)->nullable();
                $t->string('marcado_por', 150)->nullable();
                $t->timestamp('marcado_en')->nullable();
                $t->string('desmarcado_por', 150)->nullable();
                $t->timestamp('desmarcado_en')->nullable();
                $t->timestamps();
            });
        }

        // Los que ya se pagan con cheque en BRILO
        try {
            $ids = DB::connection('pgsql')->table('empleados')->whereIn('codigo', ['1010', '1811'])->pluck('id');
            foreach ($ids as $id) {
                DB::connection('rrhh')->table('empleado_pago_cheque')->insertOrIgnore([
                    'empleado_id' => $id, 'activo' => true, 'motivo' => 'Pago con cheque (vigente en BRILO)',
                    'marcado_por' => 'migracion', 'marcado_en' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        } catch (\Throwable $e) {
            // sin acceso a core: se marcan desde el expediente
        }
    }

    public function down(): void
    {
        Schema::connection('rrhh')->dropIfExists('empleado_pago_cheque');
    }
};
