<?php

declare(strict_types=1);

namespace App\Services\Commerce;

use App\Models\ProductVariant;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class FlashSaleManagementService
{
    /**
     * Retorna todas las variantes que poseen una oferta flash activa o programada.
     * Preserva la funcionalidad existente del listado administrativo.
     */
    public function getActiveFlashSales(): Collection
    {
        return ProductVariant::query()
            ->with(['product'])
            ->whereNotNull('flash_price')
            ->whereNotNull('flash_ends_at')
            ->orderByDesc('flash_ends_at')
            ->get();
    }

    /**
     * Configura o actualiza la oferta flash sobre una variante específica.
     * Preserva el contrato original de edición individual.
     */
    public function updateFlashSale(int $variantId, string $flashPrice, ?string $startsAt, string $endsAt): ProductVariant
    {
        /** @var ProductVariant $variant */
        $variant = ProductVariant::findOrFail($variantId);

        $variant->update([
            'flash_price'     => number_format((float) $flashPrice, 4, '.', ''),
            'flash_starts_at' => $startsAt ? Carbon::parse($startsAt)->utc() : Carbon::now('UTC'),
            'flash_ends_at'   => Carbon::parse($endsAt)->utc(),
        ]);

        return $variant->load('product');
    }

    /**
     * Remueve la oferta flash de una variante restaurándola a su precio regular.
     * Preserva el contrato original de revocación.
     */
    public function removeFlashSale(int $variantId): ProductVariant
    {
        /** @var ProductVariant $variant */
        $variant = ProductVariant::findOrFail($variantId);

        $variant->update([
            'flash_price'     => null,
            'flash_starts_at' => null,
            'flash_ends_at'   => null,
        ]);

        return $variant->load('product');
    }

    /**
     * Obtiene los productos activos junto con sus variantes y atributos
     * formateados para alimentar la selección en cascada en tenant-admin (Observación 2).
     *
     * @return array
     */
    public function getProductsWithVariantsForSelector(): array
    {
        $products = DB::table('products')
            ->select(['id', 'name', 'base_price', 'slug'])
            ->where('is_active', true)
            ->orderBy('name', 'asc')
            ->get();

        $result = [];

        foreach ($products as $product) {
            $variants = DB::table('product_variants as pv')
                ->select([
                    'pv.id',
                    'pv.sku',
                    'pv.price',
                    'pv.stock',
                    'pv.flash_price',
                    'pv.flash_starts_at',
                    'pv.flash_ends_at',
                ])
                ->where('pv.product_id', $product->id)
                ->orderBy('pv.sku', 'asc')
                ->get();

            $formattedVariants = $variants->map(function ($variant) use ($product) {
                // Recuperar los atributos legibles de la variante (Color, Talla, etc.)
                $attributes = DB::table('variant_attribute_values as vav')
                    ->join('attribute_values as av', 'av.id', '=', 'vav.attribute_value_id')
                    ->join('attributes as a', 'a.id', '=', 'av.attribute_id')
                    ->where('vav.variant_id', $variant->id)
                    ->pluck('av.value', 'a.name')
                    ->toArray();

                $attrLabel = empty($attributes)
                    ? $variant->sku
                    : collect($attributes)->map(fn ($val, $key) => "{$key}: {$val}")->implode(' | ');

                $regularPrice = ($variant->price !== null && (float) $variant->price > 0)
                    ? (float) $variant->price
                    : (float) $product->base_price;

                return [
                    'id'              => (int) $variant->id,
                    'sku'             => (string) $variant->sku,
                    'regular_price'   => $regularPrice,
                    'stock'           => (int) $variant->stock,
                    'label'           => "{$variant->sku} ({$attrLabel}) - Stock: {$variant->stock} - Base: \${$regularPrice}",
                    'flash_price'     => $variant->flash_price !== null ? (float) $variant->flash_price : null,
                    'flash_starts_at' => $variant->flash_starts_at,
                    'flash_ends_at'   => $variant->flash_ends_at,
                ];
            });

            $result[] = [
                'id'         => (string) $product->id,
                'name'       => (string) $product->name,
                'slug'       => (string) $product->slug,
                'base_price' => (float) $product->base_price,
                'variants'   => $formattedVariants->values()->all(),
            ];
        }

        return $result;
    }

    /**
     * Aplica de forma masiva (Batch) una oferta flash sobre un listado de variantes (Observación 3).
     * Garantiza atomicidad transaccional ACID y precisión financiera (numeric 12,4).
     *
     * @param array<int> $variantIds
     * @param string $flashPrice
     * @param string|null $startsAt
     * @param string $endsAt
     * @return int Cantidad de variantes actualizadas
     */
    public function applyBatchFlashSale(
        array $variantIds,
        string $flashPrice,
        ?string $startsAt,
        string $endsAt,
        string $discountMode = 'fixed_price'
    ): int {
        if (empty($variantIds)) {
            return 0;
        }

        $rawValue = number_format((float) $flashPrice, 4, '.', '');
        $startsAtUtc = $startsAt ? Carbon::parse($startsAt)->utc() : Carbon::now('UTC');
        $endsAtUtc = Carbon::parse($endsAt)->utc();
        $nowUtc = Carbon::now('UTC');

        return DB::transaction(function () use ($variantIds, $rawValue, $discountMode, $startsAtUtc, $endsAtUtc, $nowUtc) {
            $variants = DB::table('product_variants as pv')
                ->join('products as p', 'p.id', '=', 'pv.product_id')
                ->whereIn('pv.id', $variantIds)
                ->select(['pv.id', 'pv.sku', 'pv.price', 'p.base_price'])
                ->lockForUpdate()
                ->get();

            $updates = [];
            $conflicts = [];

            foreach ($variants as $v) {
                $regularPrice = ((float) ($v->price ?? 0) > 0)
                    ? number_format((float) $v->price, 4, '.', '')
                    : number_format((float) $v->base_price, 4, '.', '');

                if ($discountMode === 'percentage') {
                    $factor = bcdiv(bcsub('100.0000', $rawValue, 4), '100.0000', 6);
                    $computed = number_format((float) bcmul($regularPrice, $factor, 4), 2, '.', '');
                    $computedPrice = number_format((float) $computed, 4, '.', '');
                } elseif ($discountMode === 'fixed_amount') {
                    $computedPrice = bcsub($regularPrice, $rawValue, 4);
                } else {
                    $computedPrice = $rawValue;
                }

                // Guardrail estricto: la oferta siempre debe ser > 0 y estrictamente menor al precio base
                if (bccomp($computedPrice, '0.0000', 4) <= 0 || bccomp($computedPrice, $regularPrice, 4) >= 0) {
                    $baseFmt = number_format((float) $regularPrice, 2, '.', '');
                    $resFmt = number_format((float) $computedPrice, 2, '.', '');
                    $conflicts[] = "{$v->sku} (Base: \${$baseFmt} → Flash: \${$resFmt})";
                    continue;
                }

                $updates[(int) $v->id] = $computedPrice;
            }

            if (! empty($conflicts)) {
                throw new \DomainException(
                    'El precio promocional debe ser mayor a $0 y menor al precio base en todas las variantes. Conflictos: ' . implode(', ', $conflicts)
                );
            }

            $updatedCount = 0;
            foreach ($updates as $id => $price) {
                $updatedCount += DB::table('product_variants')
                    ->where('id', $id)
                    ->update([
                        'flash_price'     => $price,
                        'flash_starts_at' => $startsAtUtc,
                        'flash_ends_at'   => $endsAtUtc,
                        'updated_at'      => $nowUtc,
                    ]);
            }

            return $updatedCount;
        });
    }

    /**
     * Revoca de forma masiva las ofertas flash para un conjunto de variantes.
     * Restablece los campos a null de forma atómica en PostgreSQL.
     *
     * @param array<int> $variantIds
     * @return int Cantidad de variantes restauradas
     */
    public function applyBatchRevoke(array $variantIds): int
    {
        if (empty($variantIds)) {
            return 0;
        }

        return DB::transaction(function () use ($variantIds) {
            return DB::table('product_variants')
                ->whereIn('id', $variantIds)
                ->update([
                    'flash_price'     => null,
                    'flash_starts_at' => null,
                    'flash_ends_at'   => null,
                    'updated_at'      => Carbon::now('UTC'),
                ]);
        });
    }
}