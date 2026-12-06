<?php

declare(strict_types=1);

namespace App\Http\Resources\Commerce;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductDetailResource extends JsonResource
{
    /**
     * Transforma el recurso en un array estructurado con atributos consolidados.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $attributesMap = [];
        if ($this->relationLoaded('variants')) {
            foreach ($this->variants as $variant) {
                if ($variant->relationLoaded('attributeValues')) {
                    foreach ($variant->attributeValues as $val) {
                        $attr = $val->attribute;
                        if ($attr) {
                            $attrId = (int) $attr->id;
                            if (!isset($attributesMap[$attrId])) {
                                $attributesMap[$attrId] = [
                                    'id'      => $attrId,
                                    'name'    => $attr->name,
                                    'code'    => strtolower($attr->name),
                                    'options' => [],
                                ];
                            }
                            if (!in_array($val->value, $attributesMap[$attrId]['options'], true)) {
                                $attributesMap[$attrId]['options'][] = $val->value;
                            }
                        }
                    }
                }
            }
        }

        return [
            'id'              => (string) $this->id,
            'name'            => $this->name,
            'slug'            => $this->slug,
            'description'     => $this->description,
            'base_price'      => (float) $this->base_price,
            'basePrice'       => (float) $this->base_price,
            'category_name'   => $this->category?->name ?? 'Catálogo',
            'categoryName'    => $this->category?->name ?? 'Catálogo',
            'currency'        => 'USD',
            'server_time_utc' => Carbon::now('UTC')->toIso8601String(),
            'serverTimeUtc'   => Carbon::now('UTC')->toIso8601String(),
            'attributes'      => array_values($attributesMap),
            'variants'        => ProductVariantResource::collection($this->whenLoaded('variants')),
            'images'          => $this->whenLoaded('images'),
        ];
    }
}