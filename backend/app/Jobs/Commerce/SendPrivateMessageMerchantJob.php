<?php

declare(strict_types=1);

namespace App\Jobs\Commerce;

use App\Contracts\Notifications\WhatsAppProviderInterface;
use App\Models\PrivateConversation;
use App\Models\PrivateMessage;
use App\Services\Notifications\WebPushService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Worker asíncrono en cola Redis `notifications` que alerta al comerciante por Web Push PWA
 * y WhatsApp cuando un comprador inicia o escribe en una conversación privada.
 */
final class SendPrivateMessageMerchantJob implements ShouldQueue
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
        public readonly string $conversationId,
        public readonly string $messageId,
        public readonly string $tenantUuid,
    ) {
        $this->onQueue('notifications');
    }

    public function handle(
        WebPushService $webPushService,
        WhatsAppProviderInterface $whatsAppProvider,
    ): void {
        $tenant = DB::table('tenancy.tenants as t')
            ->leftJoin('tenancy.communities as c', 'c.id', '=', 't.community_id')
            ->leftJoin('tenancy.domains as d', function ($join): void {
                $join->on('d.tenant_id', '=', 't.id')->where('d.is_primary', true);
            })
            ->where('t.uuid', $this->tenantUuid)
            ->first([
                't.uuid',
                't.slug',
                't.name',
                't.settings',
                'c.slug as community_slug',
                'c.domain as community_domain',
                'd.domain as primary_domain',
            ]);

        if (! $tenant) {
            return;
        }

        $schema = "tenant_{$this->tenantUuid}";
        DB::statement("SET search_path TO \"{$schema}\", public;");

        try {
            /** @var PrivateConversation|null $conversation */
            $conversation = PrivateConversation::query()->find($this->conversationId);
            /** @var PrivateMessage|null $message */
            $message = PrivateMessage::query()
                ->where('conversation_id', $this->conversationId)
                ->where('id', $this->messageId)
                ->first();

            // Idempotencia: omitir si el hilo fue cerrado, eliminado o el comercio ya leyó el mensaje
            if (
                ! $conversation
                || ! $message
                || $conversation->status !== PrivateConversation::STATUS_OPEN
                || (int) $conversation->unread_merchant_count <= 0
                || $message->read_at !== null
            ) {
                return;
            }

            $storeName = (string) ($tenant->name ?? 'Tu Tienda');
            $customerName = (string) $conversation->customer_display_name;
            $contextTitle = (string) (($conversation->context_snapshot['title'] ?? '') ?: 'Consulta privada');
            $excerpt = $this->formatExcerpt($message);
            $relativeUrl = "/communications?tab=private&thread={$conversation->id}";
            $adminUrl = $this->buildAdminThreadUrl($tenant, (string) $conversation->id);

            // Canal 1: Web Push PWA hacia dispositivos administrativos suscritos del comercio
            if ($webPushService->isConfigured()) {
                try {
                    $webPushService->sendToTenantAdmins([
                        'title' => "Mensaje privado de {$customerName}",
                        'body'  => "{$contextTitle} · {$excerpt}",
                        'url'   => $relativeUrl,
                    ]);
                } catch (Throwable $e) {
                    Log::warning('Fallo alerta Web Push para mensaje privado al comerciante.', [
                        'tenant_uuid'     => $this->tenantUuid,
                        'conversation_id' => $this->conversationId,
                        'message_id'      => $this->messageId,
                        'error'           => $e->getMessage(),
                    ]);
                }
            }

            // Canal 2: WhatsApp transaccional al número comercial del inquilino
            $merchantPhone = $this->resolveMerchantPhone($tenant);
            if ($merchantPhone !== '') {
                $waBody = "🔒 *Nuevo mensaje privado en {$storeName}*\n\n"
                    . "• *Contexto:* {$contextTitle}\n"
                    . "• *Cliente:* {$customerName}\n"
                    . "• *Mensaje:* {$excerpt}\n\n"
                    . "🔗 Responder desde tu panel: {$adminUrl}";

                try {
                    $result = $whatsAppProvider->sendTextMessage($merchantPhone, $waBody);

                    Log::info('Alerta WhatsApp enviada al comerciante por mensaje privado.', [
                        'tenant_uuid'         => $this->tenantUuid,
                        'conversation_id'     => $this->conversationId,
                        'message_id'          => $this->messageId,
                        'recipient'           => $result->recipientE164,
                        'external_message_id' => $result->externalMessageId,
                    ]);
                } catch (Throwable $e) {
                    Log::warning('Fallo alerta WhatsApp al comerciante por mensaje privado.', [
                        'tenant_uuid'     => $this->tenantUuid,
                        'conversation_id' => $this->conversationId,
                        'message_id'      => $this->messageId,
                        'error'           => $e->getMessage(),
                    ]);
                }
            }
        } finally {
            DB::statement('SET search_path TO public;');
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Fallo definitivo en SendPrivateMessageMerchantJob tras 3 intentos.', [
            'tenant_uuid'     => $this->tenantUuid,
            'conversation_id' => $this->conversationId,
            'message_id'      => $this->messageId,
            'exception'       => $exception->getMessage(),
        ]);
    }

    private function formatExcerpt(PrivateMessage $message): string
    {
        $body = is_string($message->body) ? trim($message->body) : '';
        if ($body !== '' && $message->hasAttachment()) {
            return Str::limit($body, 120) . ' [📎 Imagen adjunta]';
        }

        if ($body !== '') {
            return Str::limit($body, 140);
        }

        return '📎 Envió una imagen adjunta';
    }

    private function buildAdminThreadUrl(object $tenant, string $conversationId): string
    {
        $appUrl = (string) config('app.url', 'https://mall.local');
        $scheme = str_starts_with($appUrl, 'http://') ? 'http' : 'https';

        $host = trim((string) ($tenant->primary_domain ?? ''));
        if ($host === '') {
            $communitySlug = trim((string) ($tenant->community_slug ?? 'general'));
            $communityDomain = trim((string) ($tenant->community_domain ?? ''));
            if ($communityDomain === '') {
                $communityDomain = "{$communitySlug}.mall.local";
            }

            $tenantSlug = trim((string) ($tenant->slug ?? 'tienda'));
            $host = str_contains($tenantSlug, '.') ? $tenantSlug : "{$tenantSlug}.{$communityDomain}";
        }

        $adminHost = str_starts_with($host, 'admin.') ? $host : "admin.{$host}";

        return "{$scheme}://{$adminHost}/communications?tab=private&thread={$conversationId}";
    }

    private function resolveMerchantPhone(object $tenant): string
    {
        $rawSettings = $tenant->settings ?? '{}';
        /** @var array<string, mixed> $settings */
        $settings = is_string($rawSettings)
            ? (json_decode($rawSettings, true) ?? [])
            : (array) $rawSettings;

        $candidates = [
            $settings['contact']['whatsapp_phone'] ?? null,
            $settings['whatsapp_phone'] ?? null,
            $settings['contact']['phone'] ?? null,
            $settings['phone'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return '';
    }
}
