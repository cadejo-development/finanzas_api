<?php

namespace App\Mail\RRHH;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class BienvenidaEmpleadoMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly string $nombreEmpleado,
        public readonly string $emailEmpleado,
        public readonly string $passwordTemporal,
        public readonly string $portalUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: '¡Bienvenido/a a Cadejo Brewing Company! — Tus credenciales de acceso',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.rrhh.bienvenida-empleado',
        );
    }
}
