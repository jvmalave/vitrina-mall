<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ApplyCouponRequest extends FormRequest
{
    /**
     * Determina si el usuario o visitante está autorizado a invocar la solicitud.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Preparación previa a la validación de entrada.
     * Sanitiza el código promocional a mayúsculas y sin espacios laterales.
     */
    protected function prepareForValidation(): void
    {
        if ($this->has('code') && is_string($this->input('code'))) {
            $this->merge([
                'code' => strtoupper(trim($this->input('code'))),
            ]);
        }
    }

    /**
     * Reglas de validación para la aplicación de cupón en checkout.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'code' => [
                'required',
                'string',
                'min:3',
                'max:50',
            ],
            'session_id' => [
                'nullable',
                'string',
                'uuid',
            ],
        ];
    }

    /**
     * Mensajes descriptivos en caso de incumplimiento de reglas.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'code.required' => 'El código de cupón es obligatorio.',
            'code.min' => 'El código de cupón debe tener al menos 3 caracteres.',
            'code.max' => 'El código de cupón no puede exceder los 50 caracteres.',
            'session_id.uuid' => 'El identificador de sesión del carrito debe tener formato UUID válido.',
        ];
    }
}