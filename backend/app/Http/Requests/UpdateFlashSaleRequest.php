<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateFlashSaleRequest extends FormRequest
{
    /**
     * Determina si el usuario o contexto de inquilino tiene autorización para esta solicitud.
     */
    public function authorize(): bool
    {
        // En el panel de administración, la seguridad perimetral se gobierna por la resolución
        // del inquilino y los Guards de Angular/API. Permitir la ejecución si el contexto del tenant existe.
        return true;
    }

    public function rules(): array
    {
        return [
            'variant_id'      => ['required', 'integer', 'exists:product_variants,id'],
            'flash_price'     => ['required', 'numeric', 'min:0.01'],
            'flash_starts_at' => ['nullable', 'date'],
            'flash_ends_at'   => ['required', 'date', 'after:now'],
        ];
    }

    public function messages(): array
    {
        return [
            'variant_id.exists'   => 'La variante seleccionada no existe en el catálogo de la tienda.',
            'flash_price.min'     => 'El precio promocional debe ser superior a cero.',
            'flash_ends_at.after' => 'La fecha de finalización debe ser estrictamente futura.',
        ];
    }
}