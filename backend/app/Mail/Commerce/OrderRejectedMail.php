<?php

declare(strict_types=1);

namespace App\Mail\Commerce;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OrderRejectedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Order $order,
        public readonly string $tenantName,
        public readonly string $reason,
    ) {}

    public function envelope(): Envelope
    {
        $orderRef = (string) ($this->order->order_number ?? $this->order->id);

        return new Envelope(
            subject: "Pago no validado — Pedido #{$orderRef} | {$this->tenantName}",
        );
    }

    public function content(): Content
    {
        $orderRef = e((string) ($this->order->order_number ?? $this->order->id));
        $customerName = e((string) ($this->order->customer_name ?? 'Cliente'));
        $storeName = e($this->tenantName);
        $total = '$' . number_format((float) $this->order->grand_total, 2, '.', ',');
        $reason = e($this->reason);

        $html = <<<HTML
<div style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; max-width: 600px; margin: 0 auto; color: #1e293b; line-height: 1.5;">
  <div style="background: #0f172a; color: #ffffff; padding: 20px 24px; border-radius: 10px 10px 0 0;">
    <h2 style="margin: 0; font-size: 18px;">{$storeName}</h2>
    <p style="margin: 4px 0 0; font-size: 13px; color: #cbd5e1;">Notificación de verificación de pago</p>
  </div>
  <div style="border: 1px solid #e2e8f0; border-top: 0; padding: 24px; border-radius: 0 0 10px 10px; background: #ffffff;">
    <p style="margin-top: 0;">Hola <strong>{$customerName}</strong>,</p>
    <p>Lamentamos informarte que tu pedido <strong>#{$orderRef}</strong> por un monto de <strong>{$total}</strong> fue <strong>rechazado</strong> durante la validación manual del comprobante de pago.</p>
    <div style="background: #fef2f2; border-left: 4px solid #dc2626; padding: 12px 16px; border-radius: 4px; margin: 16px 0;">
      <strong style="color: #991b1b;">Motivo:</strong><br/>
      <span style="color: #7f1d1d;">{$reason}</span>
    </div>
    <p style="margin-bottom: 0;">Si consideras que se trata de un error o deseas enviar un nuevo comprobante, comunícate directamente con <strong>{$storeName}</strong> indicando tu número de pedido y referencia bancaria.</p>
  </div>
</div>
HTML;

        return new Content(htmlString: $html);
    }
}
