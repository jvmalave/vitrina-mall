<?php

declare(strict_types=1);

namespace App\Jobs\Commerce;

use App\Contracts\Notifications\WhatsAppProviderInterface;
use App\Mail\Commerce\PrivateMessageReceivedMail;
use App\Models\PrivateConversation;
use App\Models\PrivateMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Worker asíncrono en cola Redis `notifications` que notifica al comprador
 * por WhatsApp y correo electrónico cuando el comercio le responde en un hilo privado.
 */
final class SendPrivateMessageCustomerJob implements ShouldQueue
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

    public function handle(WhatsAppProviderInterface $whatsAppProvider): void
    {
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

            // Idempotencia: omitir si el comprador ya leyó el mensaje antes de que corra el worker
            if (
                ! $conversation
                || ! $message
                || (int) $conversation->unread_customer_count <= 0
                || $message->read_at !== null
            ) {
                return;
            }

            $storeName = (string) ($tenant->name ?? 'Vitrina Mall');
            $contextTitle = (string) (($conversation->context_snapshot['title'] ?? '') ?: 'tu consulta');
            $previewText = $this->formatPreview($message);
            $conversationUrl = $this->buildCustomerConversationUrl($tenant, (string) $conversation->id);

            // Canal 1: WhatsApp al comprador con enlace directo al hilo privado
            if (is_string($conversation->customer_phone) && trim($conversation->customer_phone) !== '') {
                $waBody = "💬 *{$storeName} te respondió por mensaje privado*\n\n"
                    . "• *Sobre:* {$contextTitle}\n"
                    . "• *Mensaje:* {$previewText}\n\n"
                    . "🔗 Ver y responder conversación: {$conversationUrl}";

                try {
                    $result = $whatsAppProvider->sendTextMessage((string) $conversation->customer_phone, $waBody);

                    Log::info('Notificación WhatsApp enviada al comprador por mensaje privado.', [
                        'tenant_uuid'         => $this->tenantUuid,
                        'conversation_id'     => $this->conversationId,
                        'message_id'          => $this->messageId,
                        'recipient'           => $result->recipientE164,
                        'external_message_id' => $result->externalMessageId,
                    ]);
                } catch (Throwable $e) {
                    Log::warning('Fallo notificación WhatsApp al comprador por mensaje privado.', [
                        'tenant_uuid'     => $this->tenantUuid,
                        'conversation_id' => $this->conversationId,
                        'message_id'      => $this->messageId,
                        'error'           => $e->getMessage(),
                    ]);
                }
            }

            // Canal 2: Correo electrónico corporativo con enlace directo a /messages/{id}
            $email = is_string($conversation->customer_email) ? trim($conversation->customer_email) : '';
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                try {
                    Mail::to($email)->send(new PrivateMessageReceivedMail(
                        storeName: $storeName,
                        customerDisplayName: (string) $conversation->customer_display_name,
                        contextTitle: $contextTitle,
                        messagePreview: $previewText,
                        hasAttachment: $message->hasAttachment(),
                        conversationUrl: $conversationUrl,
                    ));

                    Log::info('Correo de mensaje privado enviado al comprador.', [
                        'tenant_uuid'     => $this->tenantUuid,
                        'conversation_id' => $this->conversationId,
                        'message_id'      => $this->messageId,
                        'recipient'       => $email,
                    ]);
                } catch (Throwable $e) {
                    Log::warning('Fallo correo de mensaje privado al comprador.', [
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
        Log::error('Fallo definitivo en SendPrivateMessageCustomerJob tras 3 intentos.', [
            'tenant_uuid'     => $this->tenantUuid,
            'conversation_id' => $this->conversationId,
            'message_id'      => $this->messageId,
            'exception'       => $exception->getMessage(),
        ]);
    }

    private function formatPreview(PrivateMessage $message): string
    {
        $body = is_string($message->body) ? trim($message->body) : '';
        if ($body !== '') {
            return Str::limit($body, 280);
        }

        return 'Te envió una imagen adjunta.';
    }

    private function buildCustomerConversationUrl(object $tenant, string $conversationId): string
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

        return "{$scheme}://{$host}/messages/{$conversationId}";
    }
}
