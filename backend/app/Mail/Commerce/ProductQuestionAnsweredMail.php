<?php

declare(strict_types=1);

namespace App\Mail\Commerce;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Correo transaccional enviado al comprador cuando el comercio responde su consulta pública.
 * Por qué: usa HTML corporativo en línea con escape estricto e() para evitar inyección
 * y no depender de vistas Blade externas dentro del worker de cola.
 */
class ProductQuestionAnsweredMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly string $storeName,
        public readonly string $customerDisplayName,
        public readonly string $productName,
        public readonly string $questionText,
        public readonly string $answerText,
        public readonly string $productUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Respondieron tu pregunta sobre {$this->productName} | {$this->storeName}",
        );
    }

    public function content(): Content
    {
        $storeName = e($this->storeName);
        $customerName = e($this->customerDisplayName);
        $productName = e($this->productName);
        $questionHtml = nl2br(e($this->questionText));
        $answerHtml = nl2br(e($this->answerText));
        $safeUrl = e($this->productUrl);

        $html = <<<HTML
<div style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; max-width: 600px; margin: 0 auto; color: #1e293b; line-height: 1.55;">
  <div style="background: #0f172a; color: #ffffff; padding: 20px 24px; border-radius: 10px 10px 0 0;">
    <h2 style="margin: 0; font-size: 18px;">{$storeName}</h2>
    <p style="margin: 4px 0 0; font-size: 13px; color: #cbd5e1;">Tu consulta en Vitrina Mall fue respondida</p>
  </div>
  <div style="border: 1px solid #e5e7eb; border-top: 0; padding: 24px; border-radius: 0 0 10px 10px; background: #ffffff;">
    <p style="margin-top: 0;">Hola <strong>{$customerName}</strong>,</p>
    <p><strong>{$storeName}</strong> respondió la pregunta que realizaste sobre <strong>{$productName}</strong>:</p>
    <div style="background: #f8fafc; border: 1px solid #e5e7eb; padding: 12px 16px; border-radius: 8px; margin: 16px 0;">
      <div style="font-size: 12px; text-transform: uppercase; letter-spacing: 0.04em; color: #64748b; margin-bottom: 4px;">Tu pregunta</div>
      <div style="color: #334155;">{$questionHtml}</div>
    </div>
    <div style="background: #eff6ff; border-left: 4px solid #2563eb; padding: 14px 16px; border-radius: 6px; margin: 16px 0;">
      <div style="font-size: 12px; text-transform: uppercase; letter-spacing: 0.04em; color: #1d4ed8; font-weight: 600; margin-bottom: 4px;">Respuesta del comercio</div>
      <div style="color: #0f172a;">{$answerHtml}</div>
    </div>
    <div style="text-align: center; margin: 24px 0 8px;">
      <a href="{$safeUrl}" style="display: inline-block; background: #0f172a; color: #ffffff; text-decoration: none; font-weight: 600; padding: 12px 24px; border-radius: 8px;">
        Ver producto y completar compra
      </a>
    </div>
    <p style="margin: 18px 0 0; font-size: 12px; color: #64748b; word-break: break-all;">
      Si el botón no abre directamente, copia este enlace en tu navegador:<br/>
      <a href="{$safeUrl}" style="color: #2563eb;">{$safeUrl}</a>
    </p>
  </div>
</div>
HTML;

        return new Content(htmlString: $html);
    }
}
