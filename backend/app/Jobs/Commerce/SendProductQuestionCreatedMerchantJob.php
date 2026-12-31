<?php

declare(strict_types=1);

namespace App\Jobs\Commerce;

use App\Contracts\Notifications\WhatsAppProviderInterface;
use App\Models\ProductQuestion;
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
 * Worker asíncrono en cola Redis `notifications` que alerta al comerciante
 * por Web Push PWA y WhatsApp cuando un comprador formula una nueva consulta pública.
 */
final class SendProductQuestionCreatedMerchantJob implements ShouldQueue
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
        public readonly string $questionId,
        public readonly string $tenantUuid,
    ) {
        $this->onQueue('notifications');
    }

    public function handle(
        WebPushService $webPushService,
        WhatsAppProviderInterface $whatsAppProvider,
    ): void {
        $tenant = DB::table('tenancy.tenants')
            ->where('uuid', $this->tenantUuid)
            ->first();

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

            // Idempotencia: no alertar si fue eliminada, ocultada o ya respondida
            if (! $question || $question->status !== ProductQuestion::STATUS_PENDING) {
                return;
            }

            $storeName = (string) ($tenant->name ?? 'Tu Tienda');
            $productName = (string) ($question->product?->name ?? 'un producto');
            $customerName = (string) $question->customer_display_name;
            $excerpt = Str::limit((string) $question->question_text, 140);

            // Canal 1: Web Push PWA hacia dispositivos administrativos del inquilino
            if ($webPushService->isConfigured()) {
                try {
                    $webPushService->sendToTenantAdmins([
                        'title' => "Nueva pregunta en {$productName}",
                        'body'  => "{$customerName}: \"{$excerpt}\"",
                        'url'   => '/communications',
                    ]);
                } catch (Throwable $e) {
                    Log::warning('Fallo alerta Web Push para nueva pregunta de producto.', [
                        'tenant_uuid' => $this->tenantUuid,
                        'question_id' => $this->questionId,
                        'error'       => $e->getMessage(),
                    ]);
                }
            }

            // Canal 2: WhatsApp transaccional al número comercial del comercio
            $merchantPhone = $this->resolveMerchantPhone($tenant);
            if ($merchantPhone !== '') {
                $body = "💬 *Nueva pregunta en {$storeName}*\n\n"
                    . "• *Producto:* {$productName}\n"
                    . "• *Cliente:* {$customerName}\n"
                    . "• *Consulta:* \"{$excerpt}\"\n\n"
                    . "Responde rápido desde tu panel administrativo de Vitrina Mall (sección *Consultas*) para mejorar tu tiempo promedio de respuesta.";

                try {
                    $result = $whatsAppProvider->sendTextMessage($merchantPhone, $body);

                    Log::info('Alerta WhatsApp enviada al comerciante por nueva pregunta.', [
                        'tenant_uuid'         => $this->tenantUuid,
                        'question_id'         => $this->questionId,
                        'recipient'           => $result->recipientE164,
                        'external_message_id' => $result->externalMessageId,
                    ]);
                } catch (Throwable $e) {
                    Log::warning('Fallo alerta WhatsApp al comerciante por nueva pregunta.', [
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
        Log::error('Fallo definitivo en SendProductQuestionCreatedMerchantJob tras 3 intentos.', [
            'tenant_uuid' => $this->tenantUuid,
            'question_id' => $this->questionId,
            'exception'   => $exception->getMessage(),
        ]);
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
            $tenant->phone ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return '';
    }
}
