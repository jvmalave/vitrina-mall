<?php

declare(strict_types=1);

namespace App\Events\Commerce;

use Carbon\Carbon;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Evento de dominio emitido tras la liquidación atómica y confirmación del pago de una orden (US-E08-02).
 */
class OrderPaidEvent
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public string $orderId;
    public string $tenantUuid;
    public string $settledAt;

    public function __construct(string|int $orderId, string $tenantUuid, ?string $settledAt = null)
    {
        $this->orderId = (string) $orderId;
        $this->tenantUuid = $tenantUuid;
        $this->settledAt = $settledAt ?: Carbon::now('UTC')->toIso8601String();
    }

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'order_id'    => $this->orderId,
            'tenant_uuid' => $this->tenantUuid,
            'settled_at'  => $this->settledAt,
        ];
    }
}