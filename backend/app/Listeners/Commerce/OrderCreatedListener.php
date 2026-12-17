<?php

declare(strict_types=1);

namespace App\Listeners\Commerce;

use App\Events\Commerce\OrderCreatedEvent;
use App\Jobs\Commerce\SendOrderCreatedCustomerWhatsAppJob;
use App\Jobs\Commerce\SendOrderCreatedMerchantWhatsAppJob;
use App\Jobs\Commerce\SendOrderCreatedMerchantPushJob;

/**
 * Orquestador de efectos secundarios asíncronos tras registrar una nueva orden.
 * Encola de forma independiente las notificaciones al comprador y al comerciante (RN-E08-03.1).
 */
final class OrderCreatedListener
{
    public function handle(OrderCreatedEvent $event): void
    {
        SendOrderCreatedCustomerWhatsAppJob::dispatch($event->orderId, $event->tenantUuid);
        SendOrderCreatedMerchantWhatsAppJob::dispatch($event->orderId, $event->tenantUuid);
        SendOrderCreatedMerchantPushJob::dispatch($event->orderId, $event->tenantUuid);
    }
}
