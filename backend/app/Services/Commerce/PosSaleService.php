<?php

declare(strict_types=1);

namespace App\Services\Commerce;

use App\Events\Commerce\OrderPaidEvent;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductVariant;
use App\Services\Tenant\BcvExchangeRateService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Servicio de Punto de Venta Rápido de Mostrador (POS Presencial).
 * Registra ventas directas en tienda física o feria, liquida inmediatamente (status = paid),
 * descuenta stock atómicamente y congela unit_price / unit_cost con BCMath.
 */
class PosSaleService
{
    public function __construct(
        private readonly BcvExchangeRateService $bcvRateService,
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
        $applyTax = (bool) ($data['apply_tax'] ?? false);
        $discountInput = number_format((float) ($data['discount_amount'] ?? 0), 4, '.', '');

        $customerName = trim((string) ($data['customer_name'] ?? '')) ?: 'Cliente Mostrador';
        $customerEmail = trim((string) ($data['customer_email'] ?? '')) ?: 'mostrador@vitrinamall.local';
        $customerPhone = trim((string) ($data['customer_phone'] ?? '')) ?: '00000000000';

        $bcvInfo = $this->bcvRateService->getCurrentRate();

        return DB::transaction(function () use (
            $rawItems,
            $paymentMethod,
            $paymentRef,
            $applyTax,
            $discountInput,
            $customerName,
            $customerEmail,
            $customerPhone,
            $tenantUuid,
            $operatorId,
            $bcvInfo
        ) {
            $variantIds = array_column($rawItems, 'variant_id');
            $quantitiesById = array_column($rawItems, 'quantity', 'variant_id');

            /** @var \Illuminate\Database\Eloquent\Collection<int, ProductVariant> $variants */
            $variants = ProductVariant::query()
                ->with(['product', 'attributeValues'])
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

            $subtotalAcc = '0.0000';
            $preparedLines = [];

            foreach ($variants as $variant) {
                $qty = (int) $quantitiesById[$variant->id];
                $unitPrice = method_exists($variant, 'getEffectivePrice')
                    ? $variant->getEffectivePrice()
                    : number_format((float) $variant->price, 4, '.', '');
                $unitCost = number_format((float) ($variant->cost_price ?? 0), 4, '.', '');
                $lineSubtotal = bcmul($unitPrice, (string) $qty, 4);
                $subtotalAcc = bcadd($subtotalAcc, $lineSubtotal, 4);

                $attrLabel = $variant->attributeValues->pluck('value')->implode(' / ');

                $preparedLines[] = [
                    'variant'      => $variant,
                    'product_id'   => $variant->product_id,
                    'variant_id'   => $variant->id,
                    'product_name' => $variant->product?->name ?? 'Producto Mostrador',
                    'sku'          => $variant->sku,
                    'unit_price'   => $unitPrice,
                    'unit_cost'    => $unitCost,
                    'quantity'     => $qty,
                    'line_subtotal'=> $lineSubtotal,
                    'attributes'   => $attrLabel !== '' ? ['variacion' => $attrLabel] : null,
                ];
            }

            $discountAmount = bccomp($discountInput, $subtotalAcc, 4) === 1 ? $subtotalAcc : $discountInput;
            $taxableBase = bcsub($subtotalAcc, $discountAmount, 4);
            $taxAmount = $applyTax ? bcmul($taxableBase, '0.16', 4) : '0.0000';
            $grandTotal = bcadd($taxableBase, $taxAmount, 4);
            $grandTotalVes = $this->bcvRateService->convertUsdToVes($grandTotal, $bcvInfo['rate_ves'], 2);

            $nowUtc = Carbon::now('UTC');
            $orderNumber = 'POS-' . date('Ymd') . '-' . strtoupper(Str::random(6));
            $intentId = $paymentRef !== ''
                ? 'POS-' . strtoupper($paymentRef)
                : 'POS-' . strtoupper(Str::random(8));

            /** @var Order $order */
            $order = Order::create([
                'id'                => (string) Str::uuid(),
                'user_id'           => null,
                'order_number'      => $orderNumber,
                'status'            => 'paid',
                'payment_method'    => $paymentMethod,
                'payment_tier'      => 'pos',
                'payment_intent_id' => $intentId,
                'subtotal'          => $subtotalAcc,
                'discount_amount'   => $discountAmount,
                'tax_amount'        => $taxAmount,
                'grand_total'       => $grandTotal,
                'currency'          => 'USD',
                'customer_name'     => $customerName,
                'customer_email'    => $customerEmail,
                'customer_phone'    => $customerPhone,
                'paid_at'           => $nowUtc,
            ]);

            foreach ($preparedLines as $line) {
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
                    'variant_attributes' => $line['attributes'],
                ]);

                /** @var ProductVariant $v */
                $v = $line['variant'];
                $v->stock = max(0, ((int) $v->stock) - $line['quantity']);
                $v->save();
            }

            $orderIdStr = (string) $order->id;
            $hasRealContact = ($customerEmail !== 'mostrador@vitrinamall.local' || $customerPhone !== '00000000000');

            if ($hasRealContact && $tenantUuid !== '') {
                DB::afterCommit(static function () use ($orderIdStr, $tenantUuid): void {
                    event(new OrderPaidEvent($orderIdStr, $tenantUuid));
                });
            }

            return [
                'order_id'          => $order->id,
                'order_number'      => $order->order_number,
                'status'            => $order->status,
                'payment_method'    => $order->payment_method,
                'subtotal'          => $order->subtotal,
                'discount_amount'   => $order->discount_amount,
                'tax_amount'        => $order->tax_amount,
                'grand_total'       => $order->grand_total,
                'grand_total_ves'   => $grandTotalVes,
                'exchange_rate_ves' => $bcvInfo['rate_ves'],
                'operator_id'       => $operatorId,
            ];
        });
    }
}
