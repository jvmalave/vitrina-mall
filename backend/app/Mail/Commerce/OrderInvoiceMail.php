<?php

declare(strict_types=1);

namespace App\Mail\Commerce;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Mailable encargado de entregar el comprobante tributario PDF al comprador (US-E08-03).
 */
class OrderInvoiceMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Order $order,
        public readonly string $tenantName,
        private readonly string $pdfBinary
    ) {}

    public function envelope(): Envelope
    {
        $orderRef = $this->order->order_number ?? $this->order->id;

        return new Envelope(
            subject: "Comprobante de Compra #{$orderRef} - {$this->tenantName}",
        );
    }

    public function content(): Content
    {
        return new Content(
            htmlString: $this->buildHtmlBody(),
        );
    }

    /**
     * Adjunta el flujo binario PDF compilado por Dompdf sin escribir archivos temporales en disco.
     *
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        $orderRef = $this->order->order_number ?? $this->order->id;

        return [
            Attachment::fromData(fn () => $this->pdfBinary, "factura_{$orderRef}.pdf")
                ->withMime('application/pdf'),
        ];
    }

    private function buildHtmlBody(): string
    {
        $orderRef = e((string) ($this->order->order_number ?? $this->order->id));
        $customer = e((string) $this->order->customer_name);
        $tenant   = e($this->tenantName);
        $total    = number_format((float) $this->order->grand_total, 2, '.', ',');

        return <<<HTML
        <div style="font-family: Arial, sans-serif; color: #111827; max-width: 600px; margin: 0 auto; padding: 20px; border: 1px solid #E5E7EB; border-radius: 8px;">
            <h2 style="color: #0F172A; margin-top: 0;">¡Gracias por tu compra en {$tenant}!</h2>
            <p>Hola <strong>{$customer}</strong>,</p>
            <p>Tu pago correspondiente al pedido <strong>#{$orderRef}</strong> por un monto total de <strong>\${$total}</strong> ha sido confirmado exitosamente.</p>
            <p>Adjunto a este correo encontrarás tu comprobante electrónico en formato PDF con el detalle completo de los artículos adquiridos.</p>
            <hr style="border: none; border-top: 1px solid #E5E7EB; margin: 20px 0;">
            <p style="font-size: 12px; color: #6B7280;">Este mensaje fue generado automáticamente por Vitrina Mall.</p>
        </div>
        HTML;
    }
}