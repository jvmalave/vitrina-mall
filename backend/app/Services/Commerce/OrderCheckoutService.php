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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class OrderCheckoutService
{
    public function __construct(
        private readonly PaymentGatewayFactory $gatewayFactory,
        private readonly CouponCalculationService $couponCalculationService,
        private readonly TaxResolutionService $taxResolutionService
    ) {}

    /**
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
        $storeDefaultTaxRate = $this->taxResolutionService->getStoreDefaultTaxRate();

        $result = DB::transaction(function () use ($validatedData, $paymentTier, $paymentMethod, $rawCartItems, $cartToken, $authUserId, $storeDefaultTaxRate) {
            $variantIds = array_column($rawCartItems, 'variant_id');
            $quantitiesByVariant = array_column($rawCartItems, 'quantity', 'variant_id');

            /** @var \Illuminate\Database\Eloquent\Collection<int, ProductVariant> $variants */
            $variants = ProductVariant::query()
                ->with(['product.category', 'attributeValues'])
                ->whereIn('id', $variantIds)
                ->lockForUpdate()
                ->get();

            if ($variants->count() !== count($variantIds)) {
                throw new ConflictHttpException('Uno o más productos del carrito ya no se encuentran disponibles en la tienda.');
            }

            foreach ($variants as $variant) {
                $requestedQty = (int) ($quantitiesByVariant[$variant->id] ?? 1);
                if ($variant->stock < $requestedQty) {
                    throw new ConflictHttpException(
                        "Stock insuficiente para el artículo [{$variant->sku}]. Disponibles: {$variant->stock}, solicitados: {$requestedQty}."
                    );
                }
            }

            $subtotalAccumulator = '0.0000';
            $calculationItems = [];
            $taxInputLines = [];
            $resolvedLineRates = [];

            foreach ($variants as $variant) {
                $requestedQty = (int) $quantitiesByVariant[$variant->id];
                $effectivePrice = $variant->getEffectivePrice();
                $lineTotal = bcmul($effectivePrice, (string) $requestedQty, 4);
                $subtotalAccumulator = bcadd($subtotalAccumulator, $lineTotal, 4);

                $lineTaxRate = $this->taxResolutionService->resolveEffectiveRateForProduct($variant->product, $storeDefaultTaxRate);
                $resolvedLineRates[$variant->id] = $lineTaxRate;

                $calculationItems[] = [
                    'product_id'      => (string) $variant->product_id,
                    'category_id'     => $variant->product ? (int) $variant->product->category_id : 0,
                    'price'           => (float) $effectivePrice,
                    'quantity'        => $requestedQty,
                    'is_flash_active' => $variant->isFlashActiveNow(),
                ];

                $taxInputLines[] = [
                    'line_subtotal' => $lineTotal,
                    'tax_rate'      => $lineTaxRate,
                ];
            }

            // Evaluación de Cupón de Descuento (si fue provisto)
            $discountAmount = '0.0000';
            $couponId = null;
            $appliedCouponCode = null;

            if (! empty($validatedData['coupon_code'])) {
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

            // Desglose Fiscal de 3 Niveles con BCMath (Base Exenta 0% vs Base Gravada + IVA)
            $taxBreakdown = $this->taxResolutionService->calculateBreakdown(
                lines: $taxInputLines,
                discountAmount: $discountAmount,
                taxEnabled: true
            );

            $orderNumber = 'AP-' . date('Ymd') . '-' . strtoupper(Str::random(6));

            $bcvSvc = app(\App\Services\Tenant\BcvExchangeRateService::class);
            $bcvSaleRate = (string) ($bcvSvc->getCurrentRate()['rate_ves'] ?? '1.0000');

            /** @var Order $order */
            $order = Order::create([
                'id'               => (string) Str::uuid(),
                'user_id'          => $authUserId,
                'order_number'     => $orderNumber,
                'status'           => 'pending',
                'payment_method'   => $paymentMethod,
                'payment_tier'     => $paymentTier,
                'subtotal'         => $taxBreakdown['subtotal'],
                'exempt_subtotal'  => $taxBreakdown['exempt_subtotal'],
                'taxable_subtotal' => $taxBreakdown['taxable_subtotal'],
                'discount_amount'  => $taxBreakdown['discount_amount'],
                'tax_amount'       => $taxBreakdown['tax_amount'],
                'grand_total'          => $taxBreakdown['grand_total'],
                'bcv_rate_at_sale'     => $bcvSaleRate,
                'exempt_subtotal_ves'  => $bcvSvc->convertUsdToVes((string) $taxBreakdown['exempt_subtotal'], $bcvSaleRate, 2),
                'taxable_subtotal_ves' => $bcvSvc->convertUsdToVes((string) $taxBreakdown['taxable_subtotal'], $bcvSaleRate, 2),
                'tax_amount_ves'       => $bcvSvc->convertUsdToVes((string) $taxBreakdown['tax_amount'], $bcvSaleRate, 2),
                'grand_total_ves'      => $bcvSvc->convertUsdToVes((string) $taxBreakdown['grand_total'], $bcvSaleRate, 2),
                'currency'         => 'USD',
                'coupon_id'        => $couponId,
                'coupon_code'      => $appliedCouponCode,
                'customer_name'    => trim((string) $validatedData['customer_name']),
                'customer_email'   => trim((string) $validatedData['customer_email']),
                'customer_phone'   => trim((string) $validatedData['customer_phone']),
                'shipping_address' => $validatedData['shipping_address'] ?? null,
                'billing_address'  => $validatedData['billing_address'] ?? null,
            ]);

            foreach ($variants as $idx => $variant) {
                $requestedQty = (int) $quantitiesByVariant[$variant->id];
                $unitPrice = $variant->getEffectivePrice();
                $lineSubtotal = bcmul($unitPrice, (string) $requestedQty, 4);
                $lineComputed = $taxBreakdown['lines'][$idx];

                OrderItem::create([
                    'order_id'           => $order->id,
                    'product_id'         => $variant->product_id,
                    'variant_id'         => $variant->id,
                    'product_name'       => $variant->product ? $variant->product->name : 'Producto',
                    'sku'                => $variant->sku,
                    'unit_price'         => number_format((float) $unitPrice, 4, '.', ''),
                    'quantity'           => $requestedQty,
                    'line_subtotal'      => number_format((float) $lineSubtotal, 4, '.', ''),
                    'tax_rate'           => $lineComputed['tax_rate'],
                    'tax_amount'         => $lineComputed['tax_amount'],
                    'variant_attributes' => $variant->relationLoaded('attributeValues')
                        ? $variant->attributeValues->pluck('value', 'id')->toArray()
                        : null,
                ]);
            }

            $gatewayStrategy = $this->gatewayFactory->make($paymentTier, $paymentMethod);
            $paymentSession = $gatewayStrategy->createCharge($order, $validatedData);

            if ($paymentSession->paymentIntentId !== null) {
                $order->update([
                    'payment_intent_id' => $paymentSession->paymentIntentId,
                ]);
            }

            if (! empty($cartToken)) {
                $tenantUuid = (string) app('current_tenant')->uuid;
                DB::connection()->getPdo();
                rescue(fn () => \Illuminate\Support\Facades\Redis::del("cart:{$tenantUuid}:{$cartToken}"));
            }

            return [
                'order'           => $order->fresh(['items', 'paymentReceipt']),
                'payment_session' => $paymentSession,
            ];
        });

        if (app()->bound('current_tenant')) {
            $tenantUuid = (string) app('current_tenant')->uuid;
            OrderCreatedEvent::dispatch((string) $result['order']->id, $tenantUuid);
        }

        return $result;
    }
}
