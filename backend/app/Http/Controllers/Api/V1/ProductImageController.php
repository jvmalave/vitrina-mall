<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\UploadProductImageRequest;
use App\Services\ImageOptimizationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ProductImageController extends Controller
{
    public function __construct(
        private readonly ImageOptimizationService $imageOptimizationService
    ) {}

    /**
     * Procesa la subida y optimización de una imagen para un producto o variante.
     * Delgado: sin consultas a la base de datos.
     *
     * @param UploadProductImageRequest $request
     * @param string $productId UUIDv7 del producto.
     * @return JsonResponse
     */
    public function store(UploadProductImageRequest $request, string $productId): JsonResponse
    {
        $tenant = app()->bound('current_tenant') ? app('current_tenant') : null;
        $tenantUuid = $tenant->uuid ?? '00000000-0000-0000-0000-000000000000';

        $image = $this->imageOptimizationService->processAndStore(
            $request->file('image'),
            $tenantUuid,
            $productId,
            $request->integer('variant_id') ?: null
        );

        return response()->json([
            'success' => true,
            'message' => 'Imagen procesada y almacenada en WebP exitosamente.',
            'data' => $image,
        ], Response::HTTP_CREATED);
    }

    /**
     * Establece una fotografía específica como portada predeterminada.
     */
    public function setDefault(string $productId, int $imageId): JsonResponse
    {
        $updatedImage = $this->imageOptimizationService->setDefaultImage($productId, $imageId);

        return response()->json([
            'success' => true,
            'message' => 'Fotografía de portada actualizada con éxito.',
            'data' => [
                'image_id' => $updatedImage->id,
                'is_default' => true,
            ],
        ], Response::HTTP_OK);
    }

    /**
     * Elimina una imagen del catálogo.
     * Delgado: sin consultas a la base de datos.
     *
     * @param string $productId UUIDv7 del producto.
     * @param int $imageId ID de la imagen.
     * @return JsonResponse
     */
    public function destroy(string $productId, int $imageId): JsonResponse
    {
        $this->imageOptimizationService->deleteImage($productId, $imageId);

        return response()->json([
            'success' => true,
            'message' => 'Imagen eliminada exitosamente.',
        ], Response::HTTP_OK);
    }

    /**
     * Actualiza la variante asociada a una fotografía existente del producto.
     */
    public function updateVariant(Request $request, string $productId, int $imageId): JsonResponse
    {
        $validated = $request->validate([
            'variant_id' => ['nullable', 'integer'],
        ]);

        $variantId = isset($validated['variant_id']) ? (int) $validated['variant_id'] : null;
        $updated = $this->imageOptimizationService->updateImageVariant($productId, $imageId, $variantId);

        return response()->json([
            'success' => true,
            'message' => 'Asociación de variante actualizada con éxito.',
            'data' => [
                'image_id' => $updated->id,
                'variant_id' => $updated->variant_id,
            ],
        ], Response::HTTP_OK);
    }
}
