<?php

declare(strict_types=1);

namespace App\Services\Commerce;

use App\Models\NotificationLog;
use Carbon\Carbon;

/**
 * Servicio encargado de persistir la bitácora de auditoría de notificaciones
 * multicanal en el esquema aislado tenant_{uuid} (RN-E08-03.2).
 */
class NotificationLogger
{
    /**
     * Registra un intento de notificación (exitoso o fallido) en la bitácora del comercio.
     */
    public function log(
        string $orderId,
        string $channel,
        string $recipient,
        ?string $externalMessageId = null,
        string $status = 'sent',
        ?string $errorMessage = null
    ): NotificationLog {
        return NotificationLog::create([
            'order_id'            => $orderId,
            'channel'             => $channel,
            'recipient'           => $recipient,
            'external_message_id' => $externalMessageId,
            'status'              => $status,
            'error_message'       => $errorMessage,
            'sent_at'             => Carbon::now('UTC'),
        ]);
    }
}