<?php

declare(strict_types=1);

namespace App\Services\Commerce\Gateways;

use App\Contracts\PaymentGatewayInterface;
use App\DTOs\PaymentSessionDTO;
use App\Models\Order;
use Illuminate\Http\Request;

/**
 * Estrategia de Cobro: Modalidad Pro (Procesamiento Automatizado con Pasarela Stripe).
 */
class StripeGatewayService implements PaymentGatewayInterface
{
    public function createCharge(Order $order, array $context = []): PaymentSessionDTO
    {
        // Conversión a centavos según estándar de pasarela
        $amountCents = (int) bcmul((string) $order->grand_total, '100', 0);

        // Mock/Stub representativo de Stripe PaymentIntent
        $intentId = 'pi_' . bin2hex(random_bytes(12));
        $clientSecret = $intentId . '_secret_' . bin2hex(random_bytes(8));

        return new PaymentSessionDTO(
            paymentTier: 'pro',
            paymentMethod: 'stripe',
            paymentIntentId: $intentId,
            clientSecret: $clientSecret,
            redirectUrl: null,
            metadata: [
                'amount_cents' => $amountCents,
                'currency'     => $order->currency,
            ]
        );
    }

    public function handleWebhook(Request $request): array
    {
        return ['status' => 'handled'];
    }

    public function refund(string $transactionId, string $amount): bool
    {
        return true;
    }
}