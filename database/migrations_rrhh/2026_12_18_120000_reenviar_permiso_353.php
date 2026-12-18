<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;

/**
 * Envío único: el Día Cadejo #353 se registró antes de que los permisos propios de RRHH
 * notificaran al jefe inmediato. Se le manda al jefe asignado el correo con Aprobar/Rechazar.
 * El comando solo envía si sigue pendiente.
 */
return new class extends Migration
{
    public function up(): void
    {
        try {
            // En consola no hay request: los enlaces firmados deben apuntar al mismo host que la API
            URL::forceRootUrl('https://6mjibpgswr.us-east-2.awsapprunner.com');
            URL::forceScheme('https');
            Artisan::call('rrhh:reenviar-solicitud', ['tipo' => 'permiso', 'id' => 353]);
            Log::info('Reenvío permiso 353', ['salida' => Artisan::output()]);
        } catch (\Throwable $e) {
            Log::warning('Reenvío permiso 353 falló', ['error' => $e->getMessage()]);
        }
    }

    public function down(): void {}
};
