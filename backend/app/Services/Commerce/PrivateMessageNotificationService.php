<?php

declare(strict_types=1);

namespace App\Services\Commerce;

use App\Events\Commerce\PrivateMessageSentEvent;
use App\Jobs\Commerce\SendPrivateMessageCustomerJob;
use App\Jobs\Commerce\SendPrivateMessageMerchantJob;
use App\Models\PrivateMessage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Controla el envío antirruido de alertas para Mensajería Privada mediante un cerrojo atómico
 * en Redis (TTL de 5 minutos por hilo y destinatario) antes de encolar jobs en `notifications`.
 */
class PrivateMessageNotificationService
{
    public const COOLDOWN_SECONDS = 300;
    public const RECIPIENT_MERCHANT = 'merchant';
    public const RECIPIENT_CUSTOMER = 'customer';

    /**
     * Evalúa el evento de mensaje persistido, libera el cooldown del emisor
     * y encola la alerta para el destinatario únicamente si no existe una ráfaga activa.
     *
     * @return bool true si se encoló una alerta; false si fue suprimida por cooldown o tipo system.
     */
    public function handleMessageSent(PrivateMessageSentEvent $event): bool
    {
        if ($event->tenantUuid === '' || $event->conversationId === '' || $event->messageId === '') {
            return false;
        }

        if ($event->senderType === PrivateMessage::SENDER_CUSTOMER) {
            // Al responder/escribir el comprador, habilita recibir alerta inmediata cuando el comercio conteste
            $this->clearCooldown($event->tenantUuid, $event->conversationId, self::RECIPIENT_CUSTOMER);

            if (! $this->acquireCooldownLock($event->tenantUuid, $event->conversationId, self::RECIPIENT_MERCHANT)) {
                return false;
            }

            SendPrivateMessageMerchantJob::dispatch(
                $event->conversationId,
                $event->messageId,
                $event->tenantUuid
            );

            return true;
        }

        if ($event->senderType === PrivateMessage::SENDER_MERCHANT) {
            // Al contestar el comercio, habilita recibir alerta inmediata ante una nueva réplica del cliente
            $this->clearCooldown($event->tenantUuid, $event->conversationId, self::RECIPIENT_MERCHANT);

            if (! $this->acquireCooldownLock($event->tenantUuid, $event->conversationId, self::RECIPIENT_CUSTOMER)) {
                return false;
            }

            SendPrivateMessageCustomerJob::dispatch(
                $event->conversationId,
                $event->messageId,
                $event->tenantUuid
            );

            return true;
        }

        return false;
    }

    /**
     * Adquiere de forma atómica el bloqueo SET NX EX en Redis.
     * Si Redis presenta una falla transitoria, aplica fail-open para no silenciar alertas críticas.
     */
    public function acquireCooldownLock(
        string $tenantUuid,
        string $conversationId,
        string $recipient,
        int $ttlSeconds = self::COOLDOWN_SECONDS
    ): bool {
        $key = $this->buildCooldownKey($tenantUuid, $conversationId, $recipient);

        try {
            $result = Redis::set($key, '1', 'EX', max(1, $ttlSeconds), 'NX');

            return $result === true || $result === 1 || $result === 'OK';
        } catch (Throwable $e) {
            Log::warning('Fallo al evaluar cooldown Redis para mensajería privada; se permite envío.', [
                'key'   => $key,
                'error' => $e->getMessage(),
            ]);

            return true;
        }
    }

    /**
     * Libera el bloqueo de enfriamiento cuando el destinatario lee la conversación o responde.
     */
    public function clearCooldown(string $tenantUuid, string $conversationId, string $recipient): void
    {
        if ($tenantUuid === '' || $conversationId === '') {
            return;
        }

        $key = $this->buildCooldownKey($tenantUuid, $conversationId, $recipient);

        try {
            Redis::del($key);
        } catch (Throwable $e) {
            Log::warning('No fue posible limpiar clave de cooldown Redis en mensajería privada.', [
                'key'   => $key,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function buildCooldownKey(string $tenantUuid, string $conversationId, string $recipient): string
    {
        return "comm:notify_cooldown:{$tenantUuid}:{$conversationId}:{$recipient}";
    }
}
