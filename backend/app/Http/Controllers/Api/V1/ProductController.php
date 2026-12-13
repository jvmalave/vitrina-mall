<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreProductRequest;
use App\Http\Requests\UpdateProductRequest;
use App\Services\ProductCatalogService;
use App\Services\Tenant\PlanFeatureGuardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class ProductController extends Controller
{
    public function __construct(
        private readonly ProductCatalogService $catalogService
    ) {}

    /**
     * Consulta paginada del catálogo de productos dentro del esquema tenant activo.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = $request->integer('per_page', 15);
        $products = $this->catalogService->listProducts($perPage);

        return response()->json([
            'success' => true,
            'data' => $products->items(),
            'meta' => [
                'current_page' => $products->currentPage(),
                'last_page' => $products->lastPage(),
                'per_page' => $products->perPage(),
                'total' => $products->total(),
                'policy' => app(PlanFeatureGuardService::class)->getProductCatalogPolicy(),
            ],
        ], Response::HTTP_OK);
    }

    /**
     * Registra un nuevo producto maestro junto con su matriz de variantes (CU-E04-02).
     *
     * @param StoreProductRequest $request
     * @return JsonResponse
     * @throws Throwable
     */
    public function store(StoreProductRequest $request): JsonResponse
    {
        app(PlanFeatureGuardService::class)->assertCanCreateProduct();
        $product = $this->catalogService->createProductWithVariants(
            $request->validated()
        );

        return response()->json([
            'success' => true,
            'message' => 'Producto y matriz de variantes creados exitosamente.',
            'data' => $product,
        ], Response::HTTP_CREATED);
    }

    /**
     * Obtiene el detalle completo de un producto con sus variantes y atributos.
     *
     * @param string $id UUID del producto.
     * @return JsonResponse
     */
    public function show(string $id): JsonResponse
    {
        $product = $this->catalogService->getProductById($id);

        return response()->json([
            'success' => true,
            'data' => $product,
        ], Response::HTTP_OK);
    }

    /**
     * Actualiza la ficha de producto maestro y variantes delegando al servicio.
     *
     * @param UpdateProductRequest $request
     * @param string $id UUIDv7 del producto.
     * @return JsonResponse
     */
    public function update(UpdateProductRequest $request, string $id): JsonResponse
    {
        $product = $this->catalogService->updateProduct($id, $request->validated());

        return response()->json([
            'success' => true,
            'message' => 'Producto actualizado exitosamente.',
            'data' => $product,
        ], Response::HTTP_OK);
    }

    

    /**
     * Elimina un producto y sus variantes asociadas en el esquema de la tienda.
     *
     * @param string $id UUID del producto.
     * @return JsonResponse
     */
    public function destroy(string $id): JsonResponse
    {
        $this->catalogService->deleteProduct($id);

        return response()->json([
            'success' => true,
            'message' => 'Producto eliminado exitosamente del catálogo.',
        ], Response::HTTP_OK);
    }

    
}