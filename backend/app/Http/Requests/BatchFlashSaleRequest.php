<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Carbon\Carbon;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class BatchFlashSaleRequest extends FormRequest
{
    /**
     * Determina si el usuario autenticado está autorizado para ejecutar la acción.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Reglas de validación para la activación masiva de ofertas flash.
     * Cumple con precisión financiera (numeric 12,4) y temporalidad UTC.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'variant_ids'      => ['required', 'array', 'min:1'],
            'variant_ids.*'    => ['required', 'integer'],
            'flash_price'      => ['required', 'numeric', 'min:0.0001'],
            'flash_starts_at'  => ['nullable', 'date'],
            'flash_ends_at'    => ['required', 'date'],
        ];
    }

    /**
     * Validaciones adicionales de negocio tras las reglas estructurales.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function ($validator) {
            $endsAt = $this->input('flash_ends_at');
            if ($endsAt) {
                $endsAtUtc = Carbon::parse($endsAt)->utc();
                if ($endsAtUtc->lessThanOrEqualTo(Carbon::now('UTC'))) {
                    $validator->errors()->add(
                        'flash_ends_at',
                        'La fecha de expiración de la oferta flash debe ser estrictamente futura en UTC.'
                    );
                }
            }
        });
    }

    /**
     * Mensajes descriptivos de error para el backoffice.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'variant_ids.required'     => 'Debe seleccionar al menos una variante para aplicar la oferta.',
            'variant_ids.min'          => 'Debe incluir al menos un identificador de variante en la solicitud.',
            'variant_ids.*.integer'    => 'El identificador de variante debe ser numérico.',
            'flash_price.required'     => 'El precio promocional flash es obligatorio.',
            'flash_price.numeric'      => 'El precio promocional debe tener un formato numérico válido.',
            'flash_price.min'          => 'El precio promocional debe ser mayor a cero.',
            'flash_ends_at.required'   => 'La fecha y hora de culminación de la oferta es obligatoria.',
        ];
    }
}