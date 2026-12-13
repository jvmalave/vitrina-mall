<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCouponRequest;
use App\Models\Coupon;
use App\Services\Commerce\CouponManagementService;
use App\Services\Tenant\PlanFeatureGuardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Controlador Delgado para Administración de Cupones del Tenant (US-E07-01).
 * Confinado al esquema activo tenant_{uuid}.
 */
class CouponAdminController extends Controller
{
    public function __construct(
        private readonly CouponManagementService $couponService
    ) {}

    /**
     * Lista los cupones registrados en la tienda activa.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = (int) $request->query('per_page', '50');

        $coupons = Coupon::query()
            ->with(['categories', 'products'])
            ->orderByDesc('created_at')
            ->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data'   => $coupons->items(),
            'meta'   => [
                'current_page' => $coupons->currentPage(),
                'last_page'    => $coupons->lastPage(),
                'per_page'     => $coupons->perPage(),
                'total'        => $coupons->total(),
            ],
        ], Response::HTTP_OK);
    }

    /**
     * Registra un nuevo cupón en el catálogo del comercio.
     */
    public function store(StoreCouponRequest $request): JsonResponse
    {
        app(PlanFeatureGuardService::class)->assertCanCreateCoupon($request->validated());
        $coupon = $this->couponService->createCoupon($request->validated());

        return response()->json([
            'status'  => 'success',
            'message' => 'Cupón de descuento parametrizado correctamente.',
            'data'    => $coupon,
        ], Response::HTTP_CREATED);
    }

    /**
     * Conmuta el estado activo/inactivo de un cupón individual.
     */
    public function toggle(int|string $id, Request $request): JsonResponse
    {
        /** @var Coupon $coupon */
        $coupon = Coupon::findOrFail($id);

        $updatedCoupon = $this->couponService->toggleStatus($coupon);

        return response()->json([
            'status'  => 'success',
            'message' => 'Estado del cupón actualizado con éxito.',
            'data'    => $updatedCoupon,
        ], Response::HTTP_OK);
    }

    /**
     * Inactiva masivamente una lista de cupones seleccionados en una única transacción.
     */
    public function bulkRevoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'coupon_ids'   => ['required', 'array', 'min:1'],
            'coupon_ids.*' => ['required'],
        ]);

        $actorId = (string) ($request->user() ? $request->user()->getAuthIdentifier() : 'system');
        $revokedCount = $this->couponService->bulkRevoke($validated['coupon_ids'], $actorId);

        return response()->json([
            'status'  => 'success',
            'message' => "Se han revocado exitosamente {$revokedCount} cupones.",
            'data'    => [
                'revoked_count' => $revokedCount,
            ],
        ], Response::HTTP_OK);
    }
}