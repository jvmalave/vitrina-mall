<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreAttributeRequest extends FormRequest
{
    /**
     * Determina si el usuario está autorizado a realizar esta solicitud.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Reglas de validación para atributos y valores dentro del esquema tenant_{uuid}.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name'     => ['required', 'string', 'max:100'],
            'values'   => ['nullable', 'array'],
            'values.*' => ['required', 'string', 'max:100'],
            'value_colors' => ['nullable', 'array'],
            'value_colors.*' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
        ];
    }

    /**
     * Mensajes de error personalizados.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required'     => 'El nombre del atributo es obligatorio.',
            'name.max'          => 'El nombre del atributo no debe superar los 100 caracteres.',
            'values.array'      => 'Los valores deben enviarse en formato de lista.',
            'values.*.required' => 'Cada valor de atributo debe ser un texto válido.',
            'values.*.max'      => 'Cada valor de atributo no debe superar los 100 caracteres.',
        ];
    }
}