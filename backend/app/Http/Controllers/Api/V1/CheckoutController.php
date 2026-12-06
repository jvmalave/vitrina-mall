<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CheckoutOrderRequest;
use App\Services\Commerce\OrderCheckoutService;
use App\Services\Tenant\TenantSubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class CheckoutController extends Controller
{
    public function __construct(
        protected TenantSubscriptionService $subscriptionService,
        protected OrderCheckoutService $orderCheckoutService,
    ) {}

    /**
     * Retorna los métodos de pago autorizados para el tenant activo según su suscripción (US-E08-01 / US-S3-03).
     */
    public function paymentMethods(Request $request): JsonResponse
    {
        $tenant = app()->bound('current_tenant') ? app('current_tenant') : null;
        $tenantId = $tenant?->id ?? ($tenant?->uuid ?? null);

        if (empty($tenantId)) {
            $host = $request->getHost();
            $tenantRecord = \Illuminate\Support\Facades\DB::table('tenancy.tenants as t')
                ->join('tenancy.domains as d', 'd.tenant_id', '=', 't.id')
                ->where('d.domain', $host)
                ->select('t.id', 't.uuid')
                ->first();

            $tenantId = $tenantRecord?->id ?? null;
        }

        $dto = $this->subscriptionService->getAuthorizedPaymentMethods($tenantId);

        return response()->json([
            'status' => 'success',
            'data' => [
                'payment_tier' => $dto->paymentTier,
                'available_methods' => $dto->availableMethods,
                'default_method' => $dto->defaultMethod,
            ],
        ]);
    }

    /**
     * POST /api/v1/checkout/orders
     * Orquesta la creación transaccional de la orden y su sesión de pago (US-E08-01).
     */
    public function store(CheckoutOrderRequest $request): JsonResponse
    {
        try {
            $cartToken = $request->header('X-Cart-Session');
            $authUserId = $request->attributes->get('jwt_sub') ?? $request->user()?->id;

            $result = $this->orderCheckoutService->processCheckout(
                validatedData: $request->validated(),
                cartToken: is_string($cartToken) && $cartToken !== '' ? $cartToken : null,
                authUserId: $authUserId ? (string) $authUserId : null,
            );

            $order = $result['order'];
            $paymentSession = $result['payment_session'];

            return response()->json([
                'status' => 'success',
                'data' => [
                    'order_id'        => (string) $order->id,
                    'order_number'    => $order->order_number,
                    'payment_tier'    => $order->payment_tier,
                    'payment_method'  => $order->payment_method,
                    'status'          => $order->status,
                    'subtotal'        => number_format((float) ($order->subtotal ?? 0), 2, '.', ''),
                    'discount_amount' => number_format((float) ($order->discount_amount ?? 0), 2, '.', ''),
                    'tax_amount'      => number_format((float) ($order->tax_amount ?? 0), 2, '.', ''),
                    'grand_total'     => number_format((float) ($order->grand_total ?? $order->total_usd ?? 0), 2, '.', ''),
                    'total_usd'       => number_format((float) ($order->total_usd ?? $order->grand_total ?? 0), 2, '.', ''),
                    'total_ves'       => $order->total_ves !== null ? (string) $order->total_ves : null,
                    'payment_session' => $paymentSession->toArray(),
                ],
            ], Response::HTTP_CREATED);
        } catch (ConflictHttpException $e) {
            return response()->json([
                'status'  => 'error',
                'message' => $e->getMessage(),
            ], Response::HTTP_CONFLICT);
        }
    }
}
