<?php

declare(strict_types=1);

namespace App\Services\Commerce\Gateways;

use App\Contracts\PaymentGatewayInterface;
use App\DTOs\PaymentSessionDTO;
use App\Models\Order;
use App\Models\PaymentReceipt;
use App\Services\Commerce\ReceiptStorageService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/**
 * Estrategia de Cobro para métodos manuales alternativos del comercio:
 * Efectivo USD (cash_usd), Zelle (zelle) y Binance Pay (binance).
 */
class ManualAlternativeGatewayService implements PaymentGatewayInterface
{
    public function __construct(
        private readonly ReceiptStorageService $storageService
    ) {}

    public function createCharge(Order $order, array $context = []): PaymentSessionDTO
    {
        $method = strtolower(trim((string) ($order->payment_method ?: 'cash_usd')));
        $manualData = $context['manual_payment'] ?? [];

        if ($method === 'cash_usd') {
            $intentId = 'CASH-' . strtoupper(substr(str_replace('-', '', (string) $order->id), 0, 8));

            return new PaymentSessionDTO(
                paymentTier: (string) ($order->payment_tier ?: 'single'),
                paymentMethod: 'cash_usd',
                paymentIntentId: $intentId,
                clientSecret: null,
                redirectUrl: null,
                metadata: [
                    'amount_usd' => bcadd((string) $order->grand_total, '0', 2),
                    'mode'       => 'cash_on_delivery_or_pickup',
                ]
            );
        }

        // Zelle o Binance: guardar comprobante si viene adjunto y registrar en payment_receipts
        $receiptImagePath = null;
        if (isset($manualData['receipt_image']) && $manualData['receipt_image'] instanceof UploadedFile) {
            $tenantUuid = (string) app('current_tenant')->uuid;
            $receiptImagePath = $this->storageService->storeReceipt(
                $manualData['receipt_image'],
                $tenantUuid,
                (string) $order->id
            );
        }

        $reference = trim((string) ($manualData['reference'] ?? 'MANUAL-' . time()));
        $payerId = trim((string) ($manualData['payer_identifier'] ?? 'N/A'));
        $prefix = $method === 'zelle' ? 'ZELLE' : 'BINANCE';

        PaymentReceipt::create([
            'order_id'           => $order->id,
            'bank_code'          => $prefix,
            'id_number'          => substr($payerId, 0, 20),
            'phone_number'       => substr((string) ($order->customer_phone ?? 'N/A'), 0, 25),
            'reference'          => substr($reference, 0, 50),
            'amount'             => bcadd((string) $order->grand_total, '0', 4),
            'payment_date'       => Carbon::now('America/Caracas')->toDateString(),
            'receipt_image_path' => $receiptImagePath,
            'status'             => 'pending_verification',
        ]);

        return new PaymentSessionDTO(
            paymentTier: (string) ($order->payment_tier ?: 'single'),
            paymentMethod: $method,
            paymentIntentId: $prefix . '-' . strtoupper($reference),
            clientSecret: null,
            redirectUrl: null,
            metadata: [
                'reference'        => $reference,
                'payer_identifier' => $payerId,
                'amount_usd'       => bcadd((string) $order->grand_total, '0', 2),
            ]
        );
    }

    public function handleWebhook(Request $request): array
    {
        return ['status' => 'manual_approval_required'];
    }

    public function refund(string $transactionId, string $amount): bool
    {
        return false;
    }
}
