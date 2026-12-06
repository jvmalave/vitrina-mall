<?php

declare(strict_types=1);

namespace App\DTOs;

/**
 * Objeto de transferencia inmutable que estandariza la respuesta de cualquier
 * proveedor de mensajería WhatsApp (Evolution API o Meta Cloud API) para su
 * registro uniforme en tenant_{uuid}.notification_logs (RN-E08-03.2).
 */
final readonly class WhatsAppDeliveryResultDTO
{
    /**
     * @param array<string, mixed> $rawResponse
     */
    public function __construct(
        public bool $success,
        public string $driver,
        public string $externalMessageId,
        public string $recipientE164,
        public string $status = 'sent',
        public ?string $errorMessage = null,
        public array $rawResponse = [],
    ) {}
}
