<?php

declare(strict_types=1);

namespace App\Services\Commerce;

use App\Models\Customer;
use App\Models\CustomerLedgerEntry;
use App\Services\Commerce\Notifications\WhatsAppProviderFactory;
use App\Services\Tenant\BcvExchangeRateService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class CreditNotificationService
{
    public function __construct(
        private readonly WhatsAppProviderFactory $whatsAppFactory,
        private readonly BcvExchangeRateService $bcvRateService,
        private readonly NotificationLogger $notificationLogger,
    ) {}

    private function resolveStoreName(?string $tenantUuid = null): string
    {
        if (app()->bound('current_tenant') && ! empty(app('current_tenant')->name)) {
            return (string) app('current_tenant')->name;
        }

        if ($tenantUuid) {
            $t = DB::table('tenancy.tenants')->where('uuid', $tenantUuid)->first();
            if ($t && ! empty($t->name)) {
                return (string) $t->name;
            }
        }

        return 'Comercio Vitrina Mall';
    }

    /**
     * @param array<int, array<string, mixed>> $installmentSchedule
     * @param array<int, string> $productLines
     */
    public function notifyCreditGranted(
        Customer $customer,
        CustomerLedgerEntry $entry,
        string $orderNumber,
        ?string $tenantUuid = null,
        string $grandTotalUsd = '0.0000',
        string $initialPaidUsd = '0.0000',
        array $installmentSchedule = [],
        array $productLines = [],
        string $subtotalUsd = '0.0000',
        string $discountUsd = '0.0000',
        string $taxUsd = '0.0000'
    ): void {
        $storeName = $this->resolveStoreName($tenantUuid);
        $bcv = $this->bcvRateService->getCurrentRate();

        $financedVal = (string) $entry->amount;
        $totalSaleVal = bccomp($grandTotalUsd, '0.0000', 4) === 1 ? $grandTotalUsd : $financedVal;

        $totalSaleFmt = number_format((float) $totalSaleVal, 2);
        $initialFmt = number_format((float) $initialPaidUsd, 2);
        $financedFmt = number_format((float) $financedVal, 2);
        $financedVes = $this->bcvRateService->convertUsdToVes($financedVal, $bcv['rate_ves'], 2);
        $newBalUsd = number_format((float) $entry->balance_after, 2);
        $cuotasCount = max(1, (int) $entry->installments_count);

        $productsBlock = '';
        if (! empty($productLines)) {
            $productsBlock = "\n🛍️ *Artículos Adquiridos:*\n" . implode("\n", $productLines) . "\n";
        }

        // Desglose transparente de Subtotal, Descuento e IVA (16%)
        $taxBreakdownLines = '';
        if (bccomp($subtotalUsd, '0.0000', 4) === 1) {
            $taxBreakdownLines .= "• *Subtotal Artículos:* \$" . number_format((float) $subtotalUsd, 2) . " USD\n";
        }
        if (bccomp($discountUsd, '0.0000', 4) === 1) {
            $taxBreakdownLines .= "• *Descuento Aplicado:* -\$" . number_format((float) $discountUsd, 2) . " USD\n";
        }
        if (bccomp($taxUsd, '0.0000', 4) === 1) {
            $taxBreakdownLines .= "• *IVA (16%):* +\$" . number_format((float) $taxUsd, 2) . " USD\n";
        }

        $scheduleBlock = '';
        if (! empty($installmentSchedule)) {
            $lines = [];
            foreach ($installmentSchedule as $item) {
                $num = (int) ($item['number'] ?? 1);
                $tot = (int) ($item['total'] ?? $cuotasCount);
                $due = Carbon::parse((string) $item['due_date'])->format('d/m/Y');
                $amt = number_format((float) $item['amount'], 2);
                $lines[] = "   ▪ Cuota {$num}/{$tot}: *{$due}* — *\${$amt} USD*";
            }
            $scheduleBlock = "\n📅 *Cronograma de Cuotas ({$cuotasCount}):*\n" . implode("\n", $lines) . "\n";
        } else {
            $dueFormatted = $entry->due_date ? Carbon::parse($entry->due_date)->format('d/m/Y') : 'Por definir';
            $scheduleBlock = "\n📅 *Vencimiento:* {$dueFormatted} ({$cuotasCount} cuota/s)\n";
        }

        $message = "📒 *COMPROBANTE DE VENTA A CRÉDITO — {$storeName}*\n\n"
            . "Hola *{$customer->full_name}*, hemos registrado tu compra a crédito:\n"
            . "• *Orden:* {$orderNumber}\n"
            . $productsBlock
            . "\n💰 *Resumen Financiero:*\n"
            . $taxBreakdownLines
            . "• *Monto Total de la Venta:* \${$totalSaleFmt} USD\n"
            . "• *Inicial Abonada Hoy:* \${$initialFmt} USD\n"
            . "• *Monto Financiado a Crédito:* \${$financedFmt} USD (Bs. {$financedVes})\n"
            . "• *Número de Cuotas:* {$cuotasCount} cuota(s) semanal(es)\n"
            . $scheduleBlock
            . "\n📌 *Saldo Deudor Total Actual:* *\${$newBalUsd} USD*\n\n"
            . "Gracias por tu confianza en *{$storeName}*.";

        $this->dispatchMultichannel(
            customer: $customer,
            orderId: $entry->order_id ?? (string) $customer->id,
            subject: "Comprobante de Crédito {$orderNumber} — {$storeName}",
            messageText: $message,
            contextTag: 'CREDIT_GRANTED'
        );
    }

    public function notifyPaymentAbono(
        Customer $customer,
        CustomerLedgerEntry $entry,
        ?string $tenantUuid = null
    ): void {
        $storeName = $this->resolveStoreName($tenantUuid);
        $bcv = $this->bcvRateService->getCurrentRate();
        $paidUsd = number_format((float) $entry->amount, 2);
        $paidVes = $this->bcvRateService->convertUsdToVes((string) $entry->amount, $bcv['rate_ves'], 2);
        $remBalUsd = number_format((float) $entry->balance_after, 2);
        $isPaidOff = ((float) $entry->balance_after) <= 0.009;
        $refLine = $entry->reference ? "\n• *Referencia:* {$entry->reference}" : '';

        $statusBanner = $isPaidOff
            ? "✅ *¡Cuenta saldada en su totalidad!* Tu saldo actual es *\$0.00 USD*."
            : "📌 *Saldo Pendiente Restante:* *\${$remBalUsd} USD*";

        $message = "💵 *RECIBO DE ABONO A CUENTA — {$storeName}*\n\n"
            . "Hola *{$customer->full_name}*, confirmamos la recepción de tu pago:\n"
            . "• *Monto Abonado:* \${$paidUsd} USD (Bs. {$paidVes}){$refLine}\n"
            . "• {$statusBanner}\n\n"
            . "Agradecemos tu puntualidad y preferencia en *{$storeName}*.";

        $this->dispatchMultichannel(
            customer: $customer,
            orderId: (string) $customer->id,
            subject: "Recibo de Abono (\${$paidUsd} USD) — {$storeName}",
            messageText: $message,
            contextTag: 'CREDIT_ABONO'
        );
    }

    public function notifyDueReminder(
        Customer $customer,
        CustomerLedgerEntry $entry,
        string $stage,
        int $daysOverdue = 0,
        ?string $tenantUuid = null
    ): void {
        $storeName = $this->resolveStoreName($tenantUuid);
        $bcv = $this->bcvRateService->getCurrentRate();
        $cuotaUsd = number_format((float) $entry->amount, 2);
        $balUsd = number_format((float) $customer->current_balance, 2);
        $balVes = $this->bcvRateService->convertUsdToVes((string) $customer->current_balance, $bcv['rate_ves'], 2);
        $dueFormatted = $entry->due_date ? Carbon::parse($entry->due_date)->format('d/m/Y') : 'Hoy';
        $concept = $entry->notes ? " ({$entry->notes})" : '';

        if ($stage === 'upcoming_1d') {
            $header = "⏰ *RECORDATORIO PREVENTIVO DE CUOTA — {$storeName}*";
            $detail = "Te recordamos amablemente que mañana *{$dueFormatted}* vence tu cuota{$concept} por *\${$cuotaUsd} USD*.";
            $subject = "Recordatorio: Tu cuota vence mañana ({$dueFormatted}) — {$storeName}";
        } elseif ($stage === 'due_today') {
            $header = "📅 *VENCIMIENTO DE CUOTA HOY — {$storeName}*";
            $detail = "Hoy *{$dueFormatted}* es la fecha límite pautada para el pago de tu cuota{$concept} por *\${$cuotaUsd} USD*.";
            $subject = "Hoy vence tu cuota en {$storeName}";
        } else {
            $diasTxt = $daysOverdue === 1 ? '1 día de atraso' : "{$daysOverdue} días de atraso";
            $header = "⚠️ *AVISO DE CUOTA VENCIDA ({$diasTxt}) — {$storeName}*";
            $detail = "Tu cuota{$concept} por *\${$cuotaUsd} USD* presenta vencimiento desde el *{$dueFormatted}* ({$diasTxt}). Por favor realiza tu pago a la brevedad.";
            $subject = "Aviso de Cuota Vencida ({$diasTxt}) — {$storeName}";
        }

        $message = "{$header}\n\n"
            . "Hola *{$customer->full_name}*,\n"
            . "{$detail}\n\n"
            . "• *Monto de la Cuota:* \${$cuotaUsd} USD\n"
            . "• *Saldo Deudor Total:* \${$balUsd} USD (Bs. {$balVes} a tasa BCV)\n"
            . "• *Fecha de Vencimiento:* {$dueFormatted}\n\n"
            . "Si ya realizaste tu pago, por favor envíanos el comprobante para actualizar tu estado de cuenta.";

        $this->dispatchMultichannel(
            customer: $customer,
            orderId: $entry->order_id ?? (string) $customer->id,
            subject: $subject,
            messageText: $message,
            contextTag: 'CREDIT_REMINDER_' . strtoupper($stage)
        );
    }

    private function dispatchMultichannel(
        Customer $customer,
        string $orderId,
        string $subject,
        string $messageText,
        string $contextTag
    ): void {
        if (! empty($customer->phone)) {
            try {
                $driver = $this->whatsAppFactory->make();
                $res = $driver->sendTextMessage((string) $customer->phone, $messageText);

                try {
                    $this->notificationLogger->log(
                        orderId: $orderId,
                        channel: 'whatsapp_' . strtolower($contextTag),
                        recipient: $res->recipientE164,
                        externalMessageId: $res->externalMessageId,
                        status: 'sent'
                    );
                } catch (Throwable) {
                }
            } catch (Throwable $e) {
                Log::warning("Fallo notificación WhatsApp ({$contextTag}) para cliente {$customer->id}: " . $e->getMessage());
            }
        }

        if (! empty($customer->email) && filter_var($customer->email, FILTER_VALIDATE_EMAIL)) {
            try {
                $plainBody = str_replace('*', '', $messageText);
                Mail::raw($plainBody, static function ($mail) use ($customer, $subject): void {
                    $mail->to((string) $customer->email, (string) $customer->full_name)
                        ->subject($subject);
                });

                try {
                    $this->notificationLogger->log(
                        orderId: $orderId,
                        channel: 'email_' . strtolower($contextTag),
                        recipient: (string) $customer->email,
                        externalMessageId: null,
                        status: 'sent'
                    );
                } catch (Throwable) {
                }
            } catch (Throwable $e) {
                try {
                    $this->notificationLogger->log(
                        orderId: $orderId,
                        channel: 'email_' . strtolower($contextTag),
                        recipient: (string) $customer->email,
                        externalMessageId: null,
                        status: 'failed',
                        errorMessage: $e->getMessage()
                    );
                } catch (Throwable) {
                }
                Log::warning("Fallo notificación Email ({$contextTag}) para cliente {$customer->id}: " . $e->getMessage());
            }
        }
    }

    /**
     * Notifica al cliente por WhatsApp y Correo cuando su solicitud online fue aprobada,
     * incluyendo el enlace público para aceptar condiciones y reportar la inicial electrónica.
     */
    public function notifyCreditApplicationApproved(\App\Models\Order $order, string $approvalUrl, int $validityHours, ?string $tenantUuid = null): void
    {
        $storeName = $this->resolveStoreName($tenantUuid);
        $downFmt = number_format((float) ($order->credit_down_payment_amount ?? 0), 2);
        $finFmt = number_format((float) ($order->credit_financed_amount ?? 0), 2);
        $cuotas = max(1, (int) ($order->credit_installments_count ?? 1));

        $waMessage = "✅ *¡Crédito Aprobado en {$storeName}!*

"
            . "Hola {$order->customer_name}, tu solicitud *#{$order->order_number}* fue aprobada.
"
            . "💵 *Inicial a pagar:* \${$downFmt} USD
"
            . "🧾 *Saldo financiado:* \${$finFmt} USD en {$cuotas} cuota(s) semanal(es)
"
            . "⏱️ *Vigencia:* {$validityHours} horas

"
            . "Acepta las condiciones y reporta tu inicial electrónica aquí:
{$approvalUrl}";

        if (! empty($order->customer_phone)) {
            try {
                $driver = $this->whatsAppFactory->make();
                $res = $driver->sendTextMessage((string) $order->customer_phone, $waMessage);
                try {
                    $this->notificationLogger->log(
                        orderId: (string) $order->id,
                        channel: 'whatsapp_credit_approved',
                        recipient: $res->recipientE164,
                        externalMessageId: $res->externalMessageId,
                        status: 'sent'
                    );
                } catch (Throwable) {
                }
            } catch (Throwable $e) {
                Log::warning('Error enviando WhatsApp de crédito aprobado: ' . $e->getMessage());
            }
        }

        if (! empty($order->customer_email)) {
            try {
                Mail::raw($waMessage, function ($mail) use ($order, $storeName) {
                    $mail->to((string) $order->customer_email)
                        ->subject("✅ Crédito Aprobado #{$order->order_number} - {$storeName}");
                });
                try {
                    $this->notificationLogger->log(
                        orderId: (string) $order->id,
                        channel: 'email_credit_approved',
                        recipient: (string) $order->customer_email,
                        externalMessageId: null,
                        status: 'sent'
                    );
                } catch (Throwable) {
                }
            } catch (Throwable $e) {
                Log::warning('Error enviando Correo de crédito aprobado: ' . $e->getMessage());
            }
        }
    }

    /**
     * Notifica al cliente por WhatsApp y Correo cuando su solicitud online fue rechazada.
     */
    public function notifyCreditApplicationRejected(\App\Models\Order $order, string $reason, ?string $tenantUuid = null): void
    {
        $storeName = $this->resolveStoreName($tenantUuid);
        $msg = "ℹ️ *Actualización de solicitud #{$order->order_number} - {$storeName}*

"
            . "Hola {$order->customer_name}, en esta oportunidad tu solicitud de crédito no pudo ser aprobada.
"
            . "📝 *Motivo:* {$reason}

"
            . "Puedes completar tu compra por nuestros métodos de pago habituales.";

        if (! empty($order->customer_phone)) {
            try {
                $driver = $this->whatsAppFactory->make();
                $driver->sendTextMessage((string) $order->customer_phone, $msg);
            } catch (Throwable $e) {
                Log::warning('Error enviando WhatsApp de crédito rechazado: ' . $e->getMessage());
            }
        }

        if (! empty($order->customer_email)) {
            try {
                Mail::raw($msg, function ($mail) use ($order, $storeName) {
                    $mail->to((string) $order->customer_email)
                        ->subject("Actualización de solicitud de crédito #{$order->order_number} - {$storeName}");
                });
            } catch (Throwable $e) {
                Log::warning('Error enviando Correo de crédito rechazado: ' . $e->getMessage());
            }
        }
    }
}
