<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCouponRequest extends FormRequest
{
    /**
     * Determina si el usuario posee autorización para ejecutar la solicitud.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Normaliza los datos antes de aplicar las reglas de validación.
     */
    protected function prepareForValidation(): void
    {
        $mergeData = [];

        if ($this->has('code')) {
            $mergeData['code'] = strtoupper(trim((string) $this->input('code')));
        }

        if (!$this->has('scope') || empty($this->input('scope'))) {
            $mergeData['scope'] = 'ALL';
        }

        if (!$this->has('exclude_flash_items')) {
            $mergeData['exclude_flash_items'] = true;
        }

        if (!empty($mergeData)) {
            $this->merge($mergeData);
        }
    }

    /**
     * Reglas de validación relacional y de dominio para parametrización de cupones.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'code' => [
                'required',
                'string',
                'max:50',
                // Unicidad confinada al esquema actual resuelto del tenant (RN-E07-01.1)
                Rule::unique('coupons', 'code'),
            ],
            'type' => [
                'required',
                'string',
                Rule::in(['percentage', 'fixed_amount']),
            ],
            'scope' => [
                'required',
                'string',
                Rule::in(['ALL', 'CATEGORIES', 'PRODUCTS']),
            ],
            'exclude_flash_items' => [
                'sometimes',
                'boolean',
            ],
            'value' => [
                'required',
                'numeric',
                function ($attribute, $value, $fail) {
                    $type = $this->input('type');
                    if ($type === 'percentage' && ($value < 1 || $value > 100)) {
                        $fail('El porcentaje debe estar comprendido entre 1 y 100.');
                    } elseif ($type === 'fixed_amount' && $value <= 0) {
                        $fail('El valor del monto fijo debe ser estrictamente mayor a cero.');
                    }
                },
            ],
            'min_purchase_amount' => [
                'nullable',
                'numeric',
                'min:0',
            ],
            'usage_limit_global' => [
                'nullable',
                'integer',
                'min:1',
            ],
            'usage_limit_per_user' => [
                'nullable',
                'integer',
                'min:1',
            ],
            'starts_at' => [
                'nullable',
                'date',
            ],
            'expires_at' => [
                'required',
                'date',
                // Vigencia estrictamente futura en UTC (RN-E07-01.2)
                function ($attribute, $value, $fail) {
                    if (!$value) {
                        return;
                    }

                    $expirationDate = Carbon::parse($value)->utc();
                    if ($expirationDate->lessThanOrEqualTo(Carbon::now('UTC'))) {
                        $fail('La fecha de expiración debe ser estrictamente futura en UTC.');
                    }

                    $startsAt = $this->input('starts_at');
                    if ($startsAt) {
                        $startDate = Carbon::parse($startsAt)->utc();
                        if ($expirationDate->lessThanOrEqualTo($startDate)) {
                            $fail('La fecha de expiración debe ser posterior a la fecha de inicio.');
                        }
                    }
                },
            ],

            // Reglas de Segmentación Granular (US-E07-01.B)
            'category_ids' => [
                'required_if:scope,CATEGORIES',
                'prohibited_unless:scope,CATEGORIES',
                'array',
                'min:1',
            ],
            'category_ids.*' => [
                'integer',
                Rule::exists('categories', 'id'),
            ],

            'product_ids' => [
                'required_if:scope,PRODUCTS',
                'prohibited_unless:scope,PRODUCTS',
                'array',
                'min:1',
            ],
            'product_ids.*' => [
                'string',
                Rule::exists('products', 'id'),
            ],
        ];
    }

    /**
     * Mensajes descriptivos de error.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'code.unique'                    => 'El código de cupón ya se encuentra registrado en esta tienda.',
            'code.required'                  => 'El código de cupón es obligatorio.',
            'type.in'                        => 'El tipo de descuento debe ser percentage o fixed_amount.',
            'scope.in'                       => 'El ámbito del cupón debe ser ALL, CATEGORIES o PRODUCTS.',
            'category_ids.required_if'       => 'Debe seleccionar al menos una categoría cuando el ámbito es CATEGORIES.',
            'category_ids.prohibited_unless' => 'No debe suministrar categorías si el ámbito seleccionado no es CATEGORIES.',
            'category_ids.*.exists'          => 'Una o más categorías seleccionadas no existen en el catálogo de esta tienda.',
            'product_ids.required_if'        => 'Debe seleccionar al menos un producto cuando el ámbito es PRODUCTS.',
            'product_ids.prohibited_unless'  => 'No debe suministrar productos si el ámbito seleccionado no es PRODUCTS.',
            'product_ids.*.exists'           => 'Uno o más productos seleccionados no existen en el catálogo de esta tienda.',
            'expires_at.required'            => 'La fecha de expiración es obligatoria.',
        ];
    }
}