<?php

declare(strict_types=1);

namespace App\Services\Commerce\Gateways;

use App\Contracts\PaymentGatewayInterface;
use App\DTOs\PaymentSessionDTO;
use App\Models\Order;
use App\Models\PaymentReceipt;
use App\Services\Commerce\ReceiptStorageService;
use App\Services\Tenant\BcvExchangeRateService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Estrategia de Cobro: Pago Móvil Interbancario con Conversión Exacta BCV (BCMath).
 * Captura la declaración de pago del comprador, valida el monto contra la Tasa Oficial BCV vigente
 * (respetando Fecha Valor), persiste el capture bancario y retiene la orden en espera de verificación.
 */
class SinglePagoMovilGatewayService implements PaymentGatewayInterface
{
    public function __construct(
        private readonly ReceiptStorageService $storageService,
        private readonly BcvExchangeRateService $bcvRateService
    ) {}

    public function createCharge(Order $order, array $context = []): PaymentSessionDTO
    {
        $pagoMovilData = $context['pago_movil'] ?? [];

        if (empty($pagoMovilData)) {
            throw ValidationException::withMessages([
                'pago_movil' => ['Debe suministrar los datos del comprobante de Pago Móvil.'],
            ]);
        }

        // 1. Obtener Tasa Oficial BCV vigente (value_date <= hoy en America/Caracas) y calcular equivalente en Bs. con BCMath
        $bcvRateInfo = $this->bcvRateService->getCurrentRate();
        $rateVes = $bcvRateInfo['rate_ves'];
        $orderTotalUsd = bcadd((string) $order->grand_total, '0', 4);
        $expectedTotalVes = $this->bcvRateService->convertUsdToVes($orderTotalUsd, $rateVes, 2);
        $expectedTotalVes4 = bcadd($expectedTotalVes, '0', 4);

        $rawReported = str_replace(',', '.', trim((string) ($pagoMovilData['amount'] ?? '0')));
        $reportedAmount = bcadd($rawReported, '0', 4);
        $reportedCurrency = strtoupper(trim((string) ($pagoMovilData['currency'] ?? '')));

        // 2. Validación estricta con BCMath:
        //    Acepta el monto exacto en Bolívares (Bs. calculado con tasa BCV vigente) o en USD para compatibilidad retroactiva
        $matchesVes = bccomp($reportedAmount, $expectedTotalVes4, 2) === 0;
        $matchesUsd = $reportedCurrency !== 'VES' && bccomp($reportedAmount, $orderTotalUsd, 2) === 0;

        if (! $matchesVes && ! $matchesUsd) {
            $orderUsdFormatted = bcadd($orderTotalUsd, '0', 2);
            $reportedFormatted = bcadd($reportedAmount, '0', 2);

            throw ValidationException::withMessages([
                'pago_movil.amount' => [
                    "El monto reportado ({$reportedFormatted}) no coincide con el total exacto del pedido (Bs. {$expectedTotalVes} / $ {$orderUsdFormatted} a tasa BCV Bs. {$rateVes}).",
                ],
            ]);
        }

        // 3. Procesar y guardar el capture físico de la imagen en el almacenamiento aislado del tenant
        $receiptImagePath = null;
        if (isset($pagoMovilData['receipt_image']) && $pagoMovilData['receipt_image'] instanceof UploadedFile) {
            $tenantUuid = (string) app('current_tenant')->uuid;
            $receiptImagePath = $this->storageService->storeReceipt(
                $pagoMovilData['receipt_image'],
                $tenantUuid,
                (string) $order->id
            );
        }

        // 4. Persistir la declaración del pago móvil vinculada a la orden
        PaymentReceipt::create([
            'order_id'           => $order->id,
            'bank_code'          => $pagoMovilData['bank_code'],
            'id_number'          => strtoupper(trim((string) $pagoMovilData['id_number'])),
            'phone_number'       => trim((string) $pagoMovilData['phone_number']),
            'reference'          => trim((string) $pagoMovilData['reference']),
            'amount'             => $reportedAmount,
            'payment_date'       => Carbon::parse($pagoMovilData['payment_date'])->toDateString(),
            'receipt_image_path' => $receiptImagePath,
            'status'             => 'pending_verification',
        ]);

        return new PaymentSessionDTO(
            paymentTier: (string) ($order->payment_tier ?: 'single'),
            paymentMethod: 'pago_movil',
            paymentIntentId: 'PM-' . strtoupper(trim((string) $pagoMovilData['reference'])),
            clientSecret: null,
            redirectUrl: null,
            metadata: [
                'reference'         => $pagoMovilData['reference'],
                'bank_code'         => $pagoMovilData['bank_code'],
                'amount_usd'        => bcadd($orderTotalUsd, '0', 2),
                'amount_ves'        => $expectedTotalVes,
                'exchange_rate_ves' => $rateVes,
                'value_date'        => $bcvRateInfo['value_date'],
            ]
        );
    }

    public function handleWebhook(Request $request): array
    {
        // En Pago Móvil, la liquidación es manual a través del módulo administrativo (/orders)
        return ['status' => 'manual_approval_required'];
    }

    public function refund(string $transactionId, string $amount): bool
    {
        return false;
    }
}
