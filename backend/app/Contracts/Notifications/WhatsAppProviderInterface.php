<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

use App\DTOs\WhatsAppDeliveryResultDTO;
use RuntimeException;

/**
 * Contrato canónico para proveedores de mensajería WhatsApp en Vitrina Mall.
 * Desacopla los workers de cola Redis respecto a la API de transporte concreta
 * (Evolution API Baileys local o Meta Graph Cloud API oficial).
 */
interface WhatsAppProviderInterface
{
    /**
     * Envía un mensaje de texto plano transaccional al destinatario.
     *
     * @throws RuntimeException Si el proveedor retorna error HTTP (4xx/5xx) o falla la red.
     */
    public function sendTextMessage(string $rawPhone, string $body): WhatsAppDeliveryResultDTO;

    /**
     * Envía una plantilla transaccional parametrizada (o su equivalente renderizado).
     *
     * @param array<int, string> $bodyParameters
     *
     * @throws RuntimeException Si el proveedor retorna error HTTP (4xx/5xx) o falla la red.
     */
    public function sendTemplateMessage(
        string $rawPhone,
        string $templateName,
        array $bodyParameters,
        string $languageCode = 'es',
    ): WhatsAppDeliveryResultDTO;

    /**
     * Envía un documento adjunto (ej. factura PDF en Base64 o URL pública).
     *
     * @throws RuntimeException Si el proveedor retorna error HTTP (4xx/5xx) o falla la red.
     */
    public function sendDocumentMessage(
        string $rawPhone,
        string $documentUrlOrBase64,
        string $fileName,
        ?string $caption = null,
    ): WhatsAppDeliveryResultDTO;

    /**
     * Retorna el identificador técnico del driver activo ('evolution' | 'meta').
     */
    public function getDriverName(): string;
}
