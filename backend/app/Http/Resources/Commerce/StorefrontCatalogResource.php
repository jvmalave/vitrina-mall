<?php

declare(strict_types=1);

namespace App\Http\Resources\Commerce;

use App\Models\Product;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Product
 */
class StorefrontCatalogResource extends JsonResource
{
    /**
     * Transforma la colección del catálogo público calculando
     * de forma determinista la cobertura de ventas flash (FULL, PARTIAL, NONE),
     * la fecha de expiración más próxima y el resumen limpio de variantes en promoción.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $nowUtc = Carbon::now('UTC');

        $variants = $this->relationLoaded('variants')
            ? $this->variants
            : $this->variants()->get();

        $totalVariants = $variants->count();

        $activeFlashVariants = $variants->filter(function ($variant) use ($nowUtc) {
            if ($variant->flash_price === null || (float) $variant->flash_price <= 0) {
                return false;
            }

            $startsAt = $variant->flash_starts_at ? Carbon::parse($variant->flash_starts_at)->utc() : null;
            $endsAt = $variant->flash_ends_at ? Carbon::parse($variant->flash_ends_at)->utc() : null;

            return ($startsAt === null || $nowUtc->greaterThanOrEqualTo($startsAt)) &&
                  ($endsAt === null || $nowUtc->lessThanOrEqualTo($endsAt));
        })->values();

        $flashCount = $activeFlashVariants->count();
        $hasFlash = $flashCount > 0;

        $coverage = 'NONE';
        if ($hasFlash) {
            $coverage = ($flashCount === $totalVariants && $totalVariants > 0) ? 'FULL' : 'PARTIAL';
        }

        $basePriceMin = $variants->min('price') !== null ? (float) $variants->min('price') : (float) $this->base_price;
        $basePriceMax = $variants->max('price') !== null ? (float) $variants->max('price') : (float) $this->base_price;
        $winningFlashVariant = $hasFlash
            ? $activeFlashVariants->sortBy(fn ($v) => (float) $v->flash_price)->first()
            : null;
        $minFlashPrice = $winningFlashVariant ? (float) $winningFlashVariant->flash_price : null;
        $flashBasePrice = $winningFlashVariant
            ? (((float) ($winningFlashVariant->price ?? 0) > 0) ? (float) $winningFlashVariant->price : (float) $this->base_price)
            : null;

        // Fecha de expiración más próxima entre las variantes en oferta activa
        $nearestEndsAt = null;
        if ($hasFlash) {
            $endDates = $activeFlashVariants
                ->pluck('flash_ends_at')
                ->filter()
                ->map(fn ($dt) => Carbon::parse($dt)->utc())
                ->sort();

            if ($endDates->isNotEmpty()) {
                $nearestEndsAt = $endDates->first()->toIso8601String();
            }
        }

        // Resumen compacto de variantes en promoción usando relaciones Eloquent o SKU limpio
        $flashVariantsSummary = [];
        if ($hasFlash) {
            foreach ($activeFlashVariants as $fv) {
                $label = '';
                if (method_exists($fv, 'attributeValues')) {
                    try {
                        $vals = $fv->relationLoaded('attributeValues')
                            ? $fv->attributeValues
                            : $fv->attributeValues()->get();
                        if ($vals && $vals->isNotEmpty()) {
                            $label = $vals->pluck('value')->implode(' · ');
                        }
                    } catch (\Throwable) {
                        $label = '';
                    }
                }

                if ($label === '') {
                    // Extraer sufijo legible del SKU (ej: ZAP-PRO-AZU-43 -> AZU · 43)
                    $sku = (string) ($fv->sku ?? '');
                    $parts = explode('-', $sku);
                    $label = count($parts) >= 3
                        ? implode(' · ', array_slice($parts, -2))
                        : ($sku !== '' ? $sku : ('Var #' . $fv->id));
                }

                if (! in_array($label, $flashVariantsSummary, true)) {
                    $flashVariantsSummary[] = $label;
                }
            }
        }

        $categoryName = null;
        if ($this->relationLoaded('category') && $this->category) {
            $categoryName = (string) $this->category->name;
        } elseif (! empty($this->category_id)) {
            try {
                $categoryName = (string) (\Illuminate\Support\Facades\DB::table('categories')
                    ->where('id', $this->category_id)
                    ->value('name') ?? '');
            } catch (\Throwable) {
                $categoryName = null;
            }
        }

        return [
            'id'                     => (string) $this->id,
            'category_id'            => $this->category_id ?? null,
            'category_name'          => ($categoryName !== null && $categoryName !== '') ? $categoryName : 'Catálogo General',
            'categoryName'           => ($categoryName !== null && $categoryName !== '') ? $categoryName : 'Catálogo General',
            'name'                   => (string) $this->name,
            'slug'                   => (string) $this->slug,
            'description'            => (string) $this->description,
            'base_price'             => (float) $this->base_price,
            'basePrice'              => (float) $this->base_price,
            'base_price_min'         => $basePriceMin,
            'base_price_max'         => $basePriceMax,
            'has_flash_sale'         => $hasFlash,
            'hasFlashSale'           => $hasFlash,
            'flash_coverage'         => $coverage,
            'flashCoverage'          => $coverage,
            'flash_base_price'       => $flashBasePrice,
            'flashBasePrice'         => $flashBasePrice,
            'min_flash_price'        => $minFlashPrice,
            'minFlashPrice'          => $minFlashPrice,
            'flash_ends_at'          => $nearestEndsAt,
            'flashEndsAt'            => $nearestEndsAt,
            'flash_variants_count'   => $flashCount,
            'flash_variants_summary' => $flashVariantsSummary,
            'server_time_utc'        => $nowUtc->toIso8601String(),
            'images'                 => $this->relationLoaded('images') ? $this->images : [],
        ];
    }
}
