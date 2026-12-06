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
 * Worker asíncrono que informa al comprador por WhatsApp que su orden
 * fue registrada y aguarda validación de pago por el comerciante (RN-E08-03.1).
 */
final class SendOrderCreatedCustomerWhatsAppJob implements ShouldQueue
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
        $schema = "tenant_{$this->tenantUuid}";
        DB::statement("SET search_path TO \"{$schema}\", public;");

        try {
            /** @var Order|null $order */
            $order = Order::where('id', $this->orderId)->first();

            if (! $order || empty($order->customer_phone)) {
                return;
            }

            $tenant = DB::table('tenancy.tenants')
                ->where('uuid', $this->tenantUuid)
                ->first();

            $storeName = (string) ($tenant->name ?? 'Vitrina Mall');
            $orderRef = (string) ($order->order_number ?? $order->id);
            $totalFormatted = '$' . number_format((float) $order->grand_total, 2, '.', ',');
            $methodLabel = $this->formatPaymentMethod((string) $order->payment_method);

            $result = $whatsAppProvider->sendTemplateMessage(
                rawPhone: (string) $order->customer_phone,
                templateName: 'order_created_customer_v1',
                bodyParameters: [
                    $storeName,
                    (string) $order->customer_name,
                    $orderRef,
                    $totalFormatted,
                    $methodLabel,
                ],
                languageCode: 'es',
            );

            $logger->log(
                orderId: (string) $order->id,
                channel: 'whatsapp',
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
        Log::error('Fallo definitivo en SendOrderCreatedCustomerWhatsAppJob tras 3 intentos (US-E08-03).', [
            'tenant_uuid' => $this->tenantUuid,
            'order_id' => $this->orderId,
            'exception' => $exception->getMessage(),
        ]);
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
