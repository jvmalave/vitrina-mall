<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\Commerce\PrivateMessageSentEvent;
use App\Services\Commerce\PrivateMessageNotificationService;

/**
 * Escucha el evento de dominio PrivateMessageSentEvent y delega el control de cooldown
 * y despacho en cola `notifications` al servicio especializado.
 */
class DispatchPrivateMessageNotificationsListener
{
    public function __construct(
        private readonly PrivateMessageNotificationService $notificationService,
    ) {}

    public function handle(PrivateMessageSentEvent $event): void
    {
        $this->notificationService->handleMessageSent($event);
    }
}
