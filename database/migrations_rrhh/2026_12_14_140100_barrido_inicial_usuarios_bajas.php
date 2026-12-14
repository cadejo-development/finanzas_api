<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

/**
 * Ejecución única al desplegar: corre hoy la inactivación de bajas (incluye desactivar
 * usuarios del portal de bajas anteriores) sin esperar al scheduler de las 06:00.
 */
return new class extends Migration
{
    public function up(): void
    {
        try {
            Artisan::call('rrhh:inactivar-desvinculados');
            Log::info('Barrido inicial de bajas', ['salida' => Artisan::output()]);
        } catch (\Throwable $e) {
            Log::warning('Barrido inicial de bajas falló: ' . $e->getMessage());
        }
    }

    public function down(): void {}
};
