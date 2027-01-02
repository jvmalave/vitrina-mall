<?php

declare(strict_types=1);

namespace App\Events\Commerce;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Evento de dominio emitido cada vez que se persiste un mensaje en una conversación privada.
 * Por qué: desacopla la persistencia transaccional del despacho de notificaciones asíncronas
 * en Redis (Paso 3) y deja lista la arquitectura para activar Broadcasting (Reverb) en el futuro.
 */
class PrivateMessageSentEvent
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly string $tenantUuid,
        public readonly string $conversationId,
        public readonly string $messageId,
        public readonly string $senderType,
        public readonly bool $isNewConversation = false,
    ) {}
}
