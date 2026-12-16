<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Carbon\Carbon;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class BatchFlashSaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'variant_ids'     => ['required', 'array', 'min:1'],
            'variant_ids.*'   => ['required', 'integer'],
            'discount_mode'   => ['nullable', 'string', 'in:fixed_price,percentage,fixed_amount'],
            'discount_value'  => ['required_without:flash_price', 'nullable', 'numeric', 'min:0.0001'],
            'flash_price'     => ['required_without:discount_value', 'nullable', 'numeric', 'min:0.0001'],
            'flash_starts_at' => ['nullable', 'date'],
            'flash_ends_at'   => ['required', 'date'],
        ];
    }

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

            $mode = (string) ($this->input('discount_mode') ?? 'fixed_price');
            $value = $this->input('discount_value', $this->input('flash_price'));

            if ($mode === 'percentage' && is_numeric($value)) {
                $pct = (float) $value;
                if ($pct <= 0 || $pct >= 100) {
                    $validator->errors()->add(
                        'discount_value',
                        'El porcentaje de descuento debe ser mayor a 0% y menor a 100%.'
                    );
                }
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'variant_ids.required'           => 'Debe seleccionar al menos una variante para aplicar la oferta.',
            'variant_ids.min'                => 'Debe incluir al menos un identificador de variante en la solicitud.',
            'variant_ids.*.integer'          => 'El identificador de variante debe ser numérico.',
            'discount_mode.in'               => 'El modo de descuento debe ser percentage, fixed_amount o fixed_price.',
            'discount_value.required_without'=> 'El valor del descuento o precio promocional es obligatorio.',
            'discount_value.numeric'         => 'El valor promocional debe tener un formato numérico válido.',
            'discount_value.min'             => 'El valor promocional debe ser mayor a cero.',
            'flash_price.required_without'   => 'El precio promocional flash es obligatorio.',
            'flash_price.numeric'            => 'El precio promocional debe tener un formato numérico válido.',
            'flash_price.min'                => 'El precio promocional debe ser mayor a cero.',
            'flash_ends_at.required'         => 'La fecha y hora de culminación de la oferta es obligatoria.',
        ];
    }
}
