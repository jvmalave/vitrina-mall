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
        $availableMethods = $dto->availableMethods;
        $creditConfig = null;

        $tenantUuid = $tenant?->uuid ?? null;
        if (! $tenantUuid && isset($tenantRecord?->uuid)) {
            $tenantUuid = $tenantRecord->uuid;
        }
        if ($tenantUuid) {
            $pubSettings = app(\App\Services\Tenant\TenantSettingsService::class)->getPublicSettingsByUuid((string) $tenantUuid);
            $cr = $pubSettings['credit'] ?? null;
            if (! empty($cr['allowed_by_plan']) && ! empty($cr['enabled']) && ! empty($cr['allow_online'])) {
                $availableMethods[] = [
                    'id'   => 'credit',
                    'name' => 'Crédito / Fiado Comunitario',
                    'type' => 'manual',
                ];
                $creditConfig = [
                    'online_mode'             => (string) ($cr['online_mode'] ?? 'trusted_only'),
                    'default_initial_percent' => (int) ($cr['default_initial_percent'] ?? 30),
                    'max_installments'        => (int) ($cr['max_installments'] ?? 4),
                    'auto_block_high_risk'    => (bool) ($cr['auto_block_high_risk'] ?? true),
                ];
            }
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'payment_tier'      => $dto->paymentTier,
                'available_methods' => $availableMethods,
                'default_method'    => $dto->defaultMethod,
                'credit_config'     => $creditConfig,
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

            // Verificar criptográficamente el JWT desde cookie HttpOnly (o Bearer)
            if (! $authUserId) {
                $cookieToken = $request->cookie('vitrina_customer_jwt');
                $rawToken = (is_string($cookieToken) && $cookieToken !== '')
                    ? $cookieToken
                    : $request->bearerToken();

                if (is_string($rawToken) && $rawToken !== '') {
                    try {
                        $payload = auth()->guard('api')->setToken($rawToken)->getPayload();
                        $sub = $payload->get('sub');
                        if (! empty($sub)) {
                            $authUserId = (string) $sub;
                        }
                    } catch (\Throwable) {
                        // Firma inválida, token expirado o revocado: se trata como invitado
                    }
                }
            }

            $validated = $request->validated();
            if (($validated['payment_method'] ?? '') === 'credit' && empty($authUserId)) {
                return response()->json([
                    'status'  => 'error',
                    'code'    => 'AUTH_REQUIRED_FOR_CREDIT',
                    'message' => 'Debes iniciar sesión o registrarte para solicitar un Crédito / Fiado Comunitario.',
                ], Response::HTTP_UNAUTHORIZED);
            }

            $result = $this->orderCheckoutService->processCheckout(
                validatedData: $validated,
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
