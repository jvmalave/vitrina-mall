<?php

declare(strict_types=1);

namespace App\Services\Cart;

use App\DTOs\VariantStockDTO;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

class VariantVerificationService
{
    /**
     * Verifica la existencia, disponibilidad física y el precio efectivo de una variante
     * dentro del esquema tenant activo, contemplando ofertas flash vigentes en UTC.
     * Cumple con las reglas de negocio RN-E06-03.2 y RN-E07-03.2.
     *
     * @param int $variantId
     * @param int $requestedQty
     * @return VariantStockDTO
     *
     * @throws NotFoundHttpException Si la variante no existe en el catálogo.
     * @throws UnprocessableEntityHttpException Si el stock disponible es insuficiente.
     */
    public function verifyAvailableStock(int $variantId, int $requestedQty): VariantStockDTO
    {
        // Consulta relacional directa sobre el esquema activo conmutado en PostgreSQL
        $variant = DB::table('product_variants as pv')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->select([
                'pv.id as variant_id',
                'pv.sku',
                'pv.price as variant_price',
                'pv.stock',
                'pv.flash_price',
                'pv.flash_starts_at',
                'pv.flash_ends_at',
                'p.name as product_name',
                'p.base_price',
                'p.tax_rate as product_tax_rate',
                'c.tax_rate as category_tax_rate',
            ])
            ->where('pv.id', $variantId)
            ->where('p.is_active', true)
            ->first();

        if (! $variant) {
            throw new NotFoundHttpException("La variante de producto [ID: {$variantId}] no existe o no está activa en esta tienda.");
        }

        $availableStock = (int) $variant->stock;

        // Validación estricta de existencias físicas (RN-E06-03.2)
        if ($requestedQty <= 0) {
            throw new UnprocessableEntityHttpException('La cantidad solicitada debe ser un número entero mayor a cero.');
        }

        if ($availableStock < $requestedQty) {
            throw new UnprocessableEntityHttpException(
                "La cantidad solicitada ({$requestedQty}) supera las existencias físicas disponibles (Máximo: {$availableStock})."
            );
        }

        // 1. Resolución del precio regular base (precio específico de variante o herencia del producto base)
        $basePrice = ($variant->variant_price !== null && (float) $variant->variant_price > 0)
            ? (float) $variant->variant_price
            : (float) $variant->base_price;

        $effectivePrice = $basePrice;

        // 2. Evaluación determinista de Venta Flash activa en UTC (RN-E07-03.2)
        if ($variant->flash_price !== null && (float) $variant->flash_price > 0) {
            $nowUtc = Carbon::now('UTC');
            $startsAt = $variant->flash_starts_at !== null ? Carbon::parse($variant->flash_starts_at)->utc() : null;
            $endsAt = $variant->flash_ends_at !== null ? Carbon::parse($variant->flash_ends_at)->utc() : null;

            $isFlashActive = ($startsAt === null || $nowUtc->greaterThanOrEqualTo($startsAt)) &&
                             ($endsAt === null || $nowUtc->lessThanOrEqualTo($endsAt));

            if ($isFlashActive) {
                $effectivePrice = (float) $variant->flash_price;
            }
        }

        // Consulta de atributos asociados a la variante para el DTO
        $attributes = DB::table('variant_attribute_values as vav')
            ->join('attribute_values as av', 'av.id', '=', 'vav.attribute_value_id')
            ->join('attributes as a', 'a.id', '=', 'av.attribute_id')
            ->where('vav.variant_id', $variantId)
            ->pluck('av.value', 'a.name')
            ->toArray();

                $storeDefault = app(\App\Services\Commerce\TaxResolutionService::class)->getStoreDefaultTaxRate();
        $resolvedTaxRate = $variant->product_tax_rate !== null
            ? number_format((float) $variant->product_tax_rate, 2, '.', '')
            : ($variant->category_tax_rate !== null
                ? number_format((float) $variant->category_tax_rate, 2, '.', '')
                : $storeDefault);

        return new VariantStockDTO(
            variantId: (int) $variant->variant_id,
            productName: (string) $variant->product_name,
            sku: (string) $variant->sku,
            price: $effectivePrice,
            stock: $availableStock,
            attributes: $attributes,
            isAvailable: $availableStock > 0,
            taxRate: $resolvedTaxRate
        );
    }
}