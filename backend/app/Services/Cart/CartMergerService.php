<?php

declare(strict_types=1);

namespace App\Services\Cart;

use App\DTOs\CartItemDTO;
use App\DTOs\ConsolidatedCartDTO;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

class CartMergerService
{
    public function __construct(
        private readonly RedisCartService $redisCartService
    ) {}

   public function mergeGuestCart(string $tenantUuid, string $userId, ?string $cartToken): ConsolidatedCartDTO
    {
        // Si no hay token de sesión suministrado, retorna directamente el carrito persistente
        if (!$cartToken) {
            return $this->getPersistentCart($userId);
        }

        $redisKey = $this->redisCartService->buildKey($tenantUuid, $cartToken);
        $rawItems = Redis::hgetall($redisKey);

        if (empty($rawItems)) {
            return $this->getPersistentCart($userId);
        }

        // Si la tabla relacional cart_items aún no existe en el esquema, se retorna vacío sin quebrar la sesión
        if (!Schema::hasTable('cart_items')) {
            return new ConsolidatedCartDTO(
                userId: $userId,
                totalItems: 0,
                subtotal: 0.0,
                items: [],
                stockWarnings: []
            );
        }

        $stockWarnings = [];

        DB::beginTransaction();

        try {
            foreach ($rawItems as $rawJson) {
                $data = json_decode($rawJson, true);
                if (!is_array($data)) {
                    continue;
                }

                $guestItem = CartItemDTO::fromArray($data);
                $variantId = $guestItem->variantId;

                $variant = DB::table('product_variants as pv')
                    ->join('products as p', 'p.id', '=', 'pv.product_id')
                    ->select([
                        'pv.id as variant_id',
                        'pv.stock',
                        'pv.price as variant_price',
                        'pv.sku',
                        'p.name as product_name',
                        'p.base_price',
                    ])
                    ->where('pv.id', $variantId)
                    ->lockForUpdate()
                    ->first();

                if (!$variant) {
                    continue;
                }

                $availableStock = (int) $variant->stock;

                if ($availableStock <= 0) {
                    $stockWarnings[] = "El producto '{$variant->product_name}' ({$variant->sku}) está agotado y no pudo ser añadido.";
                    continue;
                }

                $existingItem = DB::table('cart_items')
                    ->where('user_id', $userId)
                    ->where('variant_id', $variantId)
                    ->first();

                $targetQty = $guestItem->quantity;

                if ($existingItem) {
                    $targetQty = (int) $existingItem->quantity + $guestItem->quantity;
                }

                $finalQty = $targetQty;
                if ($targetQty > $availableStock) {
                    $finalQty = $availableStock;
                    $stockWarnings[] = "La cantidad del producto '{$variant->product_name}' ({$variant->sku}) se ajustó a {$availableStock} unidad(es) disponible(s).";
                }

                if ($existingItem) {
                    DB::table('cart_items')
                        ->where('id', $existingItem->id)
                        ->update([
                            'quantity'   => $finalQty,
                            'updated_at' => now(),
                        ]);
                } else {
                    DB::table('cart_items')->insert([
                        'user_id'    => $userId,
                        'variant_id' => $variantId,
                        'quantity'   => $finalQty,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            throw new RuntimeException("Error durante la fusión atómica del carrito: {$e->getMessage()}", 500, $e);
        }

        Redis::del($redisKey);

        $consolidated = $this->getPersistentCart($userId);

        return new ConsolidatedCartDTO(
            userId: $userId,
            totalItems: $consolidated->totalItems,
            subtotal: $consolidated->subtotal,
            items: $consolidated->items,
            stockWarnings: $stockWarnings
        );
    }

    public function getPersistentCart(string $userId): ConsolidatedCartDTO
    {
        // Comprobación preventiva: si la tabla no existe en el esquema activo, retornar DTO vacío
        if (!Schema::hasTable('cart_items')) {
            return new ConsolidatedCartDTO(
                userId: $userId,
                totalItems: 0,
                subtotal: 0.0,
                items: [],
                stockWarnings: []
            );
        }

        $rows = DB::table('cart_items as ci')
            ->join('product_variants as pv', 'pv.id', '=', 'ci.variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->select([
                'ci.variant_id',
                'ci.quantity',
                'pv.sku',
                'pv.price as variant_price',
                'p.name as product_name',
                DB::raw('COALESCE(pv.price, p.base_price, 0) as effective_unit_price')
            ])
            ->where('ci.user_id', $userId)
            ->get();

        $items = [];
        $totalItems = 0;
        $subtotal = 0.0;

        foreach ($rows as $row) {
            $effectivePrice = (float) $row->effective_unit_price;
            $qty = (int) $row->quantity;

            $items[] = new CartItemDTO(
                variantId: (int) $row->variant_id,
                productName: (string) $row->product_name,
                sku: (string) $row->sku,
                price: $effectivePrice,
                quantity: $qty,
                attributes: []
            );

            $totalItems += $qty;
            $subtotal += ($effectivePrice * $qty);
        }

        return new ConsolidatedCartDTO(
            userId: $userId,
            totalItems: $totalItems,
            subtotal: round($subtotal, 2),
            items: $items,
            stockWarnings: []
        );
    }
}