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

final class SendOrderRejectedCustomerWhatsAppJob implements ShouldQueue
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
        public readonly ?string $reason = null,
    ) {
        $this->onQueue('notifications');
    }

    public function handle(
        WhatsAppProviderInterface $whatsAppProvider,
        NotificationLogger $logger,
    ): void {
        $previousSearchPath = (string) (DB::selectOne('SHOW search_path')->search_path ?? 'public');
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
            $reasonText = trim((string) ($this->reason ?? '')) !== ''
                ? trim((string) $this->reason)
                : 'No se pudo confirmar la recepción de los fondos en cuenta.';

            $result = $whatsAppProvider->sendTemplateMessage(
                rawPhone: (string) $order->customer_phone,
                templateName: 'order_rejected_customer_v1',
                bodyParameters: [
                    $storeName,
                    (string) $order->customer_name,
                    $orderRef,
                    $totalFormatted,
                    $reasonText,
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
            DB::statement("SET search_path TO {$previousSearchPath};");
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Fallo definitivo en SendOrderRejectedCustomerWhatsAppJob tras 3 intentos.', [
            'tenant_uuid' => $this->tenantUuid,
            'order_id'    => $this->orderId,
            'exception'   => $exception->getMessage(),
        ]);
    }
}
