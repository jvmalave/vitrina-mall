<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Commerce\PosSaleService;
use App\Services\Tenant\PlanFeatureGuardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class PosOrderController extends Controller
{
    public function __construct(
        private readonly PosSaleService $posSaleService,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'items'                  => ['required', 'array', 'min:1'],
            'items.*.variant_id'     => ['required', 'integer'],
            'items.*.quantity'       => ['required', 'integer', 'min:1'],
            'payment_method'         => ['required', 'string', 'in:pos_cash_usd,pos_cash_ves,pos_pago_movil,pos_debit_card,pos_zelle,pos_binance,pos_credit,pos_mixed'],
            'payments'               => ['nullable', 'array', 'min:2'],
            'payments.*.method'      => ['required_with:payments', 'string', 'in:pos_cash_usd,pos_cash_ves,pos_pago_movil,pos_debit_card,pos_zelle,pos_binance'],
            'payments.*.amount_usd'  => ['required_with:payments', 'numeric', 'min:0.01'],
            'payments.*.amount_ves'  => ['nullable', 'numeric', 'min:0'],
            'payments.*.reference'   => ['nullable', 'string', 'max:60'],
            'payment_reference'      => ['nullable', 'string', 'max:60'],
            'payment_received_amount'=> ['nullable', 'numeric', 'min:0'],
            'coupon_code'            => ['nullable', 'string', 'max:50'],
            'discount_amount'        => ['nullable', 'numeric', 'min:0'],
            'apply_tax'              => ['nullable', 'boolean'],
            'customer_id'            => ['nullable', 'uuid'],
            'due_date'               => ['nullable', 'date'],
            'installments_count'     => ['nullable', 'integer', 'min:1', 'max:52'],
            'installment_frequency'  => ['nullable', 'string', 'in:weekly,biweekly,monthly'],
            'initial_payment_amount' => ['nullable', 'numeric', 'min:0'],
            'initial_payment_method' => ['nullable', 'string', 'in:pos_cash_usd,pos_cash_ves,pos_pago_movil,pos_debit_card,pos_zelle,pos_binance'],
            'customer_name'          => ['nullable', 'string', 'max:150'],
            'customer_email'         => ['nullable', 'email', 'max:150'],
            'customer_phone'         => ['nullable', 'string', 'max:30'],
        ]);

        if (($validated['payment_method'] ?? '') === 'pos_credit') {
            app(PlanFeatureGuardService::class)->assertCanUseCustomerCredit();
        }

        $tenantUuid = '';
        if (app()->bound('current_tenant') && ! empty(app('current_tenant')->uuid)) {
            $tenantUuid = (string) app('current_tenant')->uuid;
        } else {
            $row = DB::selectOne('SHOW search_path');
            if (preg_match('/tenant_([0-9a-f-]{36})/i', (string) ($row->search_path ?? ''), $m)) {
                $tenantUuid = $m[1];
            }
        }

        $operatorId = (string) ($request->user()?->uuid ?? $request->attributes->get('jwt_sub') ?? 'pos-operator');

        $result = $this->posSaleService->createPosSale($validated, $tenantUuid, $operatorId);

        // Actualizar arqueo en la sesión de caja abierta del operador actual
        if (\Illuminate\Support\Facades\Schema::hasTable('pos_sessions')) {
            $sessionUserId = (string) ($request->user()?->id ?? $operatorId);
            $openSession = DB::table('pos_sessions')
                ->where('user_id', $sessionUserId)
                ->where('status', 'open')
                ->first();

            if ($openSession) {
                $breakdown = is_string($openSession->payment_breakdown)
                    ? (json_decode($openSession->payment_breakdown, true) ?: [])
                    : [];

                $orderTotalUsd = (float) (
                    $result['grand_total']
                    ?? $result['total_amount']
                    ?? $result['total_usd']
                    ?? $result['total']
                    ?? ($result['order']['total_amount'] ?? null)
                    ?? ($result['order']['grand_total'] ?? null)
                    ?? ($result['order']['total'] ?? null)
                    ?? 0
                );

                if ($orderTotalUsd <= 0 && ! empty($result['order_number'])) {
                    $orderRow = DB::table('orders')->where('order_number', $result['order_number'])->first();
                    if ($orderRow) {
                        $orderTotalUsd = (float) ($orderRow->total_amount ?? $orderRow->grand_total ?? $orderRow->total ?? 0);
                    }
                }
                $methodKey = (string) ($validated['payment_method'] ?? 'pos_cash_usd');
                $splitPayments = is_array($validated['payments'] ?? null) ? $validated['payments'] : [];

                if ($methodKey === 'pos_mixed' && count($splitPayments) > 0) {
                    $rawVesTotal = $result['grand_total_ves'] ?? ($result['order']['grand_total_ves'] ?? 0);
                    $orderTotalVesRef = is_numeric($rawVesTotal)
                        ? (float) $rawVesTotal
                        : (float) str_replace(',', '', (string) $rawVesTotal);
                    $impliedRate = ($orderTotalUsd > 0 && $orderTotalVesRef > 0)
                        ? ($orderTotalVesRef / $orderTotalUsd)
                        : 0.0;

                    foreach ($splitPayments as $sp) {
                        $spMethod = (string) ($sp['method'] ?? 'pos_cash_usd');
                        $spUsd = round((float) ($sp['amount_usd'] ?? 0), 2);
                        if ($spUsd <= 0) {
                            continue;
                        }
                        $breakdown[$spMethod] = round((float) ($breakdown[$spMethod] ?? 0) + $spUsd, 2);

                        $vesKeyMap = [
                            'pos_cash_ves'   => 'pos_cash_ves_amount',
                            'pos_pago_movil' => 'pos_pago_movil_ves',
                            'pos_debit_card' => 'pos_debit_card_ves',
                        ];
                        if (isset($vesKeyMap[$spMethod])) {
                            $spVes = isset($sp['amount_ves']) && is_numeric($sp['amount_ves']) && (float) $sp['amount_ves'] > 0
                                ? round((float) $sp['amount_ves'], 2)
                                : ($impliedRate > 0 ? round($spUsd * $impliedRate, 2) : 0.0);
                            if ($spVes > 0) {
                                $vKey = $vesKeyMap[$spMethod];
                                $breakdown[$vKey] = round((float) ($breakdown[$vKey] ?? 0) + $spVes, 2);
                            }
                        }
                    }
                } elseif ($methodKey === 'pos_credit') {
                    $initialUsd = round(max(0.0, min($orderTotalUsd, (float) ($validated['initial_payment_amount'] ?? 0))), 2);
                    $financedUsd = round(max(0.0, $orderTotalUsd - $initialUsd), 2);

                    if ($financedUsd > 0) {
                        $breakdown['pos_credit'] = round((float) ($breakdown['pos_credit'] ?? 0) + $financedUsd, 2);
                    }

                    if ($initialUsd > 0) {
                        $initMethod = (string) ($validated['initial_payment_method'] ?? 'pos_cash_usd');
                        $breakdown[$initMethod] = round((float) ($breakdown[$initMethod] ?? 0) + $initialUsd, 2);

                        $vesKeyMap = [
                            'pos_cash_ves'   => 'pos_cash_ves_amount',
                            'pos_pago_movil' => 'pos_pago_movil_ves',
                            'pos_debit_card' => 'pos_debit_card_ves',
                        ];
                        if (isset($vesKeyMap[$initMethod])) {
                            $rawVesTotal = $result['grand_total_ves'] ?? ($result['order']['grand_total_ves'] ?? 0);
                            $orderTotalVesRef = is_numeric($rawVesTotal)
                                ? (float) $rawVesTotal
                                : (float) str_replace(',', '', (string) $rawVesTotal);
                            $impliedRate = ($orderTotalUsd > 0 && $orderTotalVesRef > 0)
                                ? ($orderTotalVesRef / $orderTotalUsd)
                                : 0.0;
                            $initVes = $impliedRate > 0 ? round($initialUsd * $impliedRate, 2) : 0.0;
                            if ($initVes > 0) {
                                $vKey = $vesKeyMap[$initMethod];
                                $breakdown[$vKey] = round((float) ($breakdown[$vKey] ?? 0) + $initVes, 2);
                            }
                        }
                    }
                } else {
                    $breakdown[$methodKey] = round((float) ($breakdown[$methodKey] ?? 0) + $orderTotalUsd, 2);

                    $vesKeyMap = [
                        'pos_cash_ves'   => 'pos_cash_ves_amount',
                        'pos_pago_movil' => 'pos_pago_movil_ves',
                        'pos_debit_card' => 'pos_debit_card_ves',
                    ];
                    if (isset($vesKeyMap[$methodKey])) {
                        $receivedVes = isset($validated['payment_received_amount']) && (float) $validated['payment_received_amount'] > 0
                            ? round((float) $validated['payment_received_amount'], 2)
                            : 0.0;
                        $rawVes = $result['grand_total_ves'] ?? ($result['order']['grand_total_ves'] ?? 0);
                        $orderTotalVes = is_numeric($rawVes)
                            ? (float) $rawVes
                            : (float) str_replace(',', '', (string) $rawVes);
                        $finalVes = $receivedVes > 0 ? $receivedVes : $orderTotalVes;
                        if ($finalVes > 0) {
                            $vKey = $vesKeyMap[$methodKey];
                            $breakdown[$vKey] = round((float) ($breakdown[$vKey] ?? 0) + $finalVes, 2);
                        }
                    }
                }

                DB::table('pos_sessions')
                    ->where('id', $openSession->id)
                    ->update([
                        'sales_count' => (int) $openSession->sales_count + 1,
                        'total_sales_usd' => round((float) $openSession->total_sales_usd + $orderTotalUsd, 2),
                        'payment_breakdown' => json_encode($breakdown, JSON_UNESCAPED_UNICODE),
                        'updated_at' => now('UTC'),
                    ]);
            }
        }
        return response()->json([
            'success' => true,
            'message' => "Venta presencial {$result['order_number']} registrada.",
            'data'    => $result,
        ], Response::HTTP_CREATED);
    }

    /**
     * Hidrata product_id y category_id reales desde la base de datos del tenant
     * para evaluar correctamente cupones por ámbito (CATEGORIES / PRODUCTS).
     *
     * @param array<int, array<string, mixed>> $rawItems
     * @return array<int, array<string, mixed>>
     */
    private function hydrateCartItemsForCoupons(array $rawItems): array
    {
        if (empty($rawItems)) {
            return [];
        }

        $variantIds = array_values(array_filter(array_map(
            static fn (array $it): int => (int) ($it['variant_id'] ?? 0),
            $rawItems
        )));

        $variantMap = [];
        if (! empty($variantIds)) {
            $rows = DB::table('product_variants as pv')
                ->join('products as p', 'p.id', '=', 'pv.product_id')
                ->whereIn('pv.id', $variantIds)
                ->select('pv.id as variant_id', 'p.id as product_id', 'p.category_id')
                ->get();

            foreach ($rows as $r) {
                $variantMap[(int) $r->variant_id] = [
                    'product_id'  => (string) $r->product_id,
                    'category_id' => (int) ($r->category_id ?? 0),
                ];
            }
        }

        $productIds = array_values(array_filter(array_map(
            static fn (array $it): string => (string) ($it['product_id'] ?? ''),
            $rawItems
        )));

        $productMap = [];
        if (! empty($productIds)) {
            $pRows = DB::table('products')
                ->whereIn('id', $productIds)
                ->select('id', 'category_id')
                ->get();
            foreach ($pRows as $pr) {
                $productMap[(string) $pr->id] = (int) ($pr->category_id ?? 0);
            }
        }

        return array_map(static function (array $it) use ($variantMap, $productMap): array {
            $vid = (int) ($it['variant_id'] ?? 0);
            $pid = (string) ($it['product_id'] ?? '');
            $catId = (int) ($it['category_id'] ?? 0);

            if ($vid > 0 && isset($variantMap[$vid])) {
                $pid = $variantMap[$vid]['product_id'];
                $catId = $variantMap[$vid]['category_id'];
            } elseif ($catId <= 0 && $pid !== '' && isset($productMap[$pid])) {
                $catId = $productMap[$pid];
            }

            $it['product_id'] = $pid;
            $it['category_id'] = $catId;
            return $it;
        }, $rawItems);
    }

    public function validateCoupon(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code'                    => ['required', 'string', 'max:50'],
            'subtotal'                => ['required', 'numeric', 'min:0.01'],
            'items'                   => ['nullable', 'array'],
            'items.*.variant_id'      => ['nullable', 'integer'],
            'items.*.variant_id'      => ['nullable', 'integer'],
            'items.*.product_id'      => ['nullable'],
            'items.*.category_id'     => ['nullable'],
            'items.*.is_flash_active' => ['nullable', 'boolean'],
            'items.*.line_subtotal'   => ['nullable', 'numeric', 'min:0'],
            'items.*.subtotal'        => ['nullable', 'numeric', 'min:0'],
            'items.*.price'           => ['nullable', 'numeric', 'min:0'],
            'items.*.quantity'        => ['nullable', 'integer', 'min:1'],
        ]);

        $subtotalStr = number_format((float) $validated['subtotal'], 2, '.', '');
        $userId = $request->user()?->id ? (string) $request->user()->id : null;
        $cartItems = $this->hydrateCartItemsForCoupons(is_array($validated['items'] ?? null) ? $validated['items'] : []);

        $breakdown = app(\App\Services\Commerce\CouponCalculationService::class)->evaluateAndCalculate(
            code: (string) $validated['code'],
            subtotal: $subtotalStr,
            userId: $userId,
            taxRate: '0.00',
            cartItems: $cartItems
        );

        return response()->json([
            'success' => true,
            'message' => 'Cupón válido para mostrador.',
            'data'    => $breakdown->toArray(),
        ]);
    }

    public function eligibleCoupons(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'subtotal'                => ['required', 'numeric', 'min:0.01'],
            'items'                   => ['nullable', 'array'],
            'items.*.variant_id'      => ['nullable', 'integer'],
            'items.*.variant_id'      => ['nullable', 'integer'],
            'items.*.product_id'      => ['nullable'],
            'items.*.category_id'     => ['nullable'],
            'items.*.is_flash_active' => ['nullable', 'boolean'],
            'items.*.line_subtotal'   => ['nullable', 'numeric', 'min:0'],
            'items.*.subtotal'        => ['nullable', 'numeric', 'min:0'],
            'items.*.price'           => ['nullable', 'numeric', 'min:0'],
            'items.*.quantity'        => ['nullable', 'integer', 'min:1'],
        ]);

        $subtotalStr = number_format((float) $validated['subtotal'], 2, '.', '');
        $cartItems = $this->hydrateCartItemsForCoupons(is_array($validated['items'] ?? null) ? $validated['items'] : []);
        $calcService = app(\App\Services\Commerce\CouponCalculationService::class);

        $coupons = \App\Models\Coupon::query()->orderBy('code')->get();
        $eligible = [];

        foreach ($coupons as $coupon) {
            try {
                $res = $calcService->evaluateAndCalculate(
                    code: (string) $coupon->code,
                    subtotal: $subtotalStr,
                    userId: null,
                    taxRate: '0.00',
                    cartItems: $cartItems
                );
                $disc = (float) ($res->discountAmount ?? 0);
                if ($disc > 0) {
                    $benefit = $coupon->type === 'percentage'
                        ? rtrim(rtrim(number_format((float) $coupon->value, 2, '.', ''), '0'), '.') . '%'
                        : '$' . number_format((float) $coupon->value, 2, '.', '');
                    $eligible[] = [
                        'code'            => (string) $coupon->code,
                        'discount_amount' => round($disc, 2),
                        'label'           => "{$coupon->code} ({$benefit} · -\$" . number_format($disc, 2, '.', '') . ")",
                    ];
                }
            } catch (\Illuminate\Validation\ValidationException) {
                // No elegible para los artículos actuales
            }
        }

        return response()->json([
            'success' => true,
            'data'    => $eligible,
        ]);
    }
}
