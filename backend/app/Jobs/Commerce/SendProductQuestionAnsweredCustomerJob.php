<?php

declare(strict_types=1);

namespace App\Jobs\Commerce;

use App\Contracts\Notifications\WhatsAppProviderInterface;
use App\Mail\Commerce\ProductQuestionAnsweredMail;
use App\Models\ProductQuestion;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Worker asíncrono en cola Redis `notifications` que notifica al comprador
 * por WhatsApp y correo electrónico cuando su pregunta recibe respuesta del comercio.
 */
final class SendProductQuestionAnsweredCustomerJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    private const STOREFRONT_PRODUCT_PATH = 'p';

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [15, 45, 90];
    }

    public function __construct(
        public readonly string $questionId,
        public readonly string $tenantUuid,
    ) {
        $this->onQueue('notifications');
    }

    public function handle(WhatsAppProviderInterface $whatsAppProvider): void
    {
        $tenant = DB::table('tenancy.tenants as t')
            ->leftJoin('tenancy.communities as c', 'c.id', '=', 't.community_id')
            ->where('t.uuid', $this->tenantUuid)
            ->first([
                't.uuid',
                't.slug',
                't.name',
                'c.slug as community_slug',
                'c.domain as community_domain',
            ]);

        if (! $tenant) {
            return;
        }

        $schema = "tenant_{$this->tenantUuid}";
        DB::statement("SET search_path TO \"{$schema}\", public;");

        try {
            /** @var ProductQuestion|null $question */
            $question = ProductQuestion::query()
                ->with('product:id,name,slug')
                ->where('id', $this->questionId)
                ->first();

            if (
                ! $question
                || $question->status !== ProductQuestion::STATUS_ANSWERED
                || ! is_string($question->answer_text)
                || trim($question->answer_text) === ''
            ) {
                return;
            }

            $storeName = (string) ($tenant->name ?? 'Vitrina Mall');
            $productName = (string) ($question->product?->name ?? 'el producto consultado');
            $productSlug = (string) ($question->product?->slug ?? $question->product_id);
            $productUrl = $this->buildProductUrl($tenant, $productSlug);

            // Canal 1: WhatsApp directo al comprador con enlace a la ficha del producto
            if (is_string($question->customer_phone) && trim($question->customer_phone) !== '') {
                $waBody = "✅ *{$storeName} respondió tu pregunta*\n\n"
                    . "• *Producto:* {$productName}\n"
                    . "• *Respuesta:* {$question->answer_text}\n\n"
                    . "🔗 Ver producto: {$productUrl}";

                try {
                    $result = $whatsAppProvider->sendTextMessage((string) $question->customer_phone, $waBody);

                    Log::info('Notificación WhatsApp enviada al comprador por respuesta de Q&A.', [
                        'tenant_uuid'         => $this->tenantUuid,
                        'question_id'         => $this->questionId,
                        'recipient'           => $result->recipientE164,
                        'external_message_id' => $result->externalMessageId,
                    ]);
                } catch (Throwable $e) {
                    Log::warning('Fallo notificación WhatsApp al comprador por respuesta de Q&A.', [
                        'tenant_uuid' => $this->tenantUuid,
                        'question_id' => $this->questionId,
                        'error'       => $e->getMessage(),
                    ]);
                }
            }

            // Canal 2: Correo electrónico corporativo con enlace directo al producto
            $email = is_string($question->customer_email) ? trim($question->customer_email) : '';
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                try {
                    Mail::to($email)->send(new ProductQuestionAnsweredMail(
                        storeName: $storeName,
                        customerDisplayName: (string) $question->customer_display_name,
                        productName: $productName,
                        questionText: (string) $question->question_text,
                        answerText: (string) $question->answer_text,
                        productUrl: $productUrl,
                    ));

                    Log::info('Correo de respuesta Q&A enviado al comprador.', [
                        'tenant_uuid' => $this->tenantUuid,
                        'question_id' => $this->questionId,
                        'recipient'   => $email,
                    ]);
                } catch (Throwable $e) {
                    Log::warning('Fallo correo de respuesta Q&A al comprador.', [
                        'tenant_uuid' => $this->tenantUuid,
                        'question_id' => $this->questionId,
                        'error'       => $e->getMessage(),
                    ]);
                }
            }
        } finally {
            DB::statement('SET search_path TO public;');
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Fallo definitivo en SendProductQuestionAnsweredCustomerJob tras 3 intentos.', [
            'tenant_uuid' => $this->tenantUuid,
            'question_id' => $this->questionId,
            'exception'   => $exception->getMessage(),
        ]);
    }

    /**
     * Construye la URL pública de la ficha del producto respetando la jerarquía Comunidad -> Tienda.
     */
    private function buildProductUrl(object $tenant, string $productSlug): string
    {
        $appUrl = (string) config('app.url', 'https://mall.local');
        $scheme = str_starts_with($appUrl, 'http://') ? 'http' : 'https';

        $communitySlug = trim((string) ($tenant->community_slug ?? 'general'));
        $communityDomain = trim((string) ($tenant->community_domain ?? ''));
        if ($communityDomain === '') {
            $communityDomain = "{$communitySlug}.mall.local";
        }

        $tenantSlug = trim((string) ($tenant->slug ?? 'tienda'));
        $host = str_contains($tenantSlug, '.')
            ? $tenantSlug
            : "{$tenantSlug}.{$communityDomain}";

        $prefix = trim(self::STOREFRONT_PRODUCT_PATH, '/');
        $encodedSlug = rawurlencode($productSlug);

        return "{$scheme}://{$host}/{$prefix}/{$encodedSlug}#preguntas";
    }
}
