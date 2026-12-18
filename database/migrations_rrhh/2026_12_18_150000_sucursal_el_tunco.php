<?php

use App\Services\RRHH\SucursalUnidadService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * La unidad RESTAURANTE EL TUNCO se creó en el organigrama sin sucursal:
 * se crea la sucursal, se liga a la unidad y su gente pasa a esa sucursal.
 */
return new class extends Migration
{
    public function up(): void
    {
        try {
            $dep = DB::connection('pgsql')->table('departamentos')->where('codigo', 'RES_TUN')->where('activo', true)->first();
            if (! $dep) return;
            if (! $dep->sucursal_id) {
                $sid = SucursalUnidadService::crearParaUnidad($dep->nombre, $dep->codigo, $dep->parent_id, 'sistema');
                DB::connection('pgsql')->table('departamentos')->where('id', $dep->id)->update(['sucursal_id' => $sid, 'updated_at' => now()]);
            }
            $movidos = SucursalUnidadService::sincronizarColaboradores((int) $dep->id);
            Log::info('El Tunco: colaboradores pasados a la sucursal: ' . implode(',', $movidos));
        } catch (\Throwable $e) {
            Log::error('Migración sucursal El Tunco: ' . $e->getMessage());
            throw $e;
        }
    }

    public function down(): void {}
};
