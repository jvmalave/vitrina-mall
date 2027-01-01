<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Validator;

/**
 * Validación estricta para la actualización del perfil, branding, logística y
 * métodos de pago operativos en Venezuela (Pago Móvil, Efectivo USD, Zelle, Binance Pay y PayPal).
 */
final class UpdateTenantSettingsRequest extends FormRequest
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
            'name'    => ['required', 'string', 'min:2', 'max:120'],
            'tax_id'  => ['nullable', 'string', 'max:32'],

            // Contacto Comercial
            'contact'                => ['required', 'array'],
            'contact.email'          => ['required', 'email', 'max:160'],
            'contact.whatsapp_phone' => ['required', 'string', 'min:8', 'max:25'],
            'contact.address'        => ['nullable', 'string', 'max:500'],

            // Identidad Visual & Marca
            'branding'                 => ['required', 'array'],
            'branding.primary_color'   => ['required', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'branding.secondary_color' => ['required', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'branding.logo_url'        => ['nullable', 'string', 'max:512'],
            'branding.banner_url'      => ['nullable', 'string', 'max:512'],
            'branding.banner_title'    => ['nullable', 'string', 'max:120'],
            'branding.banner_subtitle' => ['nullable', 'string', 'max:255'],

            // Finanzas y Régimen Tributario
            'financial'                          => ['required', 'array'],
            'financial.tax_rate'                 => ['nullable', 'numeric', 'min:0', 'max:100'],
            'financial.prices_include_tax'       => ['nullable', 'boolean'],
            'financial.show_ves_reference'       => ['nullable', 'boolean'],
            'financial.currency_display_mode'    => ['nullable', 'string', 'in:usd_only,dual_bcv,ves_primary'],

            // Métodos de Pago Operativos en Venezuela
            'payment_methods'                          => ['required', 'array'],
            'payment_methods.pago_movil'               => ['required', 'array'],
            'payment_methods.pago_movil.enabled'       => ['required', 'boolean'],
            'payment_methods.pago_movil.bank_code'     => ['required_if:payment_methods.pago_movil.enabled,true', 'nullable', 'string', 'max:10'],
            'payment_methods.pago_movil.bank_name'     => ['nullable', 'string', 'max:80'],
            'payment_methods.pago_movil.phone_number'  => ['required_if:payment_methods.pago_movil.enabled,true', 'nullable', 'string', 'max:25'],
            'payment_methods.pago_movil.id_number'     => ['required_if:payment_methods.pago_movil.enabled,true', 'nullable', 'string', 'max:25'],

            // Efectivo USD (Niveles 0, 1, 2 y 3)
            'payment_methods.cash_usd'                 => ['nullable', 'array'],
            'payment_methods.cash_usd.enabled'         => ['nullable', 'boolean'],
            'payment_methods.cash_usd.instructions'    => ['nullable', 'string', 'max:255'],

            // Zelle (Habilitado desde Nivel 1)
            'payment_methods.zelle'                    => ['nullable', 'array'],
            'payment_methods.zelle.enabled'            => ['nullable', 'boolean'],
            'payment_methods.zelle.email'              => ['nullable', 'email', 'max:160'],
            'payment_methods.zelle.holder_name'        => ['nullable', 'string', 'max:120'],

            // Binance Pay (Habilitado en Nivel 3)
            'payment_methods.binance'                  => ['nullable', 'array'],
            'payment_methods.binance.enabled'          => ['nullable', 'boolean'],
            'payment_methods.binance.pay_id'           => ['nullable', 'string', 'max:120'],
            'payment_methods.binance.email'            => ['nullable', 'email', 'max:160'],

            // Pasarelas Digitales (retrocompatibles)
            'payment_methods.gateways'                          => ['nullable', 'array'],
            'payment_methods.gateways.stripe'                   => ['nullable', 'array'],
            'payment_methods.gateways.stripe.enabled'           => ['nullable', 'boolean'],
            'payment_methods.gateways.stripe.public_key'        => ['nullable', 'string', 'max:255'],
            'payment_methods.gateways.stripe.secret_key'        => ['nullable', 'string', 'max:255'],
            'payment_methods.gateways.mercadopago'              => ['nullable', 'array'],
            'payment_methods.gateways.mercadopago.enabled'      => ['nullable', 'boolean'],
            'payment_methods.gateways.mercadopago.public_key'   => ['nullable', 'string', 'max:255'],
            'payment_methods.gateways.mercadopago.access_token' => ['nullable', 'string', 'max:255'],
            'payment_methods.gateways.paypal'                   => ['nullable', 'array'],
            'payment_methods.gateways.paypal.enabled'           => ['nullable', 'boolean'],
            'payment_methods.gateways.paypal.client_id'         => ['nullable', 'string', 'max:255'],
            'payment_methods.gateways.paypal.secret_key'        => ['nullable', 'string', 'max:255'],

            // Configuración de Crédito / Fiado Comunitario
            'credit'                         => ['sometimes', 'array'],
            'credit.enabled'                 => ['sometimes', 'boolean'],
            'credit.allow_pos'               => ['sometimes', 'boolean'],
            'credit.allow_online'            => ['sometimes', 'boolean'],
            'credit.online_mode'             => ['sometimes', 'string', 'in:trusted_only,open_request'],
            'credit.default_initial_percent' => ['sometimes', 'integer', 'min:0', 'max:90'],
            'credit.max_installments'        => ['sometimes', 'integer', 'min:1', 'max:12'],
            'credit.auto_block_high_risk'    => ['sometimes', 'boolean'],

            // Configuración de Comunicaciones (Preguntas Públicas, Mensajería Privada y Asistente IA)
            'communications'                           => ['sometimes', 'array'],
            'communications.public_qa_enabled'         => ['sometimes', 'boolean'],
            'communications.private_messaging_enabled' => ['sometimes', 'boolean'],
            'communications.ai_assistant_enabled'      => ['sometimes', 'boolean'],

            // Logística y Despacho (opcionales para retrocompatibilidad con clientes API existentes)
            'logistics'                             => ['nullable', 'array'],
            'logistics.pickup_enabled'              => ['nullable', 'boolean'],
            'logistics.pickup_instructions'         => ['nullable', 'string', 'max:500'],
            'logistics.delivery_enabled'            => ['nullable', 'boolean'],
            'logistics.delivery_fee_usd'            => ['nullable', 'numeric', 'min:0', 'max:9999.99'],
            'logistics.free_delivery_threshold_usd' => ['nullable', 'numeric', 'min:0', 'max:99999.99'],
            'logistics.delivery_zones'              => ['nullable', 'string', 'max:500'],

            // Operación y Notificaciones (opcionales para retrocompatibilidad)
            'operations'                         => ['nullable', 'array'],
            'operations.is_open'                 => ['nullable', 'boolean'],
            'operations.closed_message'          => ['nullable', 'string', 'max:255'],
            'operations.business_hours'          => ['nullable', 'string', 'max:160'],
            'operations.whatsapp_order_alerts'   => ['nullable', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            $tenantUuid = (string) ($this->attributes->get('tenant_uuid') ?? '');
            if ($tenantUuid === '' && app()->bound('tenant.uuid')) {
                $tenantUuid = (string) app('tenant.uuid');
            }
            if ($tenantUuid === '' && app()->bound('current_tenant')) {
                $ct = app('current_tenant');
                $tenantUuid = is_object($ct) ? (string) ($ct->uuid ?? '') : (string) ($ct['uuid'] ?? '');
            }
            if ($tenantUuid === '') {
                return;
            }

            $subscription = DB::table('tenancy.tenants as t')
                ->leftJoin('tenancy.subscriptions as s', 's.tenant_id', '=', 't.id')
                ->where('t.uuid', $tenantUuid)
                ->select(['s.plan_level'])
                ->first();

            $planLevel = (int) ($subscription?->plan_level ?? 1);
            $zelleEnabled = (bool) $this->input('payment_methods.zelle.enabled', false);
            $binanceEnabled = (bool) $this->input('payment_methods.binance.enabled', false);
            $gateways = $this->input('payment_methods.gateways', []);

            if ($planLevel < 1 && $zelleEnabled) {
                $v->errors()->add(
                    'payment_methods.zelle',
                    'Zelle está disponible a partir del Plan Emprendedor (Nivel 1). El Plan Demo opera con Pago Móvil manual y Efectivo USD.'
                );
            }

            if ($planLevel < 3 && $binanceEnabled) {
                $v->errors()->add(
                    'payment_methods.binance',
                    'Binance Pay está disponible en el Plan Consolidado (Nivel 3).'
                );
            }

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
                    'Tu tienda se encuentra en un plan básico. Actualiza tu suscripción a Plan Crecimiento o Plan Consolidado para habilitar pasarelas de pago externas.'
                );
            }
        });
    }
}
