<?php

declare(strict_types=1);

namespace App\Services\Commerce\Notifications\Drivers;

use App\Contracts\Notifications\WhatsAppProviderInterface;
use App\DTOs\WhatsAppDeliveryResultDTO;
use App\Services\Commerce\Notifications\NormalizesPhoneE164;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Estrategia oficial para Meta Graph Cloud API v20.0 (RN-E08-03.2).
 * Utiliza plantillas transaccionales preaprobadas y retorna el identificador wamid.
 */
final class MetaCloudWhatsAppDriver implements WhatsAppProviderInterface
{
    use NormalizesPhoneE164;

    private string $apiVersion;
    private string $phoneNumberId;
    private string $accessToken;
    private string $baseUrl;

    public function __construct()
    {
        $this->apiVersion = (string) config('services.whatsapp.api_version', 'v20.0');
        $this->phoneNumberId = (string) config('services.whatsapp.phone_number_id', '');
        $this->accessToken = (string) config('services.whatsapp.access_token', '');
        $this->baseUrl = "https://graph.facebook.com/{$this->apiVersion}";
    }

    public function getDriverName(): string
    {
        return 'meta';
    }

    public function sendTextMessage(string $rawPhone, string $body): WhatsAppDeliveryResultDTO
    {
        $toE164 = $this->normalizeToE164($rawPhone);
        $endpoint = "{$this->baseUrl}/{$this->phoneNumberId}/messages";

        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $toE164,
            'type' => 'text',
            'text' => [
                'preview_url' => false,
                'body' => $body,
            ],
        ];

        return $this->dispatchToMeta($endpoint, $payload, $toE164);
    }

    public function sendTemplateMessage(
        string $rawPhone,
        string $templateName,
        array $bodyParameters,
        string $languageCode = 'es',
    ): WhatsAppDeliveryResultDTO {
        $toE164 = $this->normalizeToE164($rawPhone);
        $endpoint = "{$this->baseUrl}/{$this->phoneNumberId}/messages";

        $components = [];
        if ($bodyParameters !== []) {
            $components[] = [
                'type' => 'body',
                'parameters' => array_map(static fn (string $value): array => [
                    'type' => 'text',
                    'text' => $value,
                ], $bodyParameters),
            ];
        }

        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $toE164,
            'type' => 'template',
            'template' => [
                'name' => $templateName,
                'language' => ['code' => $languageCode],
                'components' => $components,
            ],
        ];

        return $this->dispatchToMeta($endpoint, $payload, $toE164);
    }

    public function sendDocumentMessage(
        string $rawPhone,
        string $documentUrlOrBase64,
        string $fileName,
        ?string $caption = null,
    ): WhatsAppDeliveryResultDTO {
        $toE164 = $this->normalizeToE164($rawPhone);
        $endpoint = "{$this->baseUrl}/{$this->phoneNumberId}/messages";

        $documentBlock = [
            'link' => $documentUrlOrBase64,
            'filename' => $fileName,
        ];

        if ($caption !== null && $caption !== '') {
            $documentBlock['caption'] = $caption;
        }

        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $toE164,
            'type' => 'document',
            'document' => $documentBlock,
        ];

        return $this->dispatchToMeta($endpoint, $payload, $toE164);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function dispatchToMeta(string $endpoint, array $payload, string $toE164): WhatsAppDeliveryResultDTO
    {
        $response = Http::withToken($this->accessToken)
            ->acceptJson()
            ->timeout(15)
            ->post($endpoint, $payload);

        if ($response->failed()) {
            throw new RuntimeException(
                sprintf('Meta Graph API error (%d): %s', $response->status(), $response->body()),
                $response->status()
            );
        }

        /** @var array<string, mixed> $json */
        $json = $response->json() ?? [];
        $wamid = (string) ($json['messages'][0]['id'] ?? '');

        if ($wamid === '') {
            throw new RuntimeException('Meta Graph API respondió HTTP 200 pero no retornó un identificador wamid válido.');
        }

        return new WhatsAppDeliveryResultDTO(
            success: true,
            driver: $this->getDriverName(),
            externalMessageId: $wamid,
            recipientE164: $toE164,
            status: 'sent',
            rawResponse: $json,
        );
    }
}
