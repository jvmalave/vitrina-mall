<?php

declare(strict_types=1);

namespace App\Mail\Auth;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

final class PasswordChangePinMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly string $userName,
        public readonly string $pin,
        public readonly string $storeName,
        public readonly string $expiresAtUtc,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: sprintf('[%s] Código de verificación para cambio de contraseña', $this->storeName),
        );
    }

    public function content(): Content
    {
        $html = sprintf(
            '<div style="font-family: Arial, sans-serif; max-width: 520px; margin: 0 auto; color: #1f2937;">'
            . '<h2 style="color: #111827;">Verificación de Seguridad — %s</h2>'
            . '<p>Hola, <strong>%s</strong>:</p>'
            . '<p>Recibimos una solicitud para actualizar la contraseña de tu cuenta administrativa. Utiliza el siguiente PIN numérico de 6 dígitos para confirmar la operación:</p>'
            . '<div style="background: #f3f4f6; border-radius: 8px; padding: 16px; text-align: center; margin: 20px 0;">'
            . '<span style="font-size: 28px; font-weight: bold; letter-spacing: 6px; color: #111827;">%s</span>'
            . '</div>'
            . '<p style="font-size: 13px; color: #4b5563;">Este código es de un solo uso y expirará exactamente a las <strong>%s UTC</strong> (15 minutos).</p>'
            . '<p style="font-size: 12px; color: #6b7280;">Si no solicitaste este cambio, ignora este mensaje y mantén tu contraseña actual.</p>'
            . '</div>',
            e($this->storeName),
            e($this->userName),
            e($this->pin),
            e($this->expiresAtUtc)
        );

        return new Content(
            htmlString: $html,
        );
    }
}
