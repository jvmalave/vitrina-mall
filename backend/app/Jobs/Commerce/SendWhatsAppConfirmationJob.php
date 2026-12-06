<?php

declare(strict_types=1);

namespace App\Jobs\Commerce;

use App\Contracts\Notifications\WhatsAppProviderInterface;
use App\Models\Order;
use App\Services\Commerce\NotificationLogger;
use App\Services\Commerce\Notifications\NormalizesPhoneE164;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Worker asíncrono encargado de notificar al comprador por WhatsApp
 * cuando su orden pasa a estado 'paid' (OrderPaidEvent) y persistir
 * el identificador externo de entrega en tenant_{uuid}.notification_logs (RN-E08-03.2).
 */
class SendWhatsAppConfirmationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels, NormalizesPhoneE164;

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

            $templateName = (string) config('services.whatsapp.template_name', 'order_confirmation_v1');
            $templateLang = (string) config('services.whatsapp.template_lang', 'es');

            $isMetaHelloWorld = $whatsAppProvider->getDriverName() === 'meta' && $templateName === 'hello_world';

            $parameters = $isMetaHelloWorld
                ? []
                : [
                    (string) $order->customer_name,
                    $orderRef,
                    $totalFormatted,
                    $storeName,
                ];

            $normalizedPhone = $this->normalizeToE164((string) $order->customer_phone);

            $result = $whatsAppProvider->sendTemplateMessage(
                rawPhone: $normalizedPhone,
                templateName: $templateName,
                bodyParameters: $parameters,
                languageCode: $templateLang,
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
        Log::error('Fallo definitivo en SendWhatsAppConfirmationJob tras 3 intentos (US-E08-03).', [
            'tenant_uuid' => $this->tenantUuid,
            'order_id' => $this->orderId,
            'exception' => $exception->getMessage(),
        ]);
    }
}
