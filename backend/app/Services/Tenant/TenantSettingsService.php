<?php

declare(strict_types=1);

namespace App\Services\Tenant;

use App\Services\Audit\ForensicAuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/**
 * Servicio de configuración comercial, fiscal, branding y métodos de pago del inquilino.
 * Gobernado por tenancy.subscriptions / tenancy.plans (incluyendo features JSONB), Redis y Auditoría WORM.
 */
class TenantSettingsService
{
    private const CACHE_TTL_SECONDS = 3600;

    public function __construct(
        private readonly ForensicAuditService $auditService,
        private readonly BcvExchangeRateService $bcvExchangeRateService
    ) {}

    /**
     * Consulta la configuración pública, identidad, branding, tasa BCV y métodos de pago activos para Storefront y Navbar.
     *
     * @param string $tenantUuid
     * @return array<string, mixed>|null
     */
    public function getPublicSettingsByUuid(string $tenantUuid): ?array
    {
        $row = $this->fetchTenantWithPlan($tenantUuid);
        if (! $row) {
            return null;
        }

        $normalized = $this->normalizeSettingsStructure($row);
        $allowsPaypal = (bool) ($normalized['plan']['features']['store_payment_methods']['paypal'] ?? false);

        return [
            'tenant_uuid'     => $row->uuid,
            'name'            => $row->name,
            'slug'            => $row->slug,
            'tax_id'          => $row->tax_id ?? '',
            'community_name'  => $row->community_name ?? 'Comunidad General',
            'community_slug'  => $row->community_slug ?? 'general',
            'plan'            => $normalized['plan'],
            'contact'         => $normalized['contact'],
            'branding'        => $normalized['branding'],
            'financial'       => $normalized['financial'],
            'payment_methods' => [
                'tier'       => $normalized['plan']['payment_tier'],
                'pago_movil' => $normalized['payment_methods']['pago_movil'],
                'cash_usd'   => $normalized['payment_methods']['cash_usd'],
                'zelle'      => $normalized['payment_methods']['zelle'],
                'binance'    => $normalized['payment_methods']['binance'],
                'gateways'   => [
                    'stripe'      => ['enabled' => false],
                    'mercadopago' => ['enabled' => false],
                    'paypal'      => ['enabled' => $allowsPaypal && $normalized['payment_methods']['gateways']['paypal']['enabled']],
                ],
            ],
            'credit'          => $normalized['credit'],
            'communications'  => $normalized['communications'],
        ];
    }

    /**
     * Consulta la configuración completa para el Backoffice Administrativo (tenant-admin).
     *
     * @param string $tenantUuid
     * @return array<string, mixed>|null
     */
    public function getAdminSettingsByUuid(string $tenantUuid): ?array
    {
        $row = $this->fetchTenantWithPlan($tenantUuid);
        if (! $row) {
            return null;
        }

        return $this->normalizeSettingsStructure($row);
    }

    /**
     * Actualiza de forma atómica la configuración del inquilino, registra auditoría forense WORM
     * e invalida/refresca las claves de resolución en Redis.
     *
     * @param string $tenantUuid
     * @param array<string, mixed> $validated
     * @param string|null $userId
     * @return array<string, mixed>
     */
    public function updateAdminSettings(string $tenantUuid, array $validated, ?string $userId = null): array
    {
        $row = $this->fetchTenantWithPlan($tenantUuid);
        if (! $row) {
            throw new \RuntimeException('Inquilino no encontrado en el esquema central.');
        }

        $beforeNormalized = $this->normalizeSettingsStructure($row);
        $storePmCaps = $beforeNormalized['plan']['features']['store_payment_methods'] ?? [];

        $allowsAssistedPm = (bool) ($storePmCaps['pago_movil_assisted'] ?? false);
        $allowsCashUsd    = (bool) ($storePmCaps['cash_usd'] ?? true);
        $allowsZelle      = (bool) ($storePmCaps['zelle'] ?? false);
        $allowsBinance    = (bool) ($storePmCaps['binance'] ?? false);
        $allowsPaypal     = (bool) ($storePmCaps['paypal'] ?? false);
        $allowsCredit     = (bool) ($beforeNormalized['plan']['features']['customer_credit']['enabled'] ?? ((int) ($row->plan_level ?? 1) >= 2));

        $commCaps               = $beforeNormalized['plan']['features']['communications'] ?? [];
        $updatePlanLevel        = (int) ($row->plan_level ?? 1);
        $allowsPublicQa         = (bool) ($commCaps['public_qa'] ?? true);
        $allowsPrivateMessaging = (bool) ($commCaps['private_messaging'] ?? ($updatePlanLevel >= 2));
        $allowsAiAssistant      = (bool) ($commCaps['ai_assistant'] ?? ($updatePlanLevel >= 3));

        $existingSettings = json_decode($row->settings ?? '{}', true) ?: [];

        $primaryColor = strtoupper(trim((string) ($validated['branding']['primary_color'] ?? '#0F172A')));
        $secondaryColor = strtoupper(trim((string) ($validated['branding']['secondary_color'] ?? '#3B82F6')));
        $existingBranding = $existingSettings['branding'] ?? [];
        $logoUrl = array_key_exists('logo_url', $validated['branding'])
            ? $validated['branding']['logo_url']
            : ($existingBranding['logo_url'] ?? null);
        $bannerUrl = array_key_exists('banner_url', $validated['branding'])
            ? $validated['branding']['banner_url']
            : ($existingBranding['banner_url'] ?? null);
        $bannerTitle = array_key_exists('banner_title', $validated['branding'])
            ? trim((string) ($validated['branding']['banner_title'] ?? ''))
            : (string) ($existingBranding['banner_title'] ?? '');
        $bannerSubtitle = array_key_exists('banner_subtitle', $validated['branding'])
            ? trim((string) ($validated['branding']['banner_subtitle'] ?? ''))
            : (string) ($existingBranding['banner_subtitle'] ?? '');

        $taxRateRaw = (string) ($validated['financial']['tax_rate'] ?? ($existingSettings['financial']['tax_rate'] ?? '16.00'));
        $taxRateFormatted = bcadd(str_replace(',', '.', trim($taxRateRaw)), '0', 2);
        $pricesIncludeTax = array_key_exists('prices_include_tax', $validated['financial'])
            ? (bool) $validated['financial']['prices_include_tax']
            : (bool) ($existingSettings['financial']['prices_include_tax'] ?? true);
        $showVesReference = array_key_exists('show_ves_reference', $validated['financial'])
            ? (bool) $validated['financial']['show_ves_reference']
            : (bool) ($existingSettings['financial']['show_ves_reference'] ?? true);
        $currencyDisplayMode = (string) ($validated['financial']['currency_display_mode']
            ?? ($existingSettings['financial']['currency_display_mode'] ?? 'dual_bcv'));

        $pagoMovil = [
            'enabled'               => (bool) ($validated['payment_methods']['pago_movil']['enabled'] ?? true),
            'assisted_verification' => $allowsAssistedPm,
            'bank_code'             => trim((string) ($validated['payment_methods']['pago_movil']['bank_code'] ?? '0102')),
            'bank_name'             => trim((string) ($validated['payment_methods']['pago_movil']['bank_name'] ?? 'Banco de Venezuela')),
            'phone_number'          => trim((string) ($validated['payment_methods']['pago_movil']['phone_number'] ?? '')),
            'id_number'             => strtoupper(trim((string) ($validated['payment_methods']['pago_movil']['id_number'] ?? ''))),
        ];

        $incomingCash = $validated['payment_methods']['cash_usd'] ?? $beforeNormalized['payment_methods']['cash_usd'];
        $cashUsd = [
            'enabled'      => $allowsCashUsd ? (bool) ($incomingCash['enabled'] ?? true) : false,
            'instructions' => trim((string) ($incomingCash['instructions'] ?? $beforeNormalized['payment_methods']['cash_usd']['instructions'])),
        ];

        $incomingZelle = $validated['payment_methods']['zelle'] ?? $beforeNormalized['payment_methods']['zelle'];
        $zelle = [
            'enabled'     => $allowsZelle ? (bool) ($incomingZelle['enabled'] ?? false) : false,
            'email'       => $allowsZelle ? strtolower(trim((string) ($incomingZelle['email'] ?? $beforeNormalized['payment_methods']['zelle']['email']))) : '',
            'holder_name' => $allowsZelle ? trim((string) ($incomingZelle['holder_name'] ?? $beforeNormalized['payment_methods']['zelle']['holder_name'])) : '',
        ];

        $incomingBinance = $validated['payment_methods']['binance'] ?? $beforeNormalized['payment_methods']['binance'];
        $binance = [
            'enabled' => $allowsBinance ? (bool) ($incomingBinance['enabled'] ?? false) : false,
            'pay_id'  => $allowsBinance ? trim((string) ($incomingBinance['pay_id'] ?? $beforeNormalized['payment_methods']['binance']['pay_id'])) : '',
            'email'   => $allowsBinance ? strtolower(trim((string) ($incomingBinance['email'] ?? $beforeNormalized['payment_methods']['binance']['email']))) : '',
        ];

        $incomingGateways = $validated['payment_methods']['gateways'] ?? [];
        $currentGateways = $beforeNormalized['payment_methods']['gateways'];

        $incomingCredit = $validated['credit'] ?? $beforeNormalized['credit'];
        $credit = [
            'enabled'                 => $allowsCredit ? (bool) ($incomingCredit['enabled'] ?? false) : false,
            'allow_pos'               => $allowsCredit ? (bool) ($incomingCredit['allow_pos'] ?? true) : false,
            'allow_online'            => $allowsCredit ? (bool) ($incomingCredit['allow_online'] ?? false) : false,
            'online_mode'             => in_array(($incomingCredit['online_mode'] ?? 'trusted_only'), ['trusted_only', 'open_request'], true)
                ? (string) ($incomingCredit['online_mode'] ?? 'trusted_only')
                : 'trusted_only',
            'default_initial_percent' => max(0, min(90, (int) ($incomingCredit['default_initial_percent'] ?? 30))),
            'max_installments'        => max(1, min(12, (int) ($incomingCredit['max_installments'] ?? 4))),
            'auto_block_high_risk'    => (bool) ($incomingCredit['auto_block_high_risk'] ?? true),
        ];

        $incomingComm = $validated['communications'] ?? $beforeNormalized['communications'];
        $communications = [
            'public_qa_enabled'         => $allowsPublicQa ? (bool) ($incomingComm['public_qa_enabled'] ?? true) : false,
            'private_messaging_enabled' => $allowsPrivateMessaging ? (bool) ($incomingComm['private_messaging_enabled'] ?? true) : false,
            'ai_assistant_enabled'      => $allowsAiAssistant ? (bool) ($incomingComm['ai_assistant_enabled'] ?? true) : false,
        ];

        $allowsLegacyGw = (int) ($row->plan_level ?? 1) >= 2;
        $gateways = [
            'stripe' => [
                'enabled'    => $allowsLegacyGw ? (bool) ($incomingGateways['stripe']['enabled'] ?? false) : false,
                'public_key' => $allowsLegacyGw ? trim((string) ($incomingGateways['stripe']['public_key'] ?? $currentGateways['stripe']['public_key'])) : '',
                'secret_key' => $allowsLegacyGw ? trim((string) ($incomingGateways['stripe']['secret_key'] ?? $currentGateways['stripe']['secret_key'])) : '',
            ],
            'mercadopago' => [
                'enabled'      => $allowsLegacyGw ? (bool) ($incomingGateways['mercadopago']['enabled'] ?? false) : false,
                'public_key'   => $allowsLegacyGw ? trim((string) ($incomingGateways['mercadopago']['public_key'] ?? $currentGateways['mercadopago']['public_key'])) : '',
                'access_token' => $allowsLegacyGw ? trim((string) ($incomingGateways['mercadopago']['access_token'] ?? $currentGateways['mercadopago']['access_token'])) : '',
            ],
            'paypal' => [
                'enabled'    => $allowsPaypal ? (bool) ($incomingGateways['paypal']['enabled'] ?? false) : false,
                'client_id'  => $allowsPaypal ? trim((string) ($incomingGateways['paypal']['client_id'] ?? $currentGateways['paypal']['client_id'])) : '',
                'secret_key' => $allowsPaypal ? trim((string) ($incomingGateways['paypal']['secret_key'] ?? $currentGateways['paypal']['secret_key'])) : '',
            ],
        ];

        $newSettingsPayload = array_merge($existingSettings, [
            'contact' => [
                'email'          => trim((string) $validated['contact']['email']),
                'whatsapp_phone' => trim((string) $validated['contact']['whatsapp_phone']),
                'address'        => isset($validated['contact']['address']) ? trim((string) $validated['contact']['address']) : '',
            ],
            'branding' => [
                'primary_color'   => $primaryColor,
                'secondary_color' => $secondaryColor,
                'logo_url'        => $logoUrl,
                'banner_url'      => $bannerUrl,
                'banner_title'    => $bannerTitle,
                'banner_subtitle' => $bannerSubtitle,
            ],
            'theme' => [
                'primary_color' => $primaryColor,
            ],
            'financial' => [
                'currency'              => 'USD',
                'tax_rate'              => $taxRateFormatted,
                'prices_include_tax'    => $pricesIncludeTax,
                'show_ves_reference'    => $showVesReference,
                'currency_display_mode' => $currencyDisplayMode,
            ],
            'payment_methods' => [
                'pago_movil' => $pagoMovil,
                'cash_usd'   => $cashUsd,
                'zelle'      => $zelle,
                'binance'    => $binance,
                'gateways'   => $gateways,
            ],
            'credit'          => $credit,
            'communications'  => $communications,
        ]);

        $newName = trim((string) $validated['name']);
        $newTaxId = isset($validated['tax_id']) && trim((string) $validated['tax_id']) !== ''
            ? strtoupper(trim((string) $validated['tax_id']))
            : null;

        DB::transaction(function () use ($row, $tenantUuid, $newName, $newTaxId, $newSettingsPayload, $beforeNormalized, $userId): void {
            DB::table('tenancy.tenants')
                ->where('uuid', $tenantUuid)
                ->update([
                    'name'       => $newName,
                    'tax_id'     => $newTaxId,
                    'settings'   => json_encode($newSettingsPayload, JSON_UNESCAPED_UNICODE),
                    'updated_at' => now('UTC'),
                ]);

            $this->auditService->recordEvent(
                action: 'TENANT_SETTINGS_UPDATED',
                entityType: 'Tenancy\Tenant',
                entityId: $tenantUuid,
                beforeState: [
                    'name'      => $row->name,
                    'tax_id'    => $row->tax_id,
                    'financial' => [
                        'currency' => $beforeNormalized['financial']['currency'],
                        'tax_rate' => $beforeNormalized['financial']['tax_rate'],
                    ],
                    'branding'  => $beforeNormalized['branding'],
                ],
                afterState: [
                    'name'      => $newName,
                    'tax_id'    => $newTaxId,
                    'financial' => $newSettingsPayload['financial'],
                    'branding'  => $newSettingsPayload['branding'],
                ],
                tenantId: $tenantUuid,
                userId: $userId,
            );
        });

        $this->refreshTenantDomainCache((int) $row->id, $tenantUuid, $newName, (string) $row->slug, (int) $row->community_id, (string) ($row->community_slug ?? 'general'), (string) $row->status);

        $updatedRow = $this->fetchTenantWithPlan($tenantUuid);

        return $this->normalizeSettingsStructure($updatedRow);
    }

    /**
     * Actualiza atómicamente la URL del logotipo o banner hero en tenancy.tenants.settings,
     * registra auditoría forense WORM e invalida la caché de dominio en Redis.
     *
     * @return array<string, mixed>
     */
    public function updateBrandingMediaUrl(
        string $tenantUuid,
        string $type,
        string $publicUrl,
        ?string $userId = null
    ): array {
        $row = $this->fetchTenantWithPlan($tenantUuid);
        if (! $row) {
            throw new \RuntimeException('Inquilino no encontrado en el esquema central.');
        }

        $settings = json_decode($row->settings ?? '{}', true) ?: [];
        $branding = $settings['branding'] ?? [];
        $field = $type === 'logo' ? 'logo_url' : 'banner_url';
        $beforeUrl = $branding[$field] ?? null;

        $branding[$field] = $publicUrl;
        $settings['branding'] = $branding;

        DB::transaction(function () use ($tenantUuid, $settings, $field, $beforeUrl, $publicUrl, $userId): void {
            DB::table('tenancy.tenants')
                ->where('uuid', $tenantUuid)
                ->update([
                    'settings'   => json_encode($settings, JSON_UNESCAPED_UNICODE),
                    'updated_at' => now('UTC'),
                ]);

            $this->auditService->recordEvent(
                action: 'TENANT_BRANDING_MEDIA_UPDATED',
                entityType: 'Tenancy\\Tenant',
                entityId: $tenantUuid,
                beforeState: [$field => $beforeUrl],
                afterState: [$field => $publicUrl],
                tenantId: $tenantUuid,
                userId: $userId,
            );
        });

        $this->refreshTenantDomainCache(
            (int) $row->id,
            $tenantUuid,
            (string) $row->name,
            (string) $row->slug,
            (int) $row->community_id,
            (string) ($row->community_slug ?? 'general'),
            (string) $row->status
        );

        $updatedRow = $this->fetchTenantWithPlan($tenantUuid);
        return $this->normalizeSettingsStructure($updatedRow);
    }

    private function fetchTenantWithPlan(string $tenantUuid): ?object
    {
        return DB::table('tenancy.tenants as t')
            ->leftJoin('tenancy.communities as c', 'c.id', '=', 't.community_id')
            ->leftJoin('tenancy.subscriptions as s', 's.tenant_id', '=', 't.id')
            ->leftJoin('tenancy.plans as p', 'p.level', '=', 's.plan_level')
            ->select([
                't.id',
                't.uuid',
                't.community_id',
                't.name',
                't.slug',
                't.tax_id',
                't.status',
                't.settings',
                'c.name as community_name',
                'c.slug as community_slug',
                's.plan_level',
                's.status as subscription_status',
                'p.name as plan_name',
                'p.slug as plan_slug',
                'p.max_products',
                'p.commission_rate',
                'p.has_academy_access',
                'p.ai_monthly_credits',
                'p.features as plan_features',
            ])
            ->where('t.uuid', $tenantUuid)
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeSettingsStructure(object $row): array
    {
        $settings = json_decode($row->settings ?? '{}', true) ?: [];
        $branding = $settings['branding'] ?? [];
        $theme = $settings['theme'] ?? [];
        $contact = $settings['contact'] ?? [];
        $financial = $settings['financial'] ?? [];
        $paymentMethods = $settings['payment_methods'] ?? [];
        $pagoMovil = $paymentMethods['pago_movil'] ?? [];
        $cashUsd = $paymentMethods['cash_usd'] ?? [];
        $zelle = $paymentMethods['zelle'] ?? [];
        $binance = $paymentMethods['binance'] ?? [];
        $gateways = $paymentMethods['gateways'] ?? [];
        $credit = $settings['credit'] ?? [];
        $communications = $settings['communications'] ?? [];

        $planLevel = (int) ($row->plan_level ?? 1);
        $features = is_string($row->plan_features ?? null)
            ? (json_decode($row->plan_features, true) ?: [])
            : (is_array($row->plan_features ?? null) ? $row->plan_features : []);

        if (empty($features)) {
            $features = $this->defaultFeaturesForLevel($planLevel);
        }

        $storePmCaps = $features['store_payment_methods'] ?? [];
        $allowsAssistedPm = (bool) ($storePmCaps['pago_movil_assisted'] ?? ($planLevel >= 2));
        $allowsCashUsd    = (bool) ($storePmCaps['cash_usd'] ?? true);
        $allowsZelle      = (bool) ($storePmCaps['zelle'] ?? ($planLevel >= 1));
        $allowsBinance    = (bool) ($storePmCaps['binance'] ?? ($planLevel >= 3));
        $allowsPaypal     = (bool) ($storePmCaps['paypal'] ?? ($planLevel >= 3));
        $allowsGateways   = $planLevel >= 2;
        $allowsCredit     = (bool) ($features['customer_credit']['enabled'] ?? ($planLevel >= 2));

        // Doble compuerta de comunicaciones: techo del plan SaaS + interruptores del comerciante
        $commCaps               = $features['communications'] ?? [];
        $allowsPublicQa         = (bool) ($commCaps['public_qa'] ?? true);
        $allowsPrivateMessaging = (bool) ($commCaps['private_messaging'] ?? ($planLevel >= 2));
        $allowsQuickReplies     = (bool) ($commCaps['quick_replies'] ?? ($planLevel >= 2));
        $allowsAiAssistant      = (bool) ($commCaps['ai_assistant'] ?? ($planLevel >= 3));

        $publicQaEnabled         = $allowsPublicQa
            ? (array_key_exists('public_qa_enabled', $communications) ? (bool) $communications['public_qa_enabled'] : true)
            : false;
        $privateMessagingEnabled = $allowsPrivateMessaging
            ? (array_key_exists('private_messaging_enabled', $communications) ? (bool) $communications['private_messaging_enabled'] : true)
            : false;
        $aiAssistantEnabled      = $allowsAiAssistant
            ? (array_key_exists('ai_assistant_enabled', $communications) ? (bool) $communications['ai_assistant_enabled'] : true)
            : false;

        $defaultPlanNames = [
            0 => 'Plan Demo',
            1 => 'Plan Emprendedor',
            2 => 'Plan Crecimiento',
            3 => 'Plan Consolidado',
        ];
        $defaultPlanSlugs = [
            0 => 'demo',
            1 => 'emprendedor',
            2 => 'crecimiento',
            3 => 'consolidado',
        ];
        $defaultMaxProducts = [0 => 15, 1 => 40, 2 => 200, 3 => 800];
        $defaultAiCredits = [0 => 20, 1 => 50, 2 => 200, 3 => 500];

        $primaryColor = $branding['primary_color'] ?? ($theme['primary_color'] ?? '#0F172A');
        $secondaryColor = $branding['secondary_color'] ?? '#3B82F6';

        $bcvRate = $this->bcvExchangeRateService->getCurrentRate();

        return [
            'tenant_uuid'    => (string) $row->uuid,
            'name'           => (string) $row->name,
            'slug'           => (string) $row->slug,
            'tax_id'         => (string) ($row->tax_id ?? ''),
            'status'         => (string) $row->status,
            'community_name' => (string) ($row->community_name ?? 'Comunidad General'),
            'community_slug' => (string) ($row->community_slug ?? 'general'),
            'plan'           => [
                'level'                   => $planLevel,
                'name'                    => (string) ($row->plan_name ?? ($defaultPlanNames[$planLevel] ?? 'Plan Emprendedor')),
                'slug'                    => (string) ($row->plan_slug ?? ($defaultPlanSlugs[$planLevel] ?? 'emprendedor')),
                'subscription_status'     => (string) ($row->subscription_status ?? 'active'),
                'max_products'            => (int) ($row->max_products ?? ($defaultMaxProducts[$planLevel] ?? 40)),
                'commission_rate'         => bcadd((string) ($row->commission_rate ?? '0.00'), '0', 2),
                'has_academy_access'      => (bool) ($row->has_academy_access ?? true),
                'ai_monthly_credits'      => (int) ($row->ai_monthly_credits ?? ($defaultAiCredits[$planLevel] ?? 50)),
                'allows_payment_gateways' => $allowsGateways,
                'payment_tier'            => $planLevel >= 2 ? 'pro' : 'single',
                'features'                => $features,
            ],
            'contact' => [
                'email'          => (string) ($contact['email'] ?? "admin@{$row->slug}.mall.local"),
                'whatsapp_phone' => (string) ($contact['whatsapp_phone'] ?? '+584122722086'),
                'address'        => (string) ($contact['address'] ?? ''),
            ],
            'branding' => [
                'primary_color'   => (string) $primaryColor,
                'secondary_color' => (string) $secondaryColor,
                'logo_url'        => $branding['logo_url'] ?? null,
                'banner_url'      => $branding['banner_url'] ?? null,
                'banner_title'    => (string) ($branding['banner_title'] ?? ''),
                'banner_subtitle' => (string) ($branding['banner_subtitle'] ?? ''),
            ],
            'financial' => [
                'currency'              => (string) ($financial['currency'] ?? 'USD'),
                'tax_rate'              => bcadd((string) ($financial['tax_rate'] ?? '16.00'), '0', 2),
                'prices_include_tax'    => array_key_exists('prices_include_tax', $financial) ? (bool) $financial['prices_include_tax'] : true,
                'show_ves_reference'    => array_key_exists('show_ves_reference', $financial) ? (bool) $financial['show_ves_reference'] : true,
                'currency_display_mode' => (string) ($financial['currency_display_mode'] ?? 'dual_bcv'),
                'exchange_rate'         => $bcvRate,
                'available_tax_rates'   => app(\App\Services\SaaS\TaxGovernanceService::class)->getActiveRates(),
            ],
            'payment_methods' => [
                'pago_movil' => [
                    'enabled'               => (bool) ($pagoMovil['enabled'] ?? true),
                    'assisted_verification' => $allowsAssistedPm,
                    'bank_code'             => (string) ($pagoMovil['bank_code'] ?? '0102'),
                    'bank_name'             => (string) ($pagoMovil['bank_name'] ?? 'Banco de Venezuela'),
                    'phone_number'          => (string) ($pagoMovil['phone_number'] ?? ($contact['whatsapp_phone'] ?? '+584122722086')),
                    'id_number'             => (string) ($pagoMovil['id_number'] ?? ($row->tax_id ?: 'J-00000000-0')),
                ],
                'cash_usd' => [
                    'enabled'      => $allowsCashUsd ? (bool) ($cashUsd['enabled'] ?? true) : false,
                    'instructions' => (string) ($cashUsd['instructions'] ?? 'Pago contra entrega en efectivo (billetes USD en buen estado).'),
                ],
                'zelle' => [
                    'enabled'     => $allowsZelle ? (bool) ($zelle['enabled'] ?? false) : false,
                    'email'       => (string) ($zelle['email'] ?? ''),
                    'holder_name' => (string) ($zelle['holder_name'] ?? ''),
                ],
                'binance' => [
                    'enabled' => $allowsBinance ? (bool) ($binance['enabled'] ?? false) : false,
                    'pay_id'  => (string) ($binance['pay_id'] ?? ''),
                    'email'   => (string) ($binance['email'] ?? ''),
                ],
                'gateways' => [
                    'stripe' => [
                        'enabled'    => $planLevel >= 2 ? (bool) ($gateways['stripe']['enabled'] ?? false) : false,
                        'public_key' => (string) ($gateways['stripe']['public_key'] ?? ''),
                        'secret_key' => (string) ($gateways['stripe']['secret_key'] ?? ''),
                    ],
                    'mercadopago' => [
                        'enabled'      => $planLevel >= 2 ? (bool) ($gateways['mercadopago']['enabled'] ?? false) : false,
                        'public_key'   => (string) ($gateways['mercadopago']['public_key'] ?? ''),
                        'access_token' => (string) ($gateways['mercadopago']['access_token'] ?? ''),
                    ],
                    'paypal' => [
                        'enabled'    => $allowsPaypal ? (bool) ($gateways['paypal']['enabled'] ?? false) : false,
                        'client_id'  => (string) ($gateways['paypal']['client_id'] ?? ''),
                        'secret_key' => (string) ($gateways['paypal']['secret_key'] ?? ''),
                    ],
                ],
            ],
            'credit' => [
                'allowed_by_plan'         => $allowsCredit,
                'enabled'                 => $allowsCredit ? (bool) ($credit['enabled'] ?? false) : false,
                'allow_pos'               => $allowsCredit ? (bool) ($credit['allow_pos'] ?? true) : false,
                'allow_online'            => $allowsCredit ? (bool) ($credit['allow_online'] ?? false) : false,
                'online_mode'             => in_array(($credit['online_mode'] ?? 'trusted_only'), ['trusted_only', 'open_request'], true)
                    ? (string) ($credit['online_mode'] ?? 'trusted_only')
                    : 'trusted_only',
                'default_initial_percent' => max(0, min(90, (int) ($credit['default_initial_percent'] ?? 30))),
                'max_installments'        => max(1, min(12, (int) ($credit['max_installments'] ?? 4))),
                'auto_block_high_risk'    => (bool) ($credit['auto_block_high_risk'] ?? true),
            ],
            'communications' => [
                'public_qa_allowed_by_plan'         => $allowsPublicQa,
                'private_messaging_allowed_by_plan' => $allowsPrivateMessaging,
                'quick_replies_allowed_by_plan'     => $allowsQuickReplies,
                'ai_assistant_allowed_by_plan'      => $allowsAiAssistant,
                'public_qa_enabled'                 => $publicQaEnabled,
                'private_messaging_enabled'         => $privateMessagingEnabled,
                'ai_assistant_enabled'              => $aiAssistantEnabled,
                'public_qa'                         => $publicQaEnabled,
                'private_messaging'                 => $privateMessagingEnabled,
                'quick_replies'                     => $allowsQuickReplies && ($publicQaEnabled || $privateMessagingEnabled),
                'ai_assistant'                      => $aiAssistantEnabled,
                'min_answers_for_sla_badge'         => 3,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function defaultFeaturesForLevel(int $level): array
    {
        return match ($level) {
            0 => [
                'store_payment_methods' => ['pago_movil_manual' => true, 'pago_movil_assisted' => false, 'cash_usd' => true, 'zelle' => false, 'binance' => false, 'paypal' => false],
                'customer_credit' => ['enabled' => false, 'credit_limits_and_reports' => false],
                'marketing' => ['flash_sales_mode' => 'basic', 'max_active_flash_sales' => 1, 'coupons_mode' => 'none', 'max_active_coupons' => 0, 'mall_positioning' => 'none', 'priority_campaigns' => false],
                'pos' => ['mode' => 'single_register', 'max_open_sessions' => 1, 'purchasing_module' => false],
                'team' => ['max_collaborators' => 1, 'roles_summary' => '1 Owner'],
                'academy' => ['tier' => 'basic', 'mentorship' => false, 'mall_featured_badge' => false],
            ],
            2 => [
                'store_payment_methods' => ['pago_movil_manual' => true, 'pago_movil_assisted' => true, 'cash_usd' => true, 'zelle' => true, 'binance' => false, 'paypal' => false],
                'customer_credit' => ['enabled' => true, 'credit_limits_and_reports' => false],
                'marketing' => ['flash_sales_mode' => 'unlimited', 'max_active_flash_sales' => null, 'coupons_mode' => 'unlimited', 'max_active_coupons' => null, 'mall_positioning' => 'N2', 'priority_campaigns' => false],
                'pos' => ['mode' => 'multi_session', 'max_open_sessions' => 5, 'purchasing_module' => false],
                'team' => ['max_collaborators' => 5, 'roles_summary' => '1 Owner + 1 Manager + 3 Staff'],
                'academy' => ['tier' => 'full', 'mentorship' => false, 'mall_featured_badge' => false],
            ],
            3 => [
                'store_payment_methods' => ['pago_movil_manual' => true, 'pago_movil_assisted' => true, 'cash_usd' => true, 'zelle' => true, 'binance' => true, 'paypal' => true],
                'customer_credit' => ['enabled' => true, 'credit_limits_and_reports' => true],
                'marketing' => ['flash_sales_mode' => 'unlimited', 'max_active_flash_sales' => null, 'coupons_mode' => 'unlimited', 'max_active_coupons' => null, 'mall_positioning' => 'N1', 'priority_campaigns' => true],
                'pos' => ['mode' => 'multi_session', 'max_open_sessions' => 10, 'purchasing_module' => true],
                'team' => ['max_collaborators' => 10, 'roles_summary' => '1 Owner + 2 Manager + 7 Staff'],
                'academy' => ['tier' => 'full_mentorship', 'mentorship' => true, 'mall_featured_badge' => true],
            ],
            default => [
                'store_payment_methods' => ['pago_movil_manual' => true, 'pago_movil_assisted' => false, 'cash_usd' => true, 'zelle' => true, 'binance' => false, 'paypal' => false],
                'customer_credit' => ['enabled' => false, 'credit_limits_and_reports' => false],
                'marketing' => ['flash_sales_mode' => 'none', 'max_active_flash_sales' => 0, 'coupons_mode' => 'basic', 'max_active_coupons' => 3, 'mall_positioning' => 'none', 'priority_campaigns' => false],
                'pos' => ['mode' => 'single_register', 'max_open_sessions' => 1, 'purchasing_module' => false],
                'team' => ['max_collaborators' => 2, 'roles_summary' => '1 Owner + 1 Staff'],
                'academy' => ['tier' => 'full', 'mentorship' => false, 'mall_featured_badge' => false],
            ],
        };
    }

    private function refreshTenantDomainCache(
        int $tenantId,
        string $tenantUuid,
        string $tenantName,
        string $tenantSlug,
        int $communityId,
        string $communitySlug,
        string $status
    ): void {
        try {
            $domains = DB::table('tenancy.domains')
                ->where('tenant_id', $tenantId)
                ->pluck('domain');

            foreach ($domains as $domain) {
                $cacheKey = "tenant_domain:{$domain}";
                Redis::del($cacheKey);
                $cachePayload = json_encode([
                    'id'             => $tenantId,
                    'uuid'           => $tenantUuid,
                    'name'           => $tenantName,
                    'slug'           => $tenantSlug,
                    'community_id'   => $communityId,
                    'community_slug' => $communitySlug,
                    'domain'         => $domain,
                    'status'         => $status,
                ], JSON_UNESCAPED_UNICODE);
                Redis::setex($cacheKey, self::CACHE_TTL_SECONDS, (string) $cachePayload);
            }
        } catch (\Throwable) {
            // Resiliencia en caso de pruebas desconectadas de Redis
        }
    }
}
