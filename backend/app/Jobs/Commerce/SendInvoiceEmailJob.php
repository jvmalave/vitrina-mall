<?php

declare(strict_types=1);

namespace App\Jobs\Commerce;

use App\Mail\Commerce\OrderInvoiceMail;
use App\Models\Order;
use App\Services\Commerce\InvoiceGeneratorService;
use App\Services\Commerce\NotificationLogger;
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
 * Worker asíncrono encargado de compilar la factura PDF y enviarla por correo (US-E08-03).
 * Opera de forma aislada respecto al canal de WhatsApp (RN-E08-03.1).
 */
class SendInvoiceEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(
        public readonly string $orderId,
        public readonly string $tenantUuid
    ) {
        $this->onQueue('notifications');
    }

    public function handle(
        InvoiceGeneratorService $invoiceService,
        NotificationLogger $logger
    ): void {
        $schema = "tenant_{$this->tenantUuid}";
        DB::statement("SET search_path TO \"{$schema}\", public;");

        try {
            /** @var Order|null $order */
            $order = Order::with('items')->where('id', $this->orderId)->first();

            if (! $order || empty($order->customer_email)) {
                return;
            }

            $tenant = DB::table('tenancy.tenants')
                ->where('uuid', $this->tenantUuid)
                ->first();

            $tenantName = $tenant->name ?? 'Comercio Vitrina Mall';

            // 1. Compilación de factura tributaria en memoria vía Dompdf
            $pdfBinary = $invoiceService->compileInvoicePdf($order, $this->tenantUuid);

            // 2. Despacho SMTP / SES con adjunto binario
            Mail::to($order->customer_email)
                ->send(new OrderInvoiceMail($order, $tenantName, $pdfBinary));

            // 3. Registro de auditoría en notification_logs del inquilino
            $logger->log(
                orderId: (string) $order->id,
                channel: 'email',
                recipient: (string) $order->customer_email,
                externalMessageId: 'smtp-' . ($order->order_number ?? $order->id),
                status: 'sent'
            );
        } finally {
            DB::statement('SET search_path TO public;');
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Fallo definitivo en SendInvoiceEmailJob (US-E08-03).', [
            'tenant_uuid' => $this->tenantUuid,
            'order_id'    => $this->orderId,
            'exception'   => $exception->getMessage(),
        ]);
    }
}