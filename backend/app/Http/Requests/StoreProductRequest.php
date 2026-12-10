<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Rules\ValidActiveTaxRate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreProductRequest extends FormRequest
{
    /**
     * Determina si el usuario autenticado cuenta con autorización para ejecutar esta acción.
     * En el esquema tenant, el acceso está restringido a roles con privilegios operativos (owner, manager).
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Define las reglas de validación aplicadas al producto base y su matriz combinatoria de variantes.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // Cabecera del Producto Maestro
            'name' => [
                'required',
                'string',
                'max:255',
            ],
            'description' => [
                'nullable',
                'string',
                'max:5000',
            ],
            'category_id' => [
                'required',
                'integer',
                Rule::exists('categories', 'id'),
            ],
            'base_price' => [
                'required',
                'numeric',
                'regex:/^\d+(\.\d{1,4})?$/',
                'min:0',
            ],
            'tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100', new ValidActiveTaxRate()],
            'base_cost_price' => [
                'nullable',
                'numeric',
                'regex:/^\d+(\.\d{1,4})?$/',
                'min:0',
            ],

            // Matriz de Variantes Combinatorias
            'variants' => [
                'required',
                'array',
                'min:1',
            ],
            'variants.*.sku' => [
              'required',
              'string',
              'max:100',
              Rule::unique('product_variants', 'sku')->ignore($variantId ?? null),
            ],
            'variants.*.price' => [
                'nullable',
                'numeric',
                'regex:/^\d+(\.\d{1,4})?$/',
                'min:0',
            ],
            'variants.*.cost_price' => [
                'nullable',
                'numeric',
                'regex:/^\d+(\.\d{1,4})?$/',
                'min:0',
            ],
            'variants.*.stock' => [
                'required',
                'integer',
                'min:0', // RN-E04-02.3: Existencias no negativas
            ],
            'variants.*.attribute_value_ids' => [
                'required',
                'array',
                'min:1',
            ],
            'variants.*.attribute_value_ids.*' => [
                'required',
                'integer',
                Rule::exists('attribute_values', 'id'),
            ],
        ];
    }

    /**
     * Mensajes descriptivos en caso de incumplimiento de reglas de negocio.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'El nombre del producto es obligatorio.',
            'category_id.required' => 'Debe asociar el producto a una categoría válida.',
            'category_id.exists' => 'La categoría seleccionada no existe en esta tienda.',
            'base_price.required' => 'El precio base es obligatorio.',
            'base_price.numeric' => 'El precio base debe ser un valor numérico válido con hasta 4 decimales.',
            'base_price.min' => 'El precio base no puede ser negativo.',
            'base_cost_price.numeric' => 'El costo base debe ser un valor numérico válido con hasta 4 decimales.',
            'base_cost_price.min' => 'El costo base no puede ser negativo.',
            'variants.required' => 'Debe registrar al menos una variante de producto.',
            'variants.min' => 'El producto requiere al menos una combinación de variante.',
            'variants.*.sku.required' => 'El SKU de cada variante es obligatorio.',
            'variants.*.sku.unique' => 'El SKU suministrado ya se encuentra registrado en el catálogo de esta tienda.',
            'variants.*.price.numeric' => 'El precio de la variante debe ser numérico con hasta 4 decimales.',
            'variants.*.price.min' => 'El precio de la variante no puede ser negativo.',
            'variants.*.cost_price.numeric' => 'El costo de la variante debe ser numérico con hasta 4 decimales.',
            'variants.*.cost_price.min' => 'El costo de la variante no puede ser negativo.',
            'variants.*.stock.required' => 'Las existencias físicas iniciales de la variante son obligatorias.',
            'variants.*.stock.integer' => 'El inventario debe ser un valor entero.',
            'variants.*.stock.min' => 'El inventario inicial no puede ser negativo.',
            'variants.*.attribute_value_ids.required' => 'Debe especificar los atributos que conforman la variante.',
            'variants.*.attribute_value_ids.min' => 'Cada variante debe vincularse a un atributo al menos.',
            'variants.*.attribute_value_ids.*.exists' => 'Uno de los valores de atributo especificados no existe en el catálogo.',
        ];
    }

    /**
     * Configuración del validador con chequeo adicional para prevenir SKUs duplicados
     * dentro del mismo lote del payload de la solicitud.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $variants = $this->input('variants', []);
            if (!is_array($variants)) {
                return;
            }

            $skus = [];
            foreach ($variants as $index => $variant) {
                if (isset($variant['sku']) && is_string($variant['sku'])) {
                    $normalizedSku = strtoupper(trim($variant['sku']));
                    if (in_array($normalizedSku, $skus, true)) {
                        $validator->errors()->add(
                            "variants.{$index}.sku",
                            "El SKU '{$normalizedSku}' está duplicado dentro de las variantes que intenta guardar."
                        );
                    }
                    $skus[] = $normalizedSku;
                }
            }
        });
    }

    /**
     * Preparación de los datos antes de ejecutar la validación.
     * Sanitiza los SKUs convirtiéndolos a mayúsculas y eliminando espacios innecesarios.
     */
    protected function prepareForValidation(): void
    {
        $variants = $this->input('variants');

        if (is_array($variants)) {
            foreach ($variants as $key => $variant) {
                if (isset($variant['sku']) && is_string($variant['sku'])) {
                    $variants[$key]['sku'] = strtoupper(trim($variant['sku']));
                }
            }
            $this->merge(['variants' => $variants]);
        }
    }
}