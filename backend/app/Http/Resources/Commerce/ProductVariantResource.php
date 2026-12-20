<?php

declare(strict_types=1);

namespace App\Http\Resources\Commerce;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductVariantResource extends JsonResource
{
    /**
     * Transforma la variante garantizando precisión decimal como string (prohibición de floats).
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isFlashActive = method_exists($this->resource, 'isFlashSaleActive')
            ? (bool) $this->resource->isFlashSaleActive()
            : (
                !empty($this->flash_price)
                && !empty($this->flash_ends_at)
                && now('UTC')->lt($this->flash_ends_at)
                && (empty($this->flash_starts_at) || now('UTC')->gte($this->flash_starts_at))
            );

        $basePriceFormatted = number_format((float) $this->price, 2, '.', '');
        $flashPriceFormatted = $this->flash_price !== null
            ? number_format((float) $this->flash_price, 2, '.', '')
            : null;

        $effectivePriceFormatted = ($isFlashActive && $flashPriceFormatted !== null)
            ? $flashPriceFormatted
            : $basePriceFormatted;

        $attributesMap = [];
        $attributeValuesList = [];

        if ($this->relationLoaded('attributeValues')) {
            foreach ($this->attributeValues as $attrVal) {
                $attrName = $attrVal->relationLoaded('attribute') && $attrVal->attribute
                    ? $attrVal->attribute->name
                    : 'Opción';
                $attributesMap[$attrName] = $attrVal->value;
                $attributeValuesList[] = [
                    'id' => $attrVal->id,
                    'attribute_id' => $attrVal->attribute_id,
                    'value' => $attrVal->value,
                    'attribute_name' => $attrName,
                    'hex_color' => $attrVal->hex_color ?? null,
                ];
            }
        }

        return [
            'id'                => (int) $this->id,
            'product_id'        => (string) $this->product_id,
            'sku'               => (string) $this->sku,
            'price'             => $basePriceFormatted,
            'base_price'        => $basePriceFormatted,
            'effective_price'   => $effectivePriceFormatted,
            'effectivePrice'    => (float) $effectivePriceFormatted,
            'is_flash_active'   => $isFlashActive,
            'isFlashActive'     => $isFlashActive,
            'flash_price'       => $isFlashActive ? $flashPriceFormatted : null,
            'flashPrice'        => $isFlashActive && $flashPriceFormatted !== null ? (float) $flashPriceFormatted : null,
            'flash_starts_at'   => $this->flash_starts_at ? (is_string($this->flash_starts_at) ? $this->flash_starts_at : $this->flash_starts_at->copy()->setTimezone('UTC')->toIso8601String()) : null,
            'flash_ends_at'     => $this->flash_ends_at ? (is_string($this->flash_ends_at) ? $this->flash_ends_at : $this->flash_ends_at->copy()->setTimezone('UTC')->toIso8601String()) : null,
            'flashEndsAt'       => $this->flash_ends_at ? (is_string($this->flash_ends_at) ? $this->flash_ends_at : $this->flash_ends_at->copy()->setTimezone('UTC')->toIso8601String()) : null,
            'stock'             => (int) $this->stock,
            'is_active'         => (bool) ($this->is_active ?? true),
            'attributes'        => $attributesMap,
            'attribute_values'  => $attributeValuesList,
        ];
    }
}
