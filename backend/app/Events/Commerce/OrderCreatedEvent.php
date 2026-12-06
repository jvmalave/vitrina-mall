<?php

declare(strict_types=1);

namespace App\Events\Commerce;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Evento de dominio emitido inmediatamente tras confirmar el registro
 * de una orden en estado 'pending' durante el checkout (US-E08-03).
 */
final class OrderCreatedEvent
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly string $orderId,
        public readonly string $tenantUuid,
    ) {}
}
