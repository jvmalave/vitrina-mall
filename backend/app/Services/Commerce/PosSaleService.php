<?php

declare(strict_types=1);

namespace App\Services\Commerce;

use App\Events\Commerce\OrderPaidEvent;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductVariant;
use App\Services\Tenant\BcvExchangeRateService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class PosSaleService
{
    public function __construct(
        private readonly BcvExchangeRateService $bcvRateService,
        private readonly CustomerAccountService $customerAccountService,
        private readonly TaxResolutionService $taxResolutionService,
    ) {}

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function createPosSale(array $data, string $tenantUuid, string $operatorId): array
    {
        $rawItems = $data['items'] ?? [];
        $paymentMethod = (string) ($data['payment_method'] ?? 'pos_cash_usd');
        $paymentRef = trim((string) ($data['payment_reference'] ?? ''));
        $applyTax = (bool) ($data['apply_tax'] ?? true);
        $discountInput = number_format((float) ($data['discount_amount'] ?? 0), 4, '.', '');
        $customerId = ! empty($data['customer_id']) ? (string) $data['customer_id'] : null;

        $isCreditSale = ($paymentMethod === 'pos_credit');
        if ($isCreditSale && $customerId === null) {
            throw ValidationException::withMessages([
                'customer_id' => ['Para registrar una venta a crédito (fiado) debes seleccionar un cliente del directorio.'],
            ]);
        }

        $bcvInfo = $this->bcvRateService->getCurrentRate();
        $storeDefaultTaxRate = $this->taxResolutionService->getStoreDefaultTaxRate($tenantUuid !== '' ? $tenantUuid : null);

        return DB::transaction(function () use (
            $rawItems,
            $paymentMethod,
            $paymentRef,
            $applyTax,
            $discountInput,
            $customerId,
            $isCreditSale,
            $data,
            $tenantUuid,
            $operatorId,
            $bcvInfo,
            $storeDefaultTaxRate
        ) {
            /** @var Customer|null $customer */
            $customer = $customerId !== null ? Customer::findOrFail($customerId) : null;

            $customerName = $customer?->full_name
                ?? (trim((string) ($data['customer_name'] ?? '')) ?: 'Cliente Mostrador');
            $customerEmail = $customer?->email
                ?? (trim((string) ($data['customer_email'] ?? '')) ?: 'mostrador@vitrinamall.local');
            $customerPhone = $customer?->phone
                ?? (trim((string) ($data['customer_phone'] ?? '')) ?: '00000000000');

            $variantIds = array_column($rawItems, 'variant_id');
            $quantitiesById = array_column($rawItems, 'quantity', 'variant_id');

            /** @var \Illuminate\Database\Eloquent\Collection<int, ProductVariant> $variants */
            $variants = ProductVariant::query()
                ->with(['product.category', 'attributeValues'])
                ->whereIn('id', $variantIds)
                ->lockForUpdate()
                ->get();

            if ($variants->count() !== count($variantIds)) {
                throw new ConflictHttpException('Una o más variantes seleccionadas no existen en el inventario.');
            }

            foreach ($variants as $variant) {
                $qty = (int) ($quantitiesById[$variant->id] ?? 1);
                if ($variant->stock < $qty) {
                    throw new ConflictHttpException(
                        "Stock insuficiente para [{$variant->sku}]. Disponible: {$variant->stock}, solicitado: {$qty}."
                    );
                }
            }

            $preparedLines = [];
            $taxInputLines = [];

            foreach ($variants as $variant) {
                $qty = (int) ($quantitiesById[$variant->id]);
                $unitPrice = method_exists($variant, 'getEffectivePrice')
                    ? $variant->getEffectivePrice()
                    : number_format((float) $variant->price, 4, '.', '');
                $unitCost = number_format((float) ($variant->cost_price ?? 0), 4, '.', '');
                $lineSubtotal = bcmul($unitPrice, (string) $qty, 4);
                $effectiveTaxRate = $this->taxResolutionService->resolveEffectiveRateForProduct($variant->product, $storeDefaultTaxRate);

                $attrLabel = $variant->attributeValues->pluck('value')->implode(' / ');

                $preparedLines[] = [
                    'variant'            => $variant,
                    'product_id'         => $variant->product_id,
                    'variant_id'         => $variant->id,
                    'product_name'       => $variant->product?->name ?? 'Producto Mostrador',
                    'sku'                => $variant->sku,
                    'unit_price'         => $unitPrice,
                    'unit_cost'          => $unitCost,
                    'quantity'           => $qty,
                    'line_subtotal'      => $lineSubtotal,
                    'effective_tax_rate' => $effectiveTaxRate,
                    'attributes'         => $attrLabel !== '' ? ['variacion' => $attrLabel] : null,
                ];

                $taxInputLines[] = [
                    'line_subtotal' => $lineSubtotal,
                    'tax_rate'      => $effectiveTaxRate,
                ];
            }

            // Desglose tributario línea por línea (Base Exenta 0% vs Base Gravada + IVA)
            $couponId = null;
            $appliedCouponCode = null;
            $couponCodeInput = strtoupper(trim((string) ($data['coupon_code'] ?? '')));
            if ($couponCodeInput !== '') {
                $rawSubtotalForCoupon = '0.0000';
                $couponCartItems = [];
                $nowUtcCheck = Carbon::now('UTC');

                foreach ($preparedLines as $pl) {
                    $rawSubtotalForCoupon = bcadd($rawSubtotalForCoupon, (string) $pl['line_subtotal'], 4);
                    $variant = $pl['variant'] ?? null;
                    $catId = (int) DB::table('products')->where('id', (string) ($pl['product_id'] ?? ''))->value('category_id');

                    $isFlash = (bool) ($pl['is_flash_active'] ?? ($variant?->is_flash_active ?? false));
                    if (! $isFlash && $variant) {
                        $hasFlashPrice = isset($variant->flash_price) && (float) $variant->flash_price > 0;
                        $startsOk = empty($variant->flash_starts_at) || Carbon::parse($variant->flash_starts_at)->lte($nowUtcCheck);
                        $endsOk = empty($variant->flash_ends_at) || Carbon::parse($variant->flash_ends_at)->gte($nowUtcCheck);
                        $isFlash = $hasFlashPrice && $startsOk && $endsOk;
                    }

                    $couponCartItems[] = [
                        'product_id'      => (string) ($pl['product_id'] ?? ''),
                        'category_id'     => $catId,
                        'is_flash_active' => $isFlash,
                        'line_subtotal'   => (float) ($pl['line_subtotal'] ?? 0),
                        'subtotal'        => (float) ($pl['line_subtotal'] ?? 0),
                        'price'           => (float) ($pl['unit_price'] ?? 0),
                        'quantity'        => (int) ($pl['quantity'] ?? 1),
                    ];
                }

                $couponCalc = app(\App\Services\Commerce\CouponCalculationService::class)->evaluateAndCalculate(
                    code: $couponCodeInput,
                    subtotal: number_format((float) $rawSubtotalForCoupon, 2, '.', ''),
                    userId: null,
                    taxRate: '0.00',
                    cartItems: $couponCartItems
                );

                $couponDiscount = number_format((float) ($couponCalc->discountAmount ?? 0), 4, '.', '');
                // Imputar el descuento del cupón únicamente a las líneas elegibles (sin Oferta Flash)
                $eligibleIndices = [];
                $eligibleGrossTotal = '0.0000';
                foreach ($couponCartItems as $cIdx => $cItem) {
                    if (empty($cItem['is_flash_active'])) {
                        $eligibleIndices[] = $cIdx;
                        $eligibleGrossTotal = bcadd($eligibleGrossTotal, number_format((float) ($cItem['line_subtotal'] ?? 0), 4, '.', ''), 4);
                    }
                }
                if (count($eligibleIndices) > 0 && bccomp($eligibleGrossTotal, '0.0000', 4) === 1 && bccomp($couponDiscount, '0.0000', 4) === 1) {
                    $allocCoupon = '0.0000';
                    $lastEligiblePos = count($eligibleIndices) - 1;
                    foreach ($eligibleIndices as $posIdx => $lineIdx) {
                        if ($posIdx === $lastEligiblePos) {
                            $thisLineCoupon = bcsub($couponDiscount, $allocCoupon, 4);
                        } else {
                            $lineSubStr = number_format((float) ($couponCartItems[$lineIdx]['line_subtotal'] ?? 0), 4, '.', '');
                            $w = bcdiv($lineSubStr, $eligibleGrossTotal, 8);
                            $thisLineCoupon = bcmul($couponDiscount, $w, 4);
                            $allocCoupon = bcadd($allocCoupon, $thisLineCoupon, 4);
                        }
                        if (isset($taxInputLines[$lineIdx])) {
                            $taxInputLines[$lineIdx]['line_discount'] = $thisLineCoupon;
                        }
                    }
                } else {
                    $discountInput = bcadd($discountInput, $couponDiscount, 4);
                }
                $appliedCouponCode = (string) ($couponCalc->appliedCouponCode ?? $couponCodeInput);
                $couponRow = DB::table('coupons')->where('code', $appliedCouponCode)->first();
                if ($couponRow) {
                    $couponId = $couponRow->id;
                }
            }

            $taxBreakdown = $this->taxResolutionService->calculateBreakdown(
                lines: $taxInputLines,
                discountAmount: $discountInput,
                taxEnabled: $applyTax
            );

            $subtotalAcc = $taxBreakdown['subtotal'];
            $discountAmount = $taxBreakdown['discount_amount'];
            $exemptSubtotal = $taxBreakdown['exempt_subtotal'];
            $taxableSubtotal = $taxBreakdown['taxable_subtotal'];
            $taxAmount = $taxBreakdown['tax_amount'];
            $grandTotal = $taxBreakdown['grand_total'];
            $grandTotalVes = $this->bcvRateService->convertUsdToVes($grandTotal, $bcvInfo['rate_ves'], 2);

            $initialPaymentUsd = '0.0000';
            $financedAmountUsd = $grandTotal;
            $initialMethod = (string) ($data['initial_payment_method'] ?? 'pos_cash_usd');

            $isMixedPayment = ($paymentMethod === 'pos_mixed');
            $splitPayments = is_array($data['payments'] ?? null) ? $data['payments'] : [];
            if ($isMixedPayment) {
                if (count($splitPayments) < 2) {
                    throw ValidationException::withMessages([
                        'payments' => ['El pago mixto requiere al menos 2 medios de pago.'],
                    ]);
                }
                $paidSumUsd = 0.0;
                foreach ($splitPayments as $sp) {
                    $paidSumUsd += (float) ($sp['amount_usd'] ?? 0);
                }
                $paidSumUsd = round($paidSumUsd, 2);
                $expectedTotalUsd = round((float) $grandTotal, 2);
                if ($paidSumUsd + 0.01 < $expectedTotalUsd) {
                    throw ValidationException::withMessages([
                        'payments' => ["El monto abonado (\${$paidSumUsd}) es menor al total de la venta (\${$expectedTotalUsd})."],
                    ]);
                }
            }

            if ($isCreditSale) {
                $rawInitial = number_format((float) ($data['initial_payment_amount'] ?? 0), 4, '.', '');
                if (bccomp($rawInitial, '0.0000', 4) === -1) {
                    $rawInitial = '0.0000';
                }
                if (bccomp($rawInitial, $grandTotal, 4) >= 0) {
                    throw ValidationException::withMessages([
                        'initial_payment_amount' => ['La inicial debe ser menor al total de la venta.'],
                    ]);
                }
                $initialPaymentUsd = $rawInitial;
                $financedAmountUsd = bcsub($grandTotal, $initialPaymentUsd, 4);
            }

            $nowUtc = Carbon::now('UTC');
            $orderNumber = ($isCreditSale ? 'CR-' : 'PO-') . date('Ymd') . '-' . strtoupper(Str::random(6));
            $intentId = $isMixedPayment
                ? 'MIXED-' . strtoupper(Str::random(8))
                : ($paymentRef !== ''
                    ? 'PO-' . strtoupper($paymentRef)
                    : ($isCreditSale ? 'CR-' : 'PO-') . strtoupper(Str::random(8)));

            $recordedPayments = [];
            if ($isMixedPayment) {
                foreach ($splitPayments as $sp) {
                    $m = (string) ($sp['method'] ?? 'pos_cash_usd');
                    $amtUsd = round((float) ($sp['amount_usd'] ?? 0), 2);
                    $amtVes = isset($sp['amount_ves']) && (float) $sp['amount_ves'] > 0
                        ? round((float) $sp['amount_ves'], 2)
                        : ($bcvInfo['rate_ves'] > 0 ? round($amtUsd * (float) $bcvInfo['rate_ves'], 2) : 0.0);
                    $recordedPayments[] = [
                        'method'     => $m,
                        'amount_usd' => $amtUsd,
                        'amount_ves' => $amtVes,
                        'reference'  => trim((string) ($sp['reference'] ?? '')) ?: null,
                    ];
                }
            } elseif ($isCreditSale) {
                if ((float) $initialPaymentUsd > 0) {
                    $initUsd = round((float) $initialPaymentUsd, 2);
                    $recordedPayments[] = [
                        'method'     => $initialMethod,
                        'amount_usd' => $initUsd,
                        'amount_ves' => $bcvInfo['rate_ves'] > 0 ? round($initUsd * (float) $bcvInfo['rate_ves'], 2) : 0.0,
                        'reference'  => $paymentRef !== '' ? $paymentRef : null,
                        'is_initial' => true,
                    ];
                }
            } else {
                $amtUsd = round((float) $grandTotal, 2);
                $receivedRaw = isset($data['payment_received_amount']) && (float) $data['payment_received_amount'] > 0
                    ? round((float) $data['payment_received_amount'], 2)
                    : null;
                $isVesMethod = in_array($paymentMethod, ['pos_cash_ves', 'pos_pago_movil', 'pos_debit_card'], true);
                $amtVes = $isVesMethod && $receivedRaw !== null
                    ? $receivedRaw
                    : ($bcvInfo['rate_ves'] > 0 ? round($amtUsd * (float) $bcvInfo['rate_ves'], 2) : 0.0);
                $recordedPayments[] = [
                    'method'     => $paymentMethod,
                    'amount_usd' => $amtUsd,
                    'amount_ves' => $amtVes,
                    'reference'  => $paymentRef !== '' ? $paymentRef : null,
                ];
            }

            $posPaymentDetails = [
                'bcv_rate' => (float) ($bcvInfo['rate_ves'] ?? 0),
                'payments' => $recordedPayments,
            ];
            if ($isCreditSale) {
                $posPaymentDetails['credit'] = [
                    'initial_payment_usd'    => round((float) $initialPaymentUsd, 2),
                    'initial_payment_method' => $initialMethod,
                    'initial_reference'      => $paymentRef !== '' ? $paymentRef : null,
                    'financed_amount_usd'    => round((float) $financedAmountUsd, 2),
                    'installments_count'     => max(1, (int) ($data['installments_count'] ?? 1)),
                    'installment_frequency'  => (string) ($data['installment_frequency'] ?? 'weekly'),
                    'first_due_date'         => ! empty($data['due_date']) ? (string) $data['due_date'] : null,
                ];
            }

            $bcvSvc = app(\App\Services\Tenant\BcvExchangeRateService::class);
            $bcvSaleRate = (string) ($bcvSvc->getCurrentRate()['rate_ves'] ?? '1.0000');

            /** @var Order $order */
            $order = Order::create([
                'billing_address'   => ['pos_payment_details' => $posPaymentDetails],
                'id'                => (string) Str::uuid(),
                'user_id'           => null,
                'order_number'      => $orderNumber,
                'status'            => $isCreditSale ? 'credit_pending' : 'paid',
                'payment_method'    => $paymentMethod,
                'payment_tier'      => 'pos',
                'payment_intent_id' => $intentId,
                'subtotal'          => $subtotalAcc,
                'exempt_subtotal'   => $exemptSubtotal,
                'taxable_subtotal'  => $taxableSubtotal,
                'discount_amount'   => $discountAmount,
                'tax_amount'        => $taxAmount,
                'grand_total'          => $grandTotal,
                'bcv_rate_at_sale'     => $bcvSaleRate,
                'exempt_subtotal_ves'  => $bcvSvc->convertUsdToVes((string) $exemptSubtotal, $bcvSaleRate, 2),
                'taxable_subtotal_ves' => $bcvSvc->convertUsdToVes((string) $taxableSubtotal, $bcvSaleRate, 2),
                'tax_amount_ves'       => $bcvSvc->convertUsdToVes((string) $taxAmount, $bcvSaleRate, 2),
                'grand_total_ves'      => $bcvSvc->convertUsdToVes((string) $grandTotal, $bcvSaleRate, 2),
                'currency'          => 'USD',
                'coupon_id'         => $couponId,
                'coupon_code'       => $appliedCouponCode,
                'customer_name'     => $customerName,
                'customer_email'    => $customerEmail,
                'customer_phone'    => $customerPhone,
                'paid_at'           => $isCreditSale ? null : $nowUtc,
            ]);

            if ($couponId !== null) {
                foreach (['used_count', 'uses_count', 'current_uses', 'times_used', 'usage_count'] as $usageCol) {
                    if (\Illuminate\Support\Facades\Schema::hasColumn('coupons', $usageCol)) {
                        DB::table('coupons')->where('id', $couponId)->increment($usageCol);
                        break;
                    }
                }
            }

            foreach ($preparedLines as $idx => $line) {
                $lineComputed = $taxBreakdown['lines'][$idx];

                OrderItem::create([
                    'order_id'           => $order->id,
                    'product_id'         => $line['product_id'],
                    'variant_id'         => $line['variant_id'],
                    'product_name'       => $line['product_name'],
                    'sku'                => $line['sku'],
                    'unit_price'         => $line['unit_price'],
                    'unit_cost'          => $line['unit_cost'],
                    'quantity'           => $line['quantity'],
                    'line_subtotal'      => $line['line_subtotal'],
                    'tax_rate'           => $lineComputed['tax_rate'],
                    'tax_amount'         => $lineComputed['tax_amount'],
                    'variant_attributes' => $line['attributes'],
                ]);

                /** @var ProductVariant $v */
                $v = $line['variant'];
                $v->stock = max(0, ((int) $v->stock) - $line['quantity']);
                $v->save();
            }

            if ($isCreditSale && $customer !== null) {
                $installments = max(1, (int) ($data['installments_count'] ?? 1));
                $freq = (string) ($data['installment_frequency'] ?? 'weekly');
                $firstDueDate = ! empty($data['due_date']) ? (string) $data['due_date'] : null;

                $productSummaryLines = array_map(static function (array $l, int $idx) use ($taxBreakdown): string {
                    $varTxt = isset($l['attributes']['variacion']) ? " ({$l['attributes']['variacion']})" : '';
                    $subFmt = number_format((float) $l['line_subtotal'], 2);
                    $rate = (float) ($taxBreakdown['lines'][$idx]['tax_rate'] ?? 0);
                    $taxBadge = $rate <= 0 ? ' [Exento E]' : " [IVA {$rate}%]";
                    return "   • {$l['quantity']}x {$l['product_name']}{$varTxt} — \${$subFmt}{$taxBadge}";
                }, $preparedLines, array_keys($preparedLines));

                $this->customerAccountService->recordCreditCharge(
                    customerId: (string) $customer->id,
                    financedAmountUsd: $financedAmountUsd,
                    orderId: (string) $order->id,
                    notes: "Venta a crédito {$orderNumber}",
                    actorId: $operatorId,
                    firstDueDate: $firstDueDate,
                    installmentsCount: $installments,
                    installmentFrequency: $freq,
                    orderNumber: $orderNumber,
                    initialDownPaymentUsd: $initialPaymentUsd,
                    initialPaymentMethod: $initialMethod,
                    grandTotalUsd: $grandTotal,
                    productLines: $productSummaryLines,
                    subtotalUsd: $subtotalAcc,
                    discountUsd: $discountAmount,
                    taxUsd: $taxAmount
                );
            }

            $orderIdStr = (string) $order->id;
            $hasRealContact = ($customerEmail !== 'mostrador@vitrinamall.local' || $customerPhone !== '00000000000');

            if (! $isCreditSale && $hasRealContact && $tenantUuid !== '') {
                DB::afterCommit(static function () use ($orderIdStr, $tenantUuid): void {
                    event(new OrderPaidEvent($orderIdStr, $tenantUuid));
                });
            }

            return [
                'order_id'               => $order->id,
                'order_number'           => $order->order_number,
                'status'                 => $order->status,
                'payment_method'         => $order->payment_method,
                'customer_name'          => $customerName,
                'subtotal'               => $order->subtotal,
                'exempt_subtotal'        => $order->exempt_subtotal,
                'taxable_subtotal'       => $order->taxable_subtotal,
                'discount_amount'        => $order->discount_amount,
                'tax_amount'             => $order->tax_amount,
                'grand_total'            => $order->grand_total,
                'initial_payment_amount' => $initialPaymentUsd,
                'financed_amount'        => $financedAmountUsd,
                'grand_total_ves'        => $grandTotalVes,
                'exchange_rate_ves'      => $bcvInfo['rate_ves'],
                'operator_id'            => $operatorId,
            ];
        });
    }
}
