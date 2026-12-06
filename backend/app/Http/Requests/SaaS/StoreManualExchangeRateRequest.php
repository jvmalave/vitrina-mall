<?php

declare(strict_types=1);

namespace App\Http\Requests\SaaS;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validación de carga manual de contingencia de la Tasa Oficial BCV (USD -> VES).
 * Cumple Regla de Oro #2: formato decimal estricto compatible con numeric(12,4) y BCMath.
 */
class StoreManualExchangeRateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('rate_ves') && is_string($this->input('rate_ves'))) {
            $this->merge([
                'rate_ves' => str_replace(',', '.', trim($this->input('rate_ves'))),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'rate_ves' => ['required', 'regex:/^\d{1,8}(\.\d{1,4})?$/', 'gt:0'],
            'operation_date' => ['required', 'date_format:Y-m-d'],
            'value_date' => ['required', 'date_format:Y-m-d'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'rate_ves.required' => 'La tasa oficial en Bolívares (Bs./USD) es obligatoria.',
            'rate_ves.regex' => 'La tasa debe ser un número positivo con máximo 8 enteros y 4 decimales (ej. 914.0218).',
            'rate_ves.gt' => 'La tasa oficial debe ser estrictamente mayor a cero.',
            'operation_date.required' => 'La fecha de operación es obligatoria.',
            'operation_date.date_format' => 'La fecha de operación debe tener formato YYYY-MM-DD.',
            'value_date.required' => 'La Fecha Valor bancaria es obligatoria.',
            'value_date.date_format' => 'La Fecha Valor debe tener formato YYYY-MM-DD.',
        ];
    }
}
