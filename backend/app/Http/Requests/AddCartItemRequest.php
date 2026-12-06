<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AddCartItemRequest extends FormRequest
{
    /**
     * Determina si el usuario está autorizado a realizar esta solicitud.
     * El carrito anónimo está abierto a cualquier visitante del Storefront.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Reglas de validación para la adición de artículos al carrito volátil.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'variant_id' => ['required', 'integer', 'min:1'],
            'quantity'   => ['required', 'integer', 'min:1', 'max:999'],
        ];
    }

    /**
     * Mensajes descriptivos en caso de error de validación.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'variant_id.required' => 'El identificador de la variante es obligatorio.',
            'variant_id.integer'  => 'El identificador de la variante debe ser un número entero.',
            'variant_id.min'      => 'El identificador de la variante debe ser válido.',
            'quantity.required'   => 'La cantidad solicitada es obligatoria.',
            'quantity.integer'    => 'La cantidad debe ser un número entero.',
            'quantity.min'        => 'Debe solicitar al menos una unidad del producto.',
            'quantity.max'        => 'La cantidad solicitada supera el límite máximo permitido por pedido.',
        ];
    }

    public function getVariantId(): int
    {
        return (int) $this->input('variant_id');
    }

    public function getQuantity(): int
    {
        return (int) $this->input('quantity');
    }
}