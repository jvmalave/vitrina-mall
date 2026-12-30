<?php

declare(strict_types=1);

namespace App\Jobs\Commerce;

use App\Models\Order;
use App\Services\Notifications\WebPushService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Worker asíncrono que envía una notificación Web Push a los dispositivos
 * administrativos suscritos del tenant al registrarse una nueva orden.
 */
final class SendOrderCreatedMerchantPushJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [15, 45, 90];
    }

    public function __construct(
        public readonly string $orderId,
        public readonly string $tenantUuid,
    ) {
        $this->onQueue('notifications');
    }

    public function handle(WebPushService $webPushService): void
    {
        if (! $webPushService->isConfigured()) {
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

            $orderRef = (string) ($order->order_number ?? $order->id);
            $totalFormatted = '$' . number_format((float) $order->grand_total, 2, '.', ',');
            $customer = trim((string) ($order->customer_name ?? 'Cliente'));
            $method = (string) $order->payment_method;
            $title = match ($method) {
                'credit'     => "🤝 Solicitud de Crédito (#{$orderRef})",
                'pago_movil' => "💳 Pago Móvil por validar (#{$orderRef})",
                default      => "🛒 Nuevo pedido recibido (#{$orderRef})",
            };

            $body = "{$customer} · Total: {$totalFormatted}";

            $webPushService->sendToTenantAdmins([
                'title' => $title,
                'body' => $body,
                'url' => '/orders',
            ]);
        } finally {
            DB::statement('SET search_path TO public;');
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Fallo definitivo en SendOrderCreatedMerchantPushJob tras 3 intentos.', [
            'tenant_uuid' => $this->tenantUuid,
            'order_id' => $this->orderId,
            'exception' => $exception->getMessage(),
        ]);
    }
}
