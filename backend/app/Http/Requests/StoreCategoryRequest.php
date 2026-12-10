<?php

namespace App\Http\Requests;

use App\Rules\ValidActiveTaxRate;
use Illuminate\Foundation\Http\FormRequest;

class StoreCategoryRequest extends FormRequest
{
    /**
     * Determina si el usuario está autorizado a realizar esta solicitud.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Reglas de validación para la creación de categorías en el esquema tenant_{uuid}.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name'        => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:1000'],
            'tax_rate'    => ['nullable', 'numeric', 'min:0', 'max:100', new ValidActiveTaxRate()],
            'parent_id'   => ['nullable', 'integer', 'exists:categories,id'],
            'is_active'   => ['nullable', 'boolean'],
        ];
    }

    /**
     * Mensajes de error personalizados para las reglas de validación.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'El nombre de la categoría es obligatorio.',
            'name.max'      => 'El nombre de la categoría debe tener menos de 150 caracteres.',
            'description.max' => 'La descripción de la categoría debe tener menos de 1000 caracteres.',
            'parent_id.exists' => 'La categoría padre especificada no existe.',
            'is_active.boolean' => 'El campo is_active debe ser un valor booleano.',
        ];
    }
}