<?php

declare(strict_types=1);

namespace App\Jobs\SaaS;

use App\Contracts\Notifications\WhatsAppProviderInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Worker asíncrono en Redis (queue: notifications) que alerta por WhatsApp
 * al administrador de Vitrina Mall cuando falla el escaneo automático de la tasa BCV.
 */
final class SendBcvSyncFailureWhatsAppJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [30, 60, 120];
    }

    public function __construct(
        public readonly int $alertId,
        public readonly string $errorMessage,
        public readonly string $occurredAtCaracas,
    ) {
        $this->onQueue('notifications');
    }

    public function handle(WhatsAppProviderInterface $whatsAppProvider): void
    {
        $adminPhone = trim((string) config('services.superadmin_whatsapp', ''));

        if ($adminPhone === '') {
            Log::warning('SUPERADMIN_WHATSAPP_PHONE no configurado; alerta BCV omitida.', [
                'alert_id' => $this->alertId,
            ]);

            return;
        }

        $whatsAppProvider->sendTemplateMessage(
            rawPhone: $adminPhone,
            templateName: 'bcv_sync_failure_alert_v1',
            bodyParameters: [
                'Vitrina Mall',
                $this->occurredAtCaracas,
                mb_substr($this->errorMessage, 0, 160),
            ],
            languageCode: 'es',
        );

        DB::table('tenancy.exchange_rate_sync_alerts')
            ->where('id', $this->alertId)
            ->update([
                'whatsapp_notified' => true,
                'updated_at' => now('UTC'),
            ]);
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Fallo definitivo enviando notificación WhatsApp de contingencia BCV.', [
            'alert_id' => $this->alertId,
            'exception' => $exception->getMessage(),
        ]);
    }
}
