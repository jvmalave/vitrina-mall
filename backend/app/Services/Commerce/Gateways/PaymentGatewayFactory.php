<?php

declare(strict_types=1);

namespace App\Services\Commerce\Gateways;

use App\Contracts\PaymentGatewayInterface;
use InvalidArgumentException;

class PaymentGatewayFactory
{
    public function __construct(
        private readonly SinglePagoMovilGatewayService $pagoMovilService,
        private readonly StripeGatewayService $stripeService,
        private readonly ManualAlternativeGatewayService $manualAlternativeService,
        private readonly ?CommunityCreditGatewayService $communityCreditService = null
    ) {}

    /**
     * Resuelve la implementación concreta de PaymentGatewayInterface según el método y modalidad elegidos.
     */
    public function make(string $paymentTier, string $paymentMethod): PaymentGatewayInterface
    {
        $normalizedTier = strtolower(trim($paymentTier));
        $normalizedMethod = strtolower(trim($paymentMethod));

        if ($normalizedMethod === 'pago_movil') {
            return $this->pagoMovilService;
        }

        if (in_array($normalizedMethod, ['cash_usd', 'zelle', 'binance'], true)) {
            return $this->manualAlternativeService;
        }

        if ($normalizedMethod === 'credit') {
            return $this->communityCreditService ?? app(CommunityCreditGatewayService::class);
        }

        if ($normalizedTier === 'single') {
            return $this->pagoMovilService;
        }

        return match ($normalizedMethod) {
            'stripe' => $this->stripeService,
            default  => throw new InvalidArgumentException("La pasarela [{$paymentMethod}] no está implementada para la modalidad [{$paymentTier}]."),
        };
    }
}
