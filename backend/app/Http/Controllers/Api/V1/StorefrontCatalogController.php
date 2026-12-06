<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Commerce\ProductDetailResource;
use App\Http\Resources\Commerce\StorefrontCatalogResource;
use App\Services\ProductCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class StorefrontCatalogController extends Controller
{
    public function __construct(
        private readonly ProductCatalogService $catalogService
    ) {}

    /**
     * Retorna la colección paginada de productos para la cuadrícula del catálogo público.
     * Delega la consulta a ProductCatalogService y transforma la salida con StorefrontCatalogResource
     * garantizando transparencia comercial en ventas flash (FULL, PARTIAL, NONE) sin tocar la BD directamente.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = (int) $request->query('per_page', '12');

        $products = $this->catalogService->getPaginatedCatalog($perPage);

        return response()->json([
            'success' => true,
            'data'    => StorefrontCatalogResource::collection($products->items()),
            'meta'    => [
                'current_page' => $products->currentPage(),
                'last_page'    => $products->lastPage(),
                'per_page'     => $products->perPage(),
                'total'        => $products->total(),
            ],
        ], Response::HTTP_OK);
    }

    /**
     * Retorna la ficha técnica y comercial de un producto específico.
     */
    public function show(string $idOrSlug): JsonResponse
    {
        $product = $this->catalogService->getProductDetail($idOrSlug);

        if (! $product) {
            return response()->json([
                'message' => 'El producto solicitado no fue localizado en el catálogo del comercio.',
            ], Response::HTTP_NOT_FOUND);
        }

        return (new ProductDetailResource($product))
            ->response()
            ->setStatusCode(Response::HTTP_OK);
    }
}