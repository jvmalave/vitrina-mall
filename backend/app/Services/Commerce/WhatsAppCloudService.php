<?php

declare(strict_types=1);

namespace App\Services\Commerce;

use App\Services\Commerce\Notifications\Drivers\MetaCloudWhatsAppDriver;
use App\Services\Commerce\Notifications\NormalizesPhoneE164;

/**
 * Fachada de compatibilidad retroactiva sobre MetaCloudWhatsAppDriver.
 * Preserva la firma histórica sendTemplateMessage(): array{wamid: string, recipient: string}
 * para pruebas y consumidores legados de Meta Graph API v20.0.
 */
class WhatsAppCloudService
{
    use NormalizesPhoneE164;

    public function __construct(
        private readonly MetaCloudWhatsAppDriver $driver = new MetaCloudWhatsAppDriver(),
    ) {}

    /**
     * @param array<int, string> $bodyParameters
     * @return array{wamid: string, recipient: string}
     */
    public function sendTemplateMessage(
        string $rawPhone,
        string $templateName,
        array $bodyParameters,
        string $languageCode = 'es',
    ): array {
        $result = $this->driver->sendTemplateMessage(
            rawPhone: $rawPhone,
            templateName: $templateName,
            bodyParameters: $bodyParameters,
            languageCode: $languageCode,
        );

        return [
            'wamid' => $result->externalMessageId,
            'recipient' => $result->recipientE164,
        ];
    }
}
