<?php

declare(strict_types=1);

namespace App\Jobs\Commerce;

use App\Mail\Commerce\OrderRejectedMail;
use App\Models\Order;
use App\Services\Commerce\NotificationLogger;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

final class SendOrderRejectedCustomerEmailJob implements ShouldQueue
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

    public function handle(NotificationLogger $logger): void
    {
        $previousSearchPath = (string) (DB::selectOne('SHOW search_path')->search_path ?? 'public');
        $schema = "tenant_{$this->tenantUuid}";
        DB::statement("SET search_path TO \"{$schema}\", public;");

        try {
            /** @var Order|null $order */
            $order = Order::where('id', $this->orderId)->first();

            if (! $order || empty($order->customer_email)) {
                return;
            }

            $tenant = DB::table('tenancy.tenants')
                ->where('uuid', $this->tenantUuid)
                ->first();

            $storeName = (string) ($tenant->name ?? 'Comercio Vitrina Mall');
            $reasonText = trim((string) ($this->reason ?? '')) !== ''
                ? trim((string) $this->reason)
                : 'No se pudo confirmar la recepción de los fondos en cuenta.';

            Mail::to($order->customer_email)
                ->send(new OrderRejectedMail($order, $storeName, $reasonText));

            $logger->log(
                orderId: (string) $order->id,
                channel: 'email',
                recipient: (string) $order->customer_email,
                externalMessageId: 'smtp-rejected-' . ($order->order_number ?? $order->id),
                status: 'sent',
            );
        } finally {
            DB::statement("SET search_path TO {$previousSearchPath};");
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Fallo definitivo en SendOrderRejectedCustomerEmailJob tras 3 intentos.', [
            'tenant_uuid' => $this->tenantUuid,
            'order_id'    => $this->orderId,
            'exception'   => $exception->getMessage(),
        ]);
    }
}
