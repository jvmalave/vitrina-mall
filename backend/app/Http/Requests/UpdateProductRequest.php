<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Product;
use App\Rules\ValidActiveTaxRate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // Resolver de forma defensiva el UUID del producto según el nombre del parámetro en routes/api.php
        $routeParam = $this->route('product') ?? $this->route('id');
        $productId = $routeParam instanceof Product ? (string) $routeParam->id : (string) $routeParam;

        $rules = [
            'name' => ['required', 'string', 'min:3', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'category_id' => ['required', 'integer', Rule::exists('categories', 'id')->whereNull('deleted_at')],
            'base_price' => ['required', 'numeric', 'min:0'],
            'base_cost_price' => ['nullable', 'numeric', 'min:0'],
            'tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100', new ValidActiveTaxRate()],
            'is_active' => ['boolean'],
            'variants' => ['required', 'array', 'min:1'],
            'variants.*.id' => [
                'nullable',
                'integer',
                Rule::exists('product_variants', 'id')->where(function ($query) use ($productId) {
                    if (!empty($productId)) {
                        $query->where('product_id', $productId);
                    }
                }),
            ],
            'variants.*.price' => ['nullable', 'numeric', 'min:0'],
            'variants.*.cost_price' => ['nullable', 'numeric', 'min:0'],
            'variants.*.stock' => ['required', 'integer', 'min:0'],
            'variants.*.attribute_value_ids' => ['nullable', 'array'],
            'variants.*.attribute_value_ids.*' => ['integer', Rule::exists('attribute_values', 'id')],
        ];

        // Validación dinámica de SKU ignorando el ID propio de la variante existente
        $variants = $this->input('variants', []);
        if (is_array($variants)) {
            foreach ($variants as $index => $variant) {
                $variantId = !empty($variant['id']) ? (int) $variant['id'] : null;

                $rules["variants.{$index}.sku"] = [
                    'nullable',
                    'string',
                    'max:100',
                    Rule::unique('product_variants', 'sku')
                        ->ignore($variantId),
                ];
            }
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'variants.*.sku.unique' => 'El SKU asignado ya está en uso por otra variante activa.',
            'variants.*.stock.min' => 'El inventario de cada variante no puede ser negativo.',
        ];
    }
}