<?php

declare(strict_types=1);

namespace App\Jobs\Commerce;

use App\Contracts\Notifications\WhatsAppProviderInterface;
use App\Models\Order;
use App\Services\Commerce\NotificationLogger;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Worker asíncrono que notifica al teléfono comercial del tenant
 * sobre una nueva orden registrada pendiente de validación (RN-E08-03.1).
 */
final class SendOrderCreatedMerchantWhatsAppJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [30, 60, 120];
    }

    public function __construct(
        public readonly string $orderId,
        public readonly string $tenantUuid,
    ) {
        $this->onQueue('notifications');
    }

    public function handle(
        WhatsAppProviderInterface $whatsAppProvider,
        NotificationLogger $logger,
    ): void {
        $tenant = DB::table('tenancy.tenants')
            ->where('uuid', $this->tenantUuid)
            ->first();

        if (! $tenant) {
            return;
        }

        $merchantPhone = $this->resolveMerchantPhone($tenant);
        if ($merchantPhone === '') {
            Log::info('Comercio sin teléfono WhatsApp configurado en tenancy.tenants.settings; alerta omitida.', [
                'tenant_uuid' => $this->tenantUuid,
                'order_id' => $this->orderId,
            ]);

            return;
        }

        $schema = "tenant_{$this->tenantUuid}";
        DB::statement("SET search_path TO \"{$schema}\", public;");

        try {
            /** @var Order|null $order */
            $order = Order::where('id', $this->orderId)->first();

            if (! $order) {
                return;
            }

            $storeName = (string) ($tenant->name ?? 'Tu Tienda');
            $orderRef = (string) ($order->order_number ?? $order->id);
            $totalFormatted = '$' . number_format((float) $order->grand_total, 2, '.', ',');
            $methodLabel = $this->formatPaymentMethod((string) $order->payment_method);

            $result = $whatsAppProvider->sendTemplateMessage(
                rawPhone: $merchantPhone,
                templateName: 'order_created_merchant_v1',
                bodyParameters: [
                    $storeName,
                    $orderRef,
                    (string) $order->customer_name,
                    $totalFormatted,
                    $methodLabel,
                ],
                languageCode: 'es',
            );

            $logger->log(
                orderId: (string) $order->id,
                channel: 'whatsapp_merchant',
                recipient: $result->recipientE164,
                externalMessageId: $result->externalMessageId,
                status: 'sent',
            );
        } finally {
            DB::statement('SET search_path TO public;');
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Fallo definitivo en SendOrderCreatedMerchantWhatsAppJob tras 3 intentos (US-E08-03).', [
            'tenant_uuid' => $this->tenantUuid,
            'order_id' => $this->orderId,
            'exception' => $exception->getMessage(),
        ]);
    }

    private function resolveMerchantPhone(object $tenant): string
    {
        $rawSettings = $tenant->settings ?? '{}';
        /** @var array<string, mixed> $settings */
        $settings = is_string($rawSettings)
            ? (json_decode($rawSettings, true) ?? [])
            : (array) $rawSettings;

        $candidates = [
            $settings['contact']['whatsapp_phone'] ?? null,
            $settings['whatsapp_phone'] ?? null,
            $settings['contact']['phone'] ?? null,
            $settings['phone'] ?? null,
            $tenant->phone ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return '';
    }

    private function formatPaymentMethod(string $method): string
    {
        return match ($method) {
            'pago_movil' => 'Pago Móvil',
            'stripe' => 'Tarjeta Internacional (Stripe)',
            default => ucfirst(str_replace('_', ' ', $method)),
        };
    }
}
