<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ApplyCouponRequest;
use App\Services\Cart\RedisCartService;
use App\Services\Commerce\CouponCalculationService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class CartCouponController extends Controller
{
    public function __construct(
        private readonly CouponCalculationService $calculationService,
        private readonly RedisCartService $cartService
    ) {}

    /**
     * Evalúa y aplica un cupón de descuento sobre la sesión activa del carrito.
     * Retorna el desglose financiero exacto sin alterar used_count (RN-E07-02.1 y RN-E07-02.2).
     */
    public function apply(ApplyCouponRequest $request): JsonResponse
    {
        $code = (string) $request->input('code');
        $cartToken = (string) ($request->header('X-Cart-Session') ?? $request->input('session_id') ?? '');

        if ($cartToken === '') {
            return response()->json([
                'message' => 'Identificador de sesión de carrito ausente (X-Cart-Session requerido).',
            ], Response::HTTP_BAD_REQUEST);
        }

        // Obtención determinista del tenant resuelto por TenantResolverMiddleware
        $tenant = app()->bound('current_tenant') ? app('current_tenant') : null;
        $tenantUuid = (string) ($tenant?->uuid ?? $request->header('X-Tenant-ID') ?? '');

        $userId = $request->user()?->id ? (string) $request->user()->id : null;

        // 1. Obtener el subtotal del carrito a través del servicio en memoria
        $cartSummary = $this->cartService->getCart($tenantUuid, $cartToken);
        $subtotal = number_format((float) ($cartSummary->subtotal ?? 0.0), 2, '.', '');

        // 2. Delegar la validación y el cálculo aritmético exacto en BCMath al servicio de dominio
        $financialBreakdown = $this->calculationService->evaluateAndCalculate(
            code: $code,
            subtotal: $subtotal,
            userId: $userId
        );

        // 3. Asociar de forma proyectiva el cupón al carrito en memoria volátil (RN-E07-02.2)
        if ($tenantUuid !== '') {
            $this->cartService->attachCoupon($tenantUuid, $cartToken, $financialBreakdown->appliedCouponCode);
        }

        return response()->json([
            'message' => 'Cupón aplicado exitosamente al carrito.',
            'data'    => $financialBreakdown->toArray(),
        ], Response::HTTP_OK);
    }
}