<?php

declare(strict_types=1);

namespace App\Services\Commerce\Notifications\Drivers;

use App\Contracts\Notifications\WhatsAppProviderInterface;
use App\DTOs\WhatsAppDeliveryResultDTO;
use App\Services\Commerce\Notifications\NormalizesPhoneE164;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Estrategia para Evolution API v2 (pasarela WhatsApp conectada en red interna Docker).
 * Permite entrega real inmediata a dispositivos móviles sin bloqueos comerciales de portafolio.
 */
final class EvolutionApiWhatsAppDriver implements WhatsAppProviderInterface
{
    use NormalizesPhoneE164;

    private string $baseUrl;
    private string $apiKey;
    private string $instanceName;
    private int $timeout;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) config('services.whatsapp.evolution.base_url', 'http://evolution_api:8080'), '/');
        $this->apiKey = (string) config('services.whatsapp.evolution.api_key', '');
        $this->instanceName = (string) config('services.whatsapp.evolution.instance', 'vitrina_mall_main');
        $this->timeout = (int) config('services.whatsapp.evolution.timeout', 15);
    }

    public function getDriverName(): string
    {
        return 'evolution';
    }

    public function sendTextMessage(string $rawPhone, string $body): WhatsAppDeliveryResultDTO
    {
        $toE164 = $this->normalizeToE164($rawPhone);
        $numberDigits = ltrim($toE164, '+');
        $endpoint = "{$this->baseUrl}/message/sendText/{$this->instanceName}";

        $payload = [
            'number' => $numberDigits,
            'text' => $body,
            'delay' => 800,
        ];

        $response = Http::withHeaders([
            'apikey' => $this->apiKey,
            'Content-Type' => 'application/json',
        ])
            ->acceptJson()
            ->timeout($this->timeout)
            ->post($endpoint, $payload);

        if ($response->failed()) {
            throw new RuntimeException(
                sprintf('Evolution API error (%d): %s', $response->status(), $response->body()),
                $response->status()
            );
        }

        /** @var array<string, mixed> $json */
        $json = $response->json() ?? [];
        $messageId = (string) ($json['key']['id'] ?? $json['id'] ?? '');

        if ($messageId === '') {
            throw new RuntimeException('Evolution API respondió con éxito HTTP pero no devolvió un ID de mensaje (key.id).');
        }

        return new WhatsAppDeliveryResultDTO(
            success: true,
            driver: $this->getDriverName(),
            externalMessageId: $messageId,
            recipientE164: $toE164,
            status: 'sent',
            rawResponse: $json,
        );
    }

    public function sendTemplateMessage(
        string $rawPhone,
        string $templateName,
        array $bodyParameters,
        string $languageCode = 'es',
    ): WhatsAppDeliveryResultDTO {
        $renderedBody = $this->renderTemplateAsText($templateName, $bodyParameters);

        return $this->sendTextMessage($rawPhone, $renderedBody);
    }

    public function sendDocumentMessage(
        string $rawPhone,
        string $documentUrlOrBase64,
        string $fileName,
        ?string $caption = null,
    ): WhatsAppDeliveryResultDTO {
        $toE164 = $this->normalizeToE164($rawPhone);
        $numberDigits = ltrim($toE164, '+');
        $endpoint = "{$this->baseUrl}/message/sendMedia/{$this->instanceName}";

        $payload = [
            'number' => $numberDigits,
            'mediatype' => 'document',
            'mimetype' => 'application/pdf',
            'caption' => $caption ?? $fileName,
            'media' => $documentUrlOrBase64,
            'fileName' => $fileName,
        ];

        $response = Http::withHeaders([
            'apikey' => $this->apiKey,
            'Content-Type' => 'application/json',
        ])
            ->acceptJson()
            ->timeout($this->timeout)
            ->post($endpoint, $payload);

        if ($response->failed()) {
            throw new RuntimeException(
                sprintf('Evolution API document error (%d): %s', $response->status(), $response->body()),
                $response->status()
            );
        }

        /** @var array<string, mixed> $json */
        $json = $response->json() ?? [];
        $messageId = (string) ($json['key']['id'] ?? $json['id'] ?? '');

        if ($messageId === '') {
            throw new RuntimeException('Evolution API respondió HTTP 200 al enviar documento pero sin key.id válido.');
        }

        return new WhatsAppDeliveryResultDTO(
            success: true,
            driver: $this->getDriverName(),
            externalMessageId: $messageId,
            recipientE164: $toE164,
            status: 'sent',
            rawResponse: $json,
        );
    }

    /**
     * Traduce las plantillas canónicas de Vitrina Mall a mensajes enriquecidos
     * manteniendo paridad funcional entre Meta Cloud API y Evolution API.
     *
     * @param array<int, string> $params
     */
    private function renderTemplateAsText(string $templateName, array $params): string
    {
        return match ($templateName) {
            'order_confirmation_v1', 'hello_world' => sprintf(
                "✅ *Pago Confirmado — %s*\n\nHola *%s*, tu pedido *#%s* por un monto de *%s* ha sido liquidado exitosamente.\n\n📦 Puedes hacer seguimiento desde tu tienda virtual.",
                $params[3] ?? 'Vitrina Mall',
                $params[0] ?? 'Cliente',
                $params[1] ?? 'N/A',
                $params[2] ?? '$0.00',
            ),
            'order_rejected_customer_v1' => sprintf(
                "❌ *Pago No Validado — %s*\n\nHola *%s*, lamentamos informarte que tu pedido *#%s* por *%s* fue *rechazado* durante la verificación del comprobante.\n\n📝 *Motivo:* %s\n\nSi consideras que se trata de un error, contáctanos con tu referencia bancaria para revisarlo.",
                $params[0] ?? 'Vitrina Mall',
                $params[1] ?? 'Cliente',
                $params[2] ?? 'N/A',
                $params[3] ?? '$0.00',
                $params[4] ?? 'No se pudo confirmar la recepción de los fondos en cuenta.',
            ),
            'order_created_customer_v1' => sprintf(
                "🛍️ *Orden Registrada — %s*\n\nHola *%s*, recibimos tu pedido *#%s* por *%s* (Método: *%s*).\n\n⏳ Tu orden se encuentra en estado *pendiente de validación de pago* por el comercio. Te notificaremos apenas sea confirmada.",
                $params[0] ?? 'Vitrina Mall',
                $params[1] ?? 'Cliente',
                $params[2] ?? 'N/A',
                $params[3] ?? '$0.00',
                $params[4] ?? 'Transferencia / Pago Móvil',
            ),
            'order_created_merchant_v1' => (static function (array $params): string {
                $rawMethod = trim((string) ($params[4] ?? 'No especificado'));
                $isCredit = in_array(mb_strtolower($rawMethod), ['credit', 'credito', 'crédito', 'crédito / fiado', 'credito / fiado'], true);
                $displayMethod = $isCredit ? 'Crédito / Fiado' : $rawMethod;
                $closingLine = $isCredit
                    ? 'Ingresa a tu panel Administrativo para evaluar la solicitud.'
                    : 'Ingresa a tu panel *Tenant Admin* para validar el comprobante y liquidar la orden.';

                return sprintf(
                    "🔔 *Nueva Orden Recibida — %s*\n\nTienes un nuevo pedido *#%s* pendiente por verificar.\n\n👤 *Cliente:* %s\n💰 *Total:* %s\n💳 *Método:* %s\n\n%s",
                    $params[0] ?? 'Tu Tienda',
                    $params[1] ?? 'N/A',
                    $params[2] ?? 'Comprador',
                    $params[3] ?? '$0.00',
                    $displayMethod,
                    $closingLine,
                );
            })($params),
            default => ! empty($params)
                ? implode(' | ', $params)
                : "✅ *Notificación Vitrina Mall*\n\nTu operación ha sido procesada exitosamente.",
        };
    }
}
