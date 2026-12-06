<?php

declare(strict_types=1);

namespace App\Contracts;

use App\DTOs\PaymentSessionDTO;
use App\Models\Order;
use Illuminate\Http\Request;

/**
 * Contrato de Dominio para el Patrón Strategy de Pagos (RN-E08-01.1).
 * Desacopla la creación de órdenes del proveedor de liquidación (Stripe, Mercado Pago o Pago Móvil Manual).
 */
interface PaymentGatewayInterface
{
    /**
     * Inicializa el cobro o registra la intención transaccional.
     *
     * @param Order $order Orden creada en estado pending.
     * @param array<string, mixed> $context Metadatos adicionales (datos del pago móvil, capture, etc.).
     * @return PaymentSessionDTO
     */
    public function createCharge(Order $order, array $context = []): PaymentSessionDTO;

    /**
     * Valida la autenticidad y procesa la notificación de liquidación.
     */
    public function handleWebhook(Request $request): array;

    /**
     * Procesa la reversión o reembolso de un cobro.
     */
    public function refund(string $transactionId, string $amount): bool;
}