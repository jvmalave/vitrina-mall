<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\BatchFlashSaleRequest;
use App\Http\Requests\UpdateFlashSaleRequest;
use App\Services\Commerce\FlashSaleManagementService;
use App\Services\Tenant\PlanFeatureGuardService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class FlashSaleAdminController extends Controller
{
    public function __construct(
        private readonly FlashSaleManagementService $flashSaleService
    ) {}

    /**
     * Retorna el listado de variantes con ofertas flash activas o programadas.
     * Preserva el contrato original del listado en el backoffice.
     */
    public function index(): JsonResponse
    {
        $sales = $this->flashSaleService->getActiveFlashSales();

        return response()->json([
            'status' => 'success',
            'data'   => $sales,
        ], Response::HTTP_OK);
    }

    /**
     * Retorna los productos y sus variantes jerárquicamente estructurados
     * para alimentar el selector en cascada en tenant-admin (Observación 2).
     */
    public function selectorProducts(): JsonResponse
    {
        $products = $this->flashSaleService->getProductsWithVariantsForSelector();

        return response()->json([
            'status' => 'success',
            'data'   => $products,
        ], Response::HTTP_OK);
    }

    /**
     * Configura o actualiza la oferta flash para una variante individual.
     * Preserva el contrato unitario existente.
     */
    public function store(UpdateFlashSaleRequest $request): JsonResponse
    {
        $validated = $request->validated();
        app(PlanFeatureGuardService::class)->assertCanCreateFlashSales(1, $validated['flash_starts_at'] ?? null, $validated['flash_ends_at'] ?? null);

        $variant = $this->flashSaleService->updateFlashSale(
            variantId: (int) $validated['variant_id'],
            flashPrice: (string) $validated['flash_price'],
            startsAt: $validated['flash_starts_at'] ?? null,
            endsAt: (string) $validated['flash_ends_at']
        );

        return response()->json([
            'status'  => 'success',
            'message' => 'Oferta flash parametrizada con éxito.',
            'data'    => $variant,
        ], Response::HTTP_CREATED);
    }

    /**
     * Aplica la oferta flash de manera atómica a múltiples variantes (Observación 3).
     * Soporta la opción "Aplicar a todas las variantes del producto".
     */
    public function batch(BatchFlashSaleRequest $request): JsonResponse
    {
        $validated = $request->validated();
        app(PlanFeatureGuardService::class)->assertCanCreateFlashSales(count($validated['variant_ids'] ?? []), $validated['flash_starts_at'] ?? null, $validated['flash_ends_at'] ?? null);

        $discountMode = (string) ($validated['discount_mode'] ?? 'fixed_price');
        $discountValue = (string) ($validated['discount_value'] ?? $validated['flash_price']);

        try {
            $updatedCount = $this->flashSaleService->applyBatchFlashSale(
                variantIds: array_map('intval', $validated['variant_ids']),
                flashPrice: $discountValue,
                startsAt: $validated['flash_starts_at'] ?? null,
                endsAt: (string) $validated['flash_ends_at'],
                discountMode: $discountMode
            );
        } catch (\DomainException $e) {
            return response()->json([
                'status'  => 'error',
                'message' => $e->getMessage(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return response()->json([
            'status'  => 'success',
            'message' => "Se aplicó la oferta flash exitosamente a {$updatedCount} variante(s).",
            'data'    => [
                'updated_count' => $updatedCount,
            ],
        ], Response::HTTP_OK);
    }

    /**
     * Remueve la oferta flash de una variante restaurando el precio regular.
     * Preserva el contrato de revocación existente.
     */
    public function destroy(int $variantId): JsonResponse
    {
        $variant = $this->flashSaleService->removeFlashSale($variantId);

        return response()->json([
            'status'  => 'success',
            'message' => 'Oferta flash revocada exitosamente.',
            'data'    => $variant,
        ], Response::HTTP_OK);
    }

    /**
     * Revoca masivamente un lote de ofertas flash activas.
     */
    public function batchRevoke(\Illuminate\Http\Request $request): JsonResponse
    {
        $validated = $request->validate([
            'variant_ids'   => ['required', 'array', 'min:1'],
            'variant_ids.*' => ['required', 'integer'],
        ]);

        $revokedCount = $this->flashSaleService->applyBatchRevoke(
            array_map('intval', $validated['variant_ids'])
        );

        return response()->json([
            'status'  => 'success',
            'message' => "Se revocaron exitosamente {$revokedCount} oferta(s) flash.",
            'data'    => [
                'revoked_count' => $revokedCount,
            ],
        ], Response::HTTP_OK);
    }
}