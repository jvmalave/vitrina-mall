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
            'payment_method'         => ['required', 'string', 'in:pos_cash_usd,pos_cash_ves,pos_pago_movil,pos_debit_card,pos_zelle,pos_binance,pos_credit'],
            'payment_reference'      => ['nullable', 'string', 'max:60'],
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
                $breakdown[$methodKey] = round((float) ($breakdown[$methodKey] ?? 0) + $orderTotalUsd, 2);

                if ($methodKey === 'pos_cash_ves') {
                    $rawVes = $result['grand_total_ves'] ?? ($result['order']['grand_total_ves'] ?? 0);
                    $orderTotalVes = is_numeric($rawVes)
                        ? (float) $rawVes
                        : (float) str_replace(',', '', (string) $rawVes);
                    if ($orderTotalVes > 0) {
                        $breakdown['pos_cash_ves_amount'] = round((float) ($breakdown['pos_cash_ves_amount'] ?? 0) + $orderTotalVes, 2);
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
}
