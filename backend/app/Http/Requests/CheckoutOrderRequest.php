<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CheckoutOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];

        if ($this->has('payment_tier')) {
            $merge['payment_tier'] = strtolower(trim((string) $this->input('payment_tier')));
        } else {
            $merge['payment_tier'] = 'single';
        }

        if ($this->has('payment_method')) {
            $merge['payment_method'] = strtolower(trim((string) $this->input('payment_method')));
        }

        if ($this->has('coupon_code') && is_string($this->input('coupon_code'))) {
            $merge['coupon_code'] = strtoupper(trim($this->input('coupon_code')));
        }

        if (!empty($merge)) {
            $this->merge($merge);
        }
    }

    public function rules(): array
    {
        $method = $this->input('payment_method');
        $isPagoMovil = $method === 'pago_movil' || (empty($method) && $this->input('payment_tier') === 'single');
        $isManualAlt = in_array($method, ['zelle', 'binance'], true);
        $isCredit = $method === 'credit';

        return [
            // Modalidad y método de pago
            'payment_tier'   => ['required', 'string', Rule::in(['pro', 'single'])],
            'payment_method' => ['required', 'string', Rule::in(['stripe', 'mercadopago', 'paypal', 'pago_movil', 'cash_usd', 'zelle', 'binance', 'credit'])],

            // Datos del comprador
            'customer_name'  => ['required', 'string', 'min:3', 'max:150'],
            'customer_email' => ['required', 'email', 'max:150'],
            'customer_phone' => ['required', 'string', 'min:7', 'max:30'],

            // Direcciones
            'shipping_address' => ['nullable', 'array'],
            'billing_address'  => ['nullable', 'array'],

            // Cupón opcional
            'coupon_code' => ['nullable', 'string', 'max:50'],

            // Carrito: requerido si no se envía el header X-Cart-Session
            'cart_items' => [
                Rule::requiredIf(fn () => empty($this->header('X-Cart-Session'))),
                'array',
                'min:1',
            ],
            'cart_items.*.variant_id' => [
                Rule::requiredIf(fn () => empty($this->header('X-Cart-Session'))),
                'integer',
                Rule::exists('product_variants', 'id'),
            ],
            'cart_items.*.quantity' => [
                Rule::requiredIf(fn () => empty($this->header('X-Cart-Session'))),
                'integer',
                'min:1',
            ],

            // Reglas condicionales para Pago Móvil (en modalidad Single o cuando el comprador en Plan Crecimiento o Consolidado elige Pago Móvil)
            'pago_movil'               => [Rule::requiredIf($isPagoMovil), 'nullable', 'array'],
            'pago_movil.bank_code'     => [Rule::requiredIf($isPagoMovil), 'string', 'max:10'],
            'pago_movil.id_number'     => [Rule::requiredIf($isPagoMovil), 'string', 'max:20', 'regex:/^[VEJPGvejpg][0-9\-]+$/'],
            'pago_movil.phone_number'  => [Rule::requiredIf($isPagoMovil), 'string', 'min:10', 'max:25'],
            'pago_movil.reference'     => [Rule::requiredIf($isPagoMovil), 'string', 'min:4', 'max:50'],
            'pago_movil.amount'        => [Rule::requiredIf($isPagoMovil), 'numeric', 'min:0.01'],
            'pago_movil.currency'      => ['nullable', 'string', Rule::in(['VES', 'USD'])],
            'pago_movil.payment_date'  => [Rule::requiredIf($isPagoMovil), 'date', 'before_or_equal:today'],
            'pago_movil.receipt_image' => [Rule::requiredIf($isPagoMovil), 'file', 'image', 'mimes:jpeg,png,webp', 'max:5120'],

            // Reglas condicionales para Zelle / Binance
            'manual_payment'                  => [Rule::requiredIf($isManualAlt), 'nullable', 'array'],
            'manual_payment.reference'        => [Rule::requiredIf($isManualAlt), 'string', 'min:4', 'max:80'],
            'manual_payment.payer_identifier' => ['nullable', 'string', 'max:120'],
            'manual_payment.receipt_image'    => [Rule::requiredIf($isManualAlt), 'file', 'image', 'mimes:jpeg,png,webp', 'max:5120'],

            // Reglas condicionales para Crédito / Fiado Comunitario
            'credit_request'                    => [Rule::requiredIf($isCredit), 'nullable', 'array'],
            'credit_request.id_number'          => [Rule::requiredIf($isCredit), 'string', 'min:5', 'max:25'],
            'credit_request.initial_percent'    => ['nullable', 'integer', 'min:0', 'max:90'],
            'credit_request.installments_count' => ['nullable', 'integer', 'min:1', 'max:12'],
            'credit_request.notes'              => ['nullable', 'string', 'max:300'],
        ];
    }

    public function messages(): array
    {
        return [
            'payment_tier.in'                      => 'La modalidad debe ser pro o single.',
            'payment_method.in'                    => 'El método de pago seleccionado no es compatible.',
            'customer_name.required'               => 'El nombre del cliente es obligatorio.',
            'customer_email.required'              => 'El correo electrónico es obligatorio.',
            'customer_phone.required'              => 'El teléfono de contacto es obligatorio.',
            'cart_items.required'                  => 'Debe suministrar los artículos del pedido.',
            'pago_movil.required'                  => 'Debe suministrar los datos del Pago Móvil.',
            'pago_movil.required_if'               => 'Debe suministrar los datos del Pago Móvil para la modalidad Single.',
            'pago_movil.bank_code.required'        => 'El banco emisor es obligatorio.',
            'pago_movil.bank_code.required_if'     => 'El banco emisor es obligatorio.',
            'pago_movil.id_number.required'        => 'La cédula o RIF del pagador es requerida.',
            'pago_movil.id_number.required_if'     => 'La cédula o RIF del pagador es requerida.',
            'pago_movil.id_number.regex'           => 'El formato de cédula debe comenzar con V, E, J, P o G seguido de números.',
            'pago_movil.phone_number.required'     => 'El teléfono emisor del pago móvil es obligatorio.',
            'pago_movil.phone_number.required_if'  => 'El teléfono emisor del pago móvil es obligatorio.',
            'pago_movil.reference.required'        => 'El número de referencia bancaria es obligatorio.',
            'pago_movil.reference.required_if'     => 'El número de referencia bancaria es obligatorio.',
            'pago_movil.amount.required'           => 'El monto reportado es obligatorio.',
            'pago_movil.amount.required_if'        => 'El monto reportado es obligatorio.',
            'pago_movil.payment_date.required'     => 'La fecha de realización del pago es obligatoria.',
            'pago_movil.payment_date.required_if'  => 'La fecha de realización del pago es obligatoria.',
            'pago_movil.receipt_image.required'    => 'El capture del comprobante bancario es obligatorio.',
            'pago_movil.receipt_image.required_if' => 'El capture del comprobante bancario es obligatorio.',
            'pago_movil.receipt_image.mimes'       => 'El comprobante debe ser un archivo de imagen en formato JPEG, PNG o WebP.',
            'pago_movil.receipt_image.max'         => 'El comprobante no debe superar los 5 MB de tamaño.',
        ];
    }
}
