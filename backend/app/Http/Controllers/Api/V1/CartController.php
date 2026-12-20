<?php

namespace App\Http\Controllers\Api\V1;

use App\DTOs\CartItemDTO;
use App\Http\Controllers\Controller;
use App\Http\Requests\AddCartItemRequest;
use App\Services\Cart\RedisCartService;
use App\Services\Cart\VariantVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class CartController extends Controller
{
    public function __construct(
        private readonly RedisCartService $cartService,
        private readonly VariantVerificationService $variantVerifier
    ) {}

    /**
     * Resuelve o autogenera el token de sesión anónima desde el encabezado X-Cart-Session.
     */
    private function resolveCartToken(Request $request): string
    {
        $token = $request->header('X-Cart-Session');

        if (!$token || !preg_match('/^[a-zA-Z0-9\-_]{16,64}$/', $token)) {
            $token = Str::uuid()->toString();
        }

        return $token;
    }

    /**
     * Resuelve el identificador único del inquilino activo desde el contenedor de Laravel.
     */
    private function resolveTenantUuid(): string
    {
        try {
            $tenant = app('current_tenant');
            if (is_object($tenant)) {
                return $tenant->uuid ?? (method_exists($tenant, 'getUuid') ? $tenant->getUuid() : 'global');
            }
            return 'global';
        } catch (Throwable) {
            return 'global';
        }
    }

    /**
     * POST /api/v1/cart/items
     * Añade una variante al carrito volátil validando previamente existencias en PostgreSQL.
     */
    public function addItem(AddCartItemRequest $request): JsonResponse
    {
        $tenantUuid = $this->resolveTenantUuid();
        $cartToken = $this->resolveCartToken($request);

        $variantId = $request->getVariantId();
        $quantity = $request->getQuantity();

        // 1. Verificación preventiva de inventario físico en PostgreSQL (RN-E06-03.2)
        $stockCheck = $this->variantVerifier->verifyAvailableStock($variantId, $quantity);

        // 2. Construcción del DTO tipado inmutable
        $itemDTO = new CartItemDTO(
            variantId: $stockCheck->variantId,
            productName: $stockCheck->productName,
            sku: $stockCheck->sku,
            price: $stockCheck->price,
            quantity: $quantity,
            attributes: $stockCheck->attributes,
            taxRate: $stockCheck->taxRate ?? '16.00',
            imageUrl: $this->resolveVariantImageUrl($stockCheck->variantId)
        );

        // 3. Persistencia en memoria rápida de Redis con TTL de 7 días (RN-E06-03.1)
        $summary = $this->cartService->addItem($tenantUuid, $cartToken, $itemDTO);

        return response()->json([
            'message' => 'Artículo añadido al carrito exitosamente.',
            'data'    => $summary->toArray(),
        ], Response::HTTP_OK)->header('X-Cart-Session', $cartToken);
    }

    /**
     * GET /api/v1/cart
     * Recupera el desglose del carrito y renueva el TTL rodante.
     */
    public function getSummary(Request $request): JsonResponse
    {
        $tenantUuid = $this->resolveTenantUuid();
        $cartToken = $this->resolveCartToken($request);

        $summary = $this->cartService->getCart($tenantUuid, $cartToken);

        return response()->json([
            'data' => $summary->toArray(),
        ], Response::HTTP_OK)->header('X-Cart-Session', $cartToken);
    }

    /**
     * DELETE /api/v1/cart/items/{variantId}
     * Remueve una variante específica del carrito volátil.
     */
    public function removeItem(Request $request, int $variantId): JsonResponse
    {
        $tenantUuid = $this->resolveTenantUuid();
        $cartToken = $this->resolveCartToken($request);

        $summary = $this->cartService->removeItem($tenantUuid, $cartToken, $variantId);

        return response()->json([
            'message' => 'Artículo eliminado del carrito.',
            'data'    => $summary->toArray(),
        ], Response::HTTP_OK)->header('X-Cart-Session', $cartToken);
    }

    /**
     * DELETE /api/v1/cart
     * Vacía completamente el carrito en memoria.
     */
    public function clear(Request $request): JsonResponse
    {
        $tenantUuid = $this->resolveTenantUuid();
        $cartToken = $this->resolveCartToken($request);

        $this->cartService->clearCart($tenantUuid, $cartToken);

        return response()->json([
            'message' => 'El carrito ha sido vaciado.',
        ], Response::HTTP_OK)->header('X-Cart-Session', $cartToken);
    }

    /**
     * PATCH /api/v1/cart/items/{variantId}
     * Actualiza la cantidad exacta de una variante en el carrito validando existencias.
     */
    public function updateItemQuantity(Request $request, int $variantId): JsonResponse
    {
        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:0'],
        ]);

        $tenantUuid = $this->resolveTenantUuid();
        $cartToken = $this->resolveCartToken($request);
        $quantity = (int) $validated['quantity'];

        if ($quantity === 0) {
            $summary = $this->cartService->removeItem($tenantUuid, $cartToken, $variantId);
            return response()->json([
                'message' => 'Artículo eliminado del carrito.',
                'data'    => $summary->toArray(),
            ], Response::HTTP_OK)->header('X-Cart-Session', $cartToken);
        }

        $stockCheck = $this->variantVerifier->verifyAvailableStock($variantId, $quantity);

        $itemDTO = new CartItemDTO(
            variantId: $stockCheck->variantId,
            productName: $stockCheck->productName,
            sku: $stockCheck->sku,
            price: $stockCheck->price,
            quantity: $quantity,
            attributes: $stockCheck->attributes,
            taxRate: $stockCheck->taxRate ?? '16.00',
            imageUrl: $this->resolveVariantImageUrl($stockCheck->variantId)
        );

        $summary = $this->cartService->updateItemQuantity($tenantUuid, $cartToken, $itemDTO);

        return response()->json([
            'message' => 'Cantidad actualizada exitosamente.',
            'data'    => $summary->toArray(),
        ], Response::HTTP_OK)->header('X-Cart-Session', $cartToken);
    }

    /**
     * Resuelve la miniatura de la variante (priorizando foto específica de variante y luego portada).
     */
    private function resolveVariantImageUrl(int $variantId): ?string
    {
        try {
            $variant = \App\Models\ProductVariant::with('product.images')->find($variantId);
            if (!$variant || !$variant->product || !$variant->product->images) {
                return null;
            }
            $images = $variant->product->images;
            $chosen = $images->firstWhere('variant_id', $variantId)
                ?? $images->firstWhere('is_default', true)
                ?? $images->first();

            if (!$chosen) {
                return null;
            }

            return $chosen->thumbnail_url ?? $chosen->url ?? null;
        } catch (Throwable) {
            return null;
        }
    }
}
