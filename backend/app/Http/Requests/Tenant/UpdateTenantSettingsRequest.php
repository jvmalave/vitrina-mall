<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant;

use App\Rules\ValidActiveTaxRate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Validator;

/**
 * Validador de actualización de configuración comercial, fiscal, branding y métodos de pago (US-S3-03 / CU-11).
 * Aplica:
 * - RN-E05-01.1: Exclusivo para roles 'owner' y 'manager'.
 * - Gobernanza de Pagos por Suscripción: Plan Básico (level 1) solo admite Pago Móvil;
 *   Plan Pro (level 2) y Enterprise (level 3) habilitan Stripe, Mercado Pago y PayPal.
 */
class UpdateTenantSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $role = $user?->role ?? $this->attributes->get('jwt_role');

        return in_array($role, ['owner', 'manager'], true);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'tax_id' => ['nullable', 'string', 'max:50'],

            'contact' => ['required', 'array'],
            'contact.email' => ['required', 'email', 'max:150'],
            'contact.whatsapp_phone' => ['required', 'string', 'max:30'],
            'contact.address' => ['nullable', 'string', 'max:255'],

            'branding' => ['required', 'array'],
            'branding.primary_color' => ['required', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'branding.secondary_color' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'branding.logo_url' => ['nullable', 'string', 'max:500'],
            'branding.banner_url' => ['nullable', 'string', 'max:500'],
            'branding.banner_title' => ['nullable', 'string', 'max:120'],
            'branding.banner_subtitle' => ['nullable', 'string', 'max:220'],

            'financial' => ['required', 'array'],
            'financial.currency' => ['required', 'string', 'in:USD'],
            'financial.tax_rate' => ['required', 'numeric', 'min:0', 'max:100', new ValidActiveTaxRate()],
            'financial.prices_include_tax' => ['nullable', 'boolean'],

            'payment_methods' => ['required', 'array'],
            'payment_methods.pago_movil' => ['required', 'array'],
            'payment_methods.pago_movil.enabled' => ['required', 'boolean'],
            'payment_methods.pago_movil.bank_code' => ['required_if:payment_methods.pago_movil.enabled,true', 'nullable', 'string', 'max:10'],
            'payment_methods.pago_movil.bank_name' => ['nullable', 'string', 'max:80'],
            'payment_methods.pago_movil.phone_number' => ['required_if:payment_methods.pago_movil.enabled,true', 'nullable', 'string', 'max:25'],
            'payment_methods.pago_movil.id_number' => ['required_if:payment_methods.pago_movil.enabled,true', 'nullable', 'string', 'max:25'],

            'payment_methods.gateways' => ['nullable', 'array'],
            'payment_methods.gateways.stripe' => ['nullable', 'array'],
            'payment_methods.gateways.stripe.enabled' => ['nullable', 'boolean'],
            'payment_methods.gateways.stripe.public_key' => ['nullable', 'string', 'max:255'],
            'payment_methods.gateways.stripe.secret_key' => ['nullable', 'string', 'max:255'],

            'payment_methods.gateways.mercadopago' => ['nullable', 'array'],
            'payment_methods.gateways.mercadopago.enabled' => ['nullable', 'boolean'],
            'payment_methods.gateways.mercadopago.public_key' => ['nullable', 'string', 'max:255'],
            'payment_methods.gateways.mercadopago.access_token' => ['nullable', 'string', 'max:255'],

            'payment_methods.gateways.paypal' => ['nullable', 'array'],
            'payment_methods.gateways.paypal.enabled' => ['nullable', 'boolean'],
            'payment_methods.gateways.paypal.client_id' => ['nullable', 'string', 'max:255'],
            'payment_methods.gateways.paypal.secret_key' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            $tenantContext = app()->bound('current_tenant') ? app('current_tenant') : null;
            $tenantUuid = $tenantContext?->uuid ?? $this->attributes->get('tenant_uuid');

            if (! $tenantUuid) {
                return;
            }

            $subscription = DB::table('tenancy.tenants as t')
                ->leftJoin('tenancy.subscriptions as s', 's.tenant_id', '=', 't.id')
                ->where('t.uuid', $tenantUuid)
                ->select(['s.plan_level'])
                ->first();

            $planLevel = (int) ($subscription?->plan_level ?? 1);
            $gateways = $this->input('payment_methods.gateways', []);

            $wantsGatewayActivation = false;
            foreach (['stripe', 'mercadopago', 'paypal'] as $gw) {
                if (! empty($gateways[$gw]['enabled'])) {
                    $wantsGatewayActivation = true;
                    break;
                }
            }

            if ($planLevel < 2 && $wantsGatewayActivation) {
                $v->errors()->add(
                    'payment_methods.gateways',
                    'Tu tienda se encuentra en el Plan Básico (Single), el cual opera exclusivamente con Pago Móvil. Actualiza tu suscripción a Plan Pro o Enterprise para habilitar pasarelas de pago automatizadas (Stripe, Mercado Pago, PayPal).'
                );
            }
        });
    }
}
