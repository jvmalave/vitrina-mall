<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Valida la carga útil enviada en lote para la actualización reactiva de inventario y precios.
 * Regla de Negocio: RN-E05-02.1 (Validación Estricta de Existencias Físicas y Precios).
 */
class BatchInventoryUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1'],
            'items.*.variant_id' => [
                'required',
                'integer',
                Rule::exists('product_variants', 'id'),
            ],
            'items.*.stock' => ['required', 'integer', 'min:0'],
            'items.*.price' => ['nullable', 'numeric', 'min:0'],
            'items.*.cost_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.low_stock_threshold' => ['nullable', 'integer', 'min:0'],
        ];
    }

    public function messages(): array
    {
        return [
            'items.required' => 'Debe suministrar al menos una variante para actualizar.',
            'items.*.variant_id.exists' => 'La variante seleccionada no existe o fue dada de baja en este comercio.',
            'items.*.stock.min' => 'El inventario no puede ser inferior a cero bajo ninguna circunstancia.',
            'items.*.price.min' => 'El precio de venta no puede ser negativo.',
            'items.*.low_stock_threshold.min' => 'El umbral de inventario mínimo debe ser un entero igual o superior a cero.',
        ];
    }
}