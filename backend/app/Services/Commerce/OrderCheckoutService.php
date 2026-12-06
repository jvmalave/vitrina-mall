<?php

declare(strict_types=1);

namespace App\Services\Commerce;

use App\DTOs\FinancialBreakdownDTO;
use App\Events\Commerce\OrderCreatedEvent;
use App\DTOs\PaymentSessionDTO;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductVariant;
use App\Services\Commerce\Gateways\PaymentGatewayFactory;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Servicio Orquestador de Checkout Transaccional (US-E08-01).
 *
 * Cumplimiento de Reglas:
 * - RN-E08-01.1: Desacoplamiento de pasarelas mediante el patrón Strategy.
 * - RN-E08-01.2: Inmutabilidad estricta del snapshot en order_items (precios y atributos).
 * - RN-E07-02.1: Aritmética de alta precisión monetaria con BCMath.
 */
class OrderCheckoutService
{
    public function __construct(
        private readonly PaymentGatewayFactory $gatewayFactory,
        private readonly CouponCalculationService $couponCalculationService
    ) {}

    /**
     * Orquesta el checkout transaccional creando la orden, congelando los ítems
     * y delegando la inicialización del cobro a la estrategia seleccionada.
     *
     * @param array<string, mixed> $validatedData
     * @param string|null $cartToken
     * @param string|null $authUserId
     * @return array{order: Order, payment_session: PaymentSessionDTO}
     */
    public function processCheckout(
        array $validatedData,
        ?string $cartToken = null,
        ?string $authUserId = null
    ): array {
        $paymentTier = $validatedData['payment_tier'] ?? 'single';
        $paymentMethod = $validatedData['payment_method'] ?? 'pago_movil';
        $rawCartItems = $validatedData['cart_items'] ?? [];

        $result = DB::transaction(function () use ($validatedData, $paymentTier, $paymentMethod, $rawCartItems, $cartToken, $authUserId) {
            // 1. Verificación y Bloqueo Pesimista de Inventario (SELECT FOR UPDATE)
            $variantIds = array_column($rawCartItems, 'variant_id');
            $quantitiesByVariant = array_column($rawCartItems, 'quantity', 'variant_id');

            /** @var \Illuminate\Database\Eloquent\Collection<int, ProductVariant> $variants */
            $variants = ProductVariant::query()
                ->with('product')
                ->whereIn('id', $variantIds)
                ->lockForUpdate()
                ->get();

            if ($variants->count() !== count($variantIds)) {
                throw new ConflictHttpException('Uno o más productos del carrito ya no se encuentran disponibles en la tienda.');
            }

            // Validar stock físico suficiente por variante
            foreach ($variants as $variant) {
                $requestedQty = (int) ($quantitiesByVariant[$variant->id] ?? 1);
                if ($variant->stock < $requestedQty) {
                    throw new ConflictHttpException(
                        "Stock insuficiente para el artículo [{$variant->sku}]. Disponibles: {$variant->stock}, solicitados: {$requestedQty}."
                    );
                }
            }

            // 2. Cálculo Financiero de Subtotal e Ítems para Evaluación de Descuentos
            $subtotalAccumulator = '0.0000';
            $calculationItems = [];

            foreach ($variants as $variant) {
                $requestedQty = (int) $quantitiesByVariant[$variant->id];
                $effectivePrice = $variant->getEffectivePrice(); // Resuelve flash o base con formato estricto
                $lineTotal = bcmul($effectivePrice, (string) $requestedQty, 4);
                $subtotalAccumulator = bcadd($subtotalAccumulator, $lineTotal, 4);

                $calculationItems[] = [
                    'product_id'      => (string) $variant->product_id,
                    'category_id'     => $variant->product ? (int) $variant->product->category_id : 0,
                    'price'           => (float) $effectivePrice,
                    'quantity'        => $requestedQty,
                    'is_flash_active' => $variant->isFlashActiveNow(),
                ];
            }

            // 3. Evaluación de Cupón de Descuento (si fue provisto)
            $discountAmount = '0.0000';
            $couponId = null;
            $appliedCouponCode = null;

            if (!empty($validatedData['coupon_code'])) {
                /** @var FinancialBreakdownDTO $breakdown */
                $breakdown = $this->couponCalculationService->evaluateAndCalculate(
                    code: $validatedData['coupon_code'],
                    subtotal: $subtotalAccumulator,
                    userId: $authUserId,
                    taxRate: '0.16',
                    cartItems: $calculationItems
                );

                $discountAmount = number_format((float) $breakdown->discountAmount, 4, '.', '');
                $appliedCouponCode = $breakdown->appliedCouponCode;

                $coupon = Coupon::where('code', $appliedCouponCode)->first();
                $couponId = $coupon?->id;
            }

            // 4. Desglose Fiscal con BCMath (IVA 16%)
            $taxableBase = bcsub($subtotalAccumulator, $discountAmount, 4);
            if (bccomp($taxableBase, '0.0000', 4) === -1) {
                $taxableBase = '0.0000';
            }

            $taxAmount = bcmul($taxableBase, '0.16', 4);
            $grandTotal = bcadd($taxableBase, $taxAmount, 4);

            // 5. Creación de la Orden Transaccional (orders)
            $orderNumber = 'VM-' . date('Ymd') . '-' . strtoupper(Str::random(6));

            /** @var Order $order */
            $order = Order::create([
                'id'               => (string) Str::uuid(),
                'user_id'          => $authUserId,
                'order_number'     => $orderNumber,
                'status'           => 'pending',
                'payment_method'   => $paymentMethod,
                'payment_tier'     => $paymentTier,
                'subtotal'         => $subtotalAccumulator,
                'discount_amount'  => $discountAmount,
                'tax_amount'       => $taxAmount,
                'grand_total'      => $grandTotal,
                'currency'         => 'USD',
                'coupon_id'        => $couponId,
                'coupon_code'      => $appliedCouponCode,
                'customer_name'    => trim((string) $validatedData['customer_name']),
                'customer_email'   => trim((string) $validatedData['customer_email']),
                'customer_phone'   => trim((string) $validatedData['customer_phone']),
                'shipping_address' => $validatedData['shipping_address'] ?? null,
                'billing_address'  => $validatedData['billing_address'] ?? null,
            ]);

            // 6. Congelamiento de Snapshot Inmutable (order_items - RN-E08-01.2)
            foreach ($variants as $variant) {
                $requestedQty = (int) $quantitiesByVariant[$variant->id];
                $unitPrice = $variant->getEffectivePrice();
                $lineSubtotal = bcmul($unitPrice, (string) $requestedQty, 4);

                OrderItem::create([
                    'order_id'           => $order->id,
                    'product_id'         => $variant->product_id,
                    'variant_id'         => $variant->id,
                    'product_name'       => $variant->product ? $variant->product->name : 'Producto',
                    'sku'                => $variant->sku,
                    'unit_price'         => number_format((float) $unitPrice, 4, '.', ''),
                    'quantity'           => $requestedQty,
                    'line_subtotal'      => number_format((float) $lineSubtotal, 4, '.', ''),
                    'variant_attributes' => $variant->relationLoaded('attributeValues')
                        ? $variant->attributeValues->pluck('value', 'id')->toArray()
                        : null,
                ]);
            }

            // 7. Delegación Polimórfica a la Estrategia de Cobro
            $gatewayStrategy = $this->gatewayFactory->make($paymentTier, $paymentMethod);
            $paymentSession = $gatewayStrategy->createCharge($order, $validatedData);

            // 8. Actualizar Intención de Pago en la Orden
            if ($paymentSession->paymentIntentId !== null) {
                $order->update([
                    'payment_intent_id' => $paymentSession->paymentIntentId,
                ]);
            }

            // 9. Limpieza de Carrito Volátil en Redis (si aplica sesión anónima)
            if (!empty($cartToken)) {
                $tenantUuid = (string) app('current_tenant')->uuid;
                DB::connection()->getPdo(); // Mantener conexión viva
                rescue(fn () => \Illuminate\Support\Facades\Redis::del("cart:{$tenantUuid}:{$cartToken}"));
            }

            return [
                'order'           => $order->fresh(['items', 'paymentReceipt']),
                'payment_session' => $paymentSession,
            ];
        });

        // Despacho asíncrono post-commit hacia colas Redis (RN-E08-03.1)
        if (app()->bound('current_tenant')) {
            $tenantUuid = (string) app('current_tenant')->uuid;
            OrderCreatedEvent::dispatch((string) $result['order']->id, $tenantUuid);
        }

        return $result;
    }
}