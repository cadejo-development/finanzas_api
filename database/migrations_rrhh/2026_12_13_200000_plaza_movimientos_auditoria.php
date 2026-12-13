<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reglas:
 *  1. Un empleado inactivo no puede mantener una plaza ocupada.
 *  2. Los movimientos conservan historial, fecha efectiva y usuario responsable.
 */
return new class extends Migration
{
    public function up(): void
    {
        $pg = Schema::connection('pgsql');

        if ($pg->hasTable('plaza_historial') && !$pg->hasColumn('plaza_historial', 'cerrado_por')) {
            $pg->table('plaza_historial', function (Blueprint $t) {
                $t->string('cerrado_por', 150)->nullable();   // quién registró la salida
                $t->timestamp('cerrado_en')->nullable();      // cuándo se registró (la fecha efectiva es fecha_fin)
            });
        }

        // Bitácora de cambios de la plaza (departamento, puesto, código, tipo, fecha fin, activa)
        if (!$pg->hasTable('plaza_cambios')) {
            $pg->create('plaza_cambios', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('plaza_id');
                $t->string('campo', 40);
                $t->text('antes')->nullable();
                $t->text('despues')->nullable();
                $t->date('fecha_efectiva');
                $t->string('usuario', 150)->nullable();
                $t->text('notas')->nullable();
                $t->timestamps();
                $t->index('plaza_id');
            });
        }

        // Limpieza: empleados inactivos que aún tienen plaza
        $rows = DB::connection('pgsql')->table('empleados')
            ->where('activo', false)->whereNotNull('plaza_id')
            ->get(['id', 'plaza_id', 'updated_at']);
        foreach ($rows as $r) {
            $fecha = $r->updated_at ? substr((string) $r->updated_at, 0, 10) : now()->toDateString();
            DB::connection('pgsql')->table('plaza_historial')
                ->where('plaza_id', $r->plaza_id)->where('empleado_id', $r->id)->whereNull('fecha_fin')
                ->update(['fecha_fin' => $fecha, 'motivo_salida' => 'baja', 'cerrado_por' => 'sistema:regla-inactivo-sin-plaza',
                          'cerrado_en' => now(), 'updated_at' => now()]);
            DB::connection('pgsql')->table('empleados')->where('id', $r->id)->update(['plaza_id' => null]);
            try { DB::connection('rrhh')->table('empleados')->where('id', $r->id)->update(['plaza_id' => null]); } catch (\Throwable) {}
            $otros = DB::connection('pgsql')->table('empleados')->where('plaza_id', $r->plaza_id)->where('activo', true)->count();
            if ($otros === 0) {
                DB::connection('pgsql')->table('plazas')->where('id', $r->plaza_id)->update(['estado' => 'vacante', 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        Schema::connection('pgsql')->dropIfExists('plaza_cambios');
    }
};
