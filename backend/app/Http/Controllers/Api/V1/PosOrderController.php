<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Commerce\PosSaleService;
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
            'payment_method'         => ['required', 'string', 'in:pos_cash_usd,pos_cash_ves,pos_pago_movil,pos_debit_card,pos_credit'],
            'payment_reference'      => ['nullable', 'string', 'max:60'],
            'discount_amount'        => ['nullable', 'numeric', 'min:0'],
            'apply_tax'              => ['nullable', 'boolean'],
            'customer_id'            => ['nullable', 'uuid'],
            'due_date'               => ['nullable', 'date'],
            'installments_count'     => ['nullable', 'integer', 'min:1', 'max:52'],
            'installment_frequency'  => ['nullable', 'string', 'in:weekly,biweekly,monthly'],
            'initial_payment_amount' => ['nullable', 'numeric', 'min:0'],
            'initial_payment_method' => ['nullable', 'string', 'in:pos_cash_usd,pos_cash_ves,pos_pago_movil,pos_debit_card'],
            'customer_name'          => ['nullable', 'string', 'max:150'],
            'customer_email'         => ['nullable', 'email', 'max:150'],
            'customer_phone'         => ['nullable', 'string', 'max:30'],
        ]);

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

        return response()->json([
            'success' => true,
            'message' => "Venta presencial {$result['order_number']} registrada.",
            'data'    => $result,
        ], Response::HTTP_CREATED);
    }
}
