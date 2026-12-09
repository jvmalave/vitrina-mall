<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\BatchInventoryUpdateRequest;
use App\Models\ProductVariant;
use App\Services\BatchInventoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Controlador para la consulta y actualización masiva reactiva de existencias e inventario.
 */
class InventoryBatchController extends Controller
{
    public function __construct(
        private readonly BatchInventoryService $batchService
    ) {}

    /**
     * Obtiene el listado de variantes para la matriz de inventario en lote.
     * Permite filtrado por búsqueda (SKU, nombre de producto) y umbral crítico.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        $search = (string) $request->query('search', '');
        $lowStockOnly = filter_var($request->query('low_stock_only', 'false'), FILTER_VALIDATE_BOOLEAN);

        $query = ProductVariant::with(['product.category', 'attributeValues'])
            ->orderBy('id', 'asc');

        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('sku', 'ilike', "%{$search}%")
                    ->orWhereHas('product', function ($pQuery) use ($search) {
                        $pQuery->where('name', 'ilike', "%{$search}%");
                    });
            });
        }

        // Filtro dinámico según el umbral configurado por variante (o 5 por defecto)
        if ($lowStockOnly) {
            $query->whereRaw('stock <= COALESCE(low_stock_threshold, 5)');
        }

        $variants = $query->get()->map(function ($variant): array {
            /** @var ProductVariant $variant */
            $isFlashActive = method_exists($variant, 'isFlashActiveNow') ? $variant->isFlashActiveNow() : false;
            $effectivePrice = method_exists($variant, 'getEffectivePrice')
                ? (float) $variant->getEffectivePrice()
                : (float) $variant->price;

            return [
                'id' => $variant->id,
                'product_id' => $variant->product_id,
                'product_name' => $variant->product?->name ?? 'Sin nombre',
                'category_name' => $variant->product?->category?->name ?? 'General',
                'sku' => $variant->sku,
                'stock' => (int) $variant->stock,
                'effective_tax_rate' => $variant->product ? (float) $variant->product->effective_tax_rate : 16.0,
                'low_stock_threshold' => (int) ($variant->low_stock_threshold ?? 5),
                'price' => (float) $variant->price,
                'flash_price' => $variant->flash_price !== null ? (float) $variant->flash_price : null,
                'is_flash_active' => $isFlashActive,
                'effective_price' => $effectivePrice,
                'cost_price' => $variant->cost_price !== null ? (float) $variant->cost_price : null,
                'combination' => $variant->attributeValues->pluck('value')->implode(' / '),
                'is_low_stock' => $variant->stock <= ($variant->low_stock_threshold ?? 5),
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $variants,
            'total' => $variants->count(),
        ], Response::HTTP_OK);
    }

    /**
     * Actualiza masivamente un lote de variantes de forma atómica.
     *
     * @param BatchInventoryUpdateRequest $request
     * @return JsonResponse
     */
    public function updateBatch(BatchInventoryUpdateRequest $request): JsonResponse
    {
        $userId = $request->user()?->uuid ?? (string) $request->attributes->get('jwt_sub');

        $result = $this->batchService->processBatchUpdates(
            $request->validated()['items'],
            $userId
        );

        return response()->json([
            'success' => true,
            'message' => "Inventario actualizado exitosamente. {$result['updated_count']} variante(s) modificada(s).",
            'data' => $result,
        ], Response::HTTP_OK);
    }
}