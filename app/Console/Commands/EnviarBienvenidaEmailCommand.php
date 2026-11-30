<?php

namespace App\Console\Commands;

use App\Mail\RRHH\BienvenidaEmpleadoMail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class EnviarBienvenidaEmailCommand extends Command
{
    protected $signature = 'rrhh:bienvenida-email
                            {email : Correo del empleado}
                            {nombre : Nombre completo del empleado}
                            {--password= : Contraseña temporal (default: C@dejo2026)}
                            {--dry-run : Muestra los datos pero no envía}';

    protected $description = 'Envía correo de bienvenida con credenciales a un empleado nuevo';

    public function handle(): int
    {
        $email    = trim($this->argument('email'));
        $nombre   = trim($this->argument('nombre'));
        $password = $this->option('password') ?: (env('DEFAULT_EMPLOYEE_PASSWORD') ?: 'C@dejo2026');
        $portal   = rtrim(config('app.frontend_rrhh_url', 'https://www.talentohumano.cervezacadejo.com'), '/');

        if ($this->option('dry-run')) {
            $this->info("[dry-run] Bienvenida a: {$nombre} <{$email}>");
            return self::SUCCESS;
        }

        $this->info("Enviando bienvenida a: {$nombre} <{$email}>");

        $mailable = new BienvenidaEmpleadoMail(
            nombreEmpleado:  $nombre,
            emailEmpleado:   $email,
            passwordTemporal: $password,
            portalUrl:       $portal,
        );

        $estado   = 'enviado';
        $errorMsg = null;

        try {
            Mail::to($email)->send($mailable);
            $this->info('✓ Correo de bienvenida enviado.');
        } catch (\Throwable $e) {
            $estado   = 'fallido';
            $errorMsg = $e->getMessage();
            $this->error('✗ Error al enviar: ' . $e->getMessage());
        }

        try {
            DB::connection('pgsql')->table('email_logs')->insert([
                'sistema'         => 'rrhh',
                'tipo'            => 'bienvenida_empleado',
                'destinatario'    => $email,
                'asunto'          => '¡Bienvenido/a a Cadejo Brewing Company! — Tus credenciales de acceso',
                'estado'          => $estado,
                'error_mensaje'   => $errorMsg,
                'respuesta_api'   => null,
                'enviado_por'     => 'artisan:rrhh:bienvenida-email',
                'referencia_id'   => null,
                'referencia_tipo' => 'bienvenida_empleado',
                'created_at'      => now(),
            ]);
        } catch (\Throwable $e) {
            $this->warn('⚠ No se pudo registrar en email_logs: ' . $e->getMessage());
        }

        return $estado === 'enviado' ? self::SUCCESS : self::FAILURE;
    }
}
