<?php

declare(strict_types=1);

namespace App\Jobs\Auth;

use App\Mail\Auth\PasswordChangePinMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Job asíncrono en Redis encargado de enviar el PIN de verificación de 6 dígitos
 * sin bloquear el hilo de respuesta HTTP (Regla de Oro #4).
 */
final class SendPasswordChangePinEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(
        public readonly string $recipientEmail,
        public readonly string $userName,
        public readonly string $pin,
        public readonly string $storeName,
        public readonly string $expiresAtUtc,
    ) {}

    public function handle(): void
    {
        Mail::to($this->recipientEmail)->send(
            new PasswordChangePinMail(
                userName: $this->userName,
                pin: $this->pin,
                storeName: $this->storeName,
                expiresAtUtc: $this->expiresAtUtc,
            )
        );

        Log::info('[Auth] PIN de verificación de cambio de contraseña despachado.', [
            'email' => $this->recipientEmail,
            'store' => $this->storeName,
        ]);
    }
}
