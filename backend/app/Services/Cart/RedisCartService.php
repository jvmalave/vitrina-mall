<?php

namespace App\Services\Cart;

use App\DTOs\CartItemDTO;
use App\DTOs\CartSummaryDTO;
use Illuminate\Support\Facades\Redis;

class RedisCartService
{
    /**
     * TTL rodante estricto de 7 días (604,800 segundos) conforme a RN-E06-03.1
     */
    private const ROLLING_TTL_SECONDS = 604800;

    /**
     * Construye la clave segregada por tenant y token de sesión.
     */
    public function buildKey(string $tenantUuid, string $cartToken): string
    {
        return "cart:{$tenantUuid}:{$cartToken}";
    }

    /**
     * Añade o incrementa la cantidad de una variante en el carrito volátil.
     */
    public function addItem(string $tenantUuid, string $cartToken, CartItemDTO $item): CartSummaryDTO
    {
        $key = $this->buildKey($tenantUuid, $cartToken);
        $field = (string) $item->variantId;

        // Comprueba si el ítem ya existía para acumular cantidad
        $existingRaw = Redis::hget($key, $field);
        if ($existingRaw) {
            $existingData = json_decode($existingRaw, true);
            $accumulatedQty = (int) $existingData['quantity'] + $item->quantity;

            $item = new CartItemDTO(
                variantId: $item->variantId,
                productName: $item->productName,
                sku: $item->sku,
                price: $item->price,
                quantity: $accumulatedQty,
                attributes: $item->attributes,
                taxRate: $item->taxRate,
                addedAt: $existingData['added_at'] ?? now()->toIso8601String(),
                imageUrl: $item->imageUrl ?? ($existingData['image_url'] ?? null)
            );
        }

        // Guarda el ítem serializado y refresca el TTL rodante
        Redis::hset($key, $field, json_encode($item->toArray()));
        Redis::expire($key, self::ROLLING_TTL_SECONDS);

        return $this->getCart($tenantUuid, $cartToken);
    }

    /**
     * Recupera el estado completo consolidado del carrito y renueva el TTL rodante.
     */
    public function getCart(string $tenantUuid, string $cartToken): CartSummaryDTO
    {
        $key = $this->buildKey($tenantUuid, $cartToken);
        $rawItems = Redis::hgetall($key);

        if (empty($rawItems)) {
            return new CartSummaryDTO(
                cartToken: $cartToken,
                totalItems: 0,
                subtotal: 0.0,
                items: [],
                ttlRemainingSeconds: 0
            );
        }

        // Renueva el TTL en cada lectura activa
        Redis::expire($key, self::ROLLING_TTL_SECONDS);
        $ttl = (int) Redis::ttl($key);

        $items = [];
        $totalItems = 0;
        $subtotal = 0.0;

        foreach ($rawItems as $rawJson) {
            $data = json_decode($rawJson, true);
            if (is_array($data)) {
                $dto = CartItemDTO::fromArray($data);
                $items[] = $dto;
                $totalItems += $dto->quantity;
                $subtotal += ($dto->price * $dto->quantity);
            }
        }

        return new CartSummaryDTO(
            cartToken: $cartToken,
            totalItems: $totalItems,
            subtotal: round($subtotal, 2),
            items: $items,
            ttlRemainingSeconds: max(0, $ttl)
        );
    }

    /**
     * Remueve una variante específica del carrito.
     */
    public function removeItem(string $tenantUuid, string $cartToken, int $variantId): CartSummaryDTO
    {
        $key = $this->buildKey($tenantUuid, $cartToken);
        Redis::hdel($key, (string) $variantId);

        if (Redis::hlen($key) > 0) {
            Redis::expire($key, self::ROLLING_TTL_SECONDS);
        } else {
            Redis::del($key);
        }

        return $this->getCart($tenantUuid, $cartToken);
    }

    /**
     * Asocia temporalmente un código de cupón a la sesión volátil del carrito en Redis.
     */
    public function attachCoupon(string $tenantUuid, string $cartToken, string $couponCode): void
    {
        $key = $this->buildKey($tenantUuid, $cartToken);
        Redis::hset($key, 'applied_coupon_code', $couponCode);
        Redis::expire($key, self::ROLLING_TTL_SECONDS);
    }

    /**
     * Vacía por completo el carrito en Redis.
     */
    public function clearCart(string $tenantUuid, string $cartToken): void
    {
        $key = $this->buildKey($tenantUuid, $cartToken);
        Redis::del($key);
    }
    

    /**
     * Actualiza la cantidad exacta de una variante existente en el carrito volátil.
     */
    public function updateItemQuantity(string $tenantUuid, string $cartToken, CartItemDTO $item): CartSummaryDTO
    {
        if ($item->quantity <= 0) {
            return $this->removeItem($tenantUuid, $cartToken, $item->variantId);
        }

        $key = $this->buildKey($tenantUuid, $cartToken);
        $field = (string) $item->variantId;
        $existingRaw = Redis::hget($key, $field);
        $existingData = $existingRaw ? json_decode($existingRaw, true) : null;

        $updated = new CartItemDTO(
            variantId: $item->variantId,
            productName: $item->productName,
            sku: $item->sku,
            price: $item->price,
            quantity: $item->quantity,
            attributes: $item->attributes,
            taxRate: $item->taxRate,
            addedAt: $existingData['added_at'] ?? now()->toIso8601String(),
            imageUrl: $item->imageUrl ?? ($existingData['image_url'] ?? null)
        );

        Redis::hset($key, $field, json_encode($updated->toArray()));
        Redis::expire($key, self::ROLLING_TTL_SECONDS);

        return $this->getCart($tenantUuid, $cartToken);
    }
}
