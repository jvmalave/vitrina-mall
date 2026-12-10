<?php

declare(strict_types=1);

namespace App\Services\Tenant;

use App\Services\Audit\ForensicAuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/**
 * Servicio de configuración comercial, fiscal, branding y métodos de pago del inquilino (US-S3-03 / CU-11).
 * Gobernado por el nivel de suscripción en tenancy.subscriptions e integrado con Redis, Tasa BCV SSOT y Auditoría WORM.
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
                'tier'       => $normalized['plan']['allows_payment_gateways'] ? 'pro' : 'single',
                'pago_movil' => $normalized['payment_methods']['pago_movil'],
                'gateways'   => [
                    'stripe'      => ['enabled' => $normalized['plan']['allows_payment_gateways'] && $normalized['payment_methods']['gateways']['stripe']['enabled']],
                    'mercadopago' => ['enabled' => $normalized['plan']['allows_payment_gateways'] && $normalized['payment_methods']['gateways']['mercadopago']['enabled']],
                    'paypal'      => ['enabled' => $normalized['plan']['allows_payment_gateways'] && $normalized['payment_methods']['gateways']['paypal']['enabled']],
                ],
            ],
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
     * e invalida/refresca las claves de resolución en Redis (RN-E03-01.2 / CU-11).
     * La tasa oficial BCV es de solo lectura (SSOT central) y no puede ser modificada por el inquilino.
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
        $allowsGateways = (bool) $beforeNormalized['plan']['allows_payment_gateways'];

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

        $taxRateRaw = (string) ($validated['financial']['tax_rate'] ?? '16.00');
        $taxRateFormatted = bcadd(str_replace(',', '.', trim($taxRateRaw)), '0', 2);
        $pricesIncludeTax = array_key_exists('prices_include_tax', $validated['financial']) ? (bool) $validated['financial']['prices_include_tax'] : true;

        $pagoMovil = [
            'enabled'      => (bool) ($validated['payment_methods']['pago_movil']['enabled'] ?? true),
            'bank_code'    => trim((string) ($validated['payment_methods']['pago_movil']['bank_code'] ?? '0102')),
            'bank_name'    => trim((string) ($validated['payment_methods']['pago_movil']['bank_name'] ?? 'Banco de Venezuela')),
            'phone_number' => trim((string) ($validated['payment_methods']['pago_movil']['phone_number'] ?? '')),
            'id_number'    => strtoupper(trim((string) ($validated['payment_methods']['pago_movil']['id_number'] ?? ''))),
        ];

        $incomingGateways = $validated['payment_methods']['gateways'] ?? [];
        $currentGateways = $beforeNormalized['payment_methods']['gateways'];

        // Si el plan es Básico (level 1), las pasarelas permanecen deshabilitadas por regla de negocio
        $gateways = [
            'stripe' => [
                'enabled'    => $allowsGateways ? (bool) ($incomingGateways['stripe']['enabled'] ?? false) : false,
                'public_key' => $allowsGateways ? trim((string) ($incomingGateways['stripe']['public_key'] ?? $currentGateways['stripe']['public_key'])) : '',
                'secret_key' => $allowsGateways ? trim((string) ($incomingGateways['stripe']['secret_key'] ?? $currentGateways['stripe']['secret_key'])) : '',
            ],
            'mercadopago' => [
                'enabled'      => $allowsGateways ? (bool) ($incomingGateways['mercadopago']['enabled'] ?? false) : false,
                'public_key'   => $allowsGateways ? trim((string) ($incomingGateways['mercadopago']['public_key'] ?? $currentGateways['mercadopago']['public_key'])) : '',
                'access_token' => $allowsGateways ? trim((string) ($incomingGateways['mercadopago']['access_token'] ?? $currentGateways['mercadopago']['access_token'])) : '',
            ],
            'paypal' => [
                'enabled'    => $allowsGateways ? (bool) ($incomingGateways['paypal']['enabled'] ?? false) : false,
                'client_id'  => $allowsGateways ? trim((string) ($incomingGateways['paypal']['client_id'] ?? $currentGateways['paypal']['client_id'])) : '',
                'secret_key' => $allowsGateways ? trim((string) ($incomingGateways['paypal']['secret_key'] ?? $currentGateways['paypal']['secret_key'])) : '',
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
                'currency'           => 'USD',
                'tax_rate'           => $taxRateFormatted,
                'prices_include_tax' => $pricesIncludeTax,
            ],
            'payment_methods' => [
                'pago_movil' => $pagoMovil,
                'gateways'   => $gateways,
            ],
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

            // Registro atómico en bitácora forense inmutable WORM (RN-E03-01.2)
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

        // Invalidar y refrescar todas las claves de dominio del tenant en Redis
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
        $gateways = $paymentMethods['gateways'] ?? [];

        $planLevel = (int) ($row->plan_level ?? 1);
        $allowsGateways = $planLevel >= 2;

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
                'name'                    => (string) ($row->plan_name ?? ($planLevel >= 2 ? 'Plan Pro' : 'Plan Básico (Single)')),
                'slug'                    => (string) ($row->plan_slug ?? ($planLevel >= 2 ? 'pro' : 'basico')),
                'subscription_status'     => (string) ($row->subscription_status ?? 'active'),
                'max_products'            => (int) ($row->max_products ?? 100),
                'commission_rate'         => bcadd((string) ($row->commission_rate ?? '2.50'), '0', 2),
                'has_academy_access'      => (bool) ($row->has_academy_access ?? true),
                'allows_payment_gateways' => $allowsGateways,
                'payment_tier'            => $allowsGateways ? 'pro' : 'single',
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
                'currency'           => (string) ($financial['currency'] ?? 'USD'),
                'tax_rate'           => bcadd((string) ($financial['tax_rate'] ?? '16.00'), '0', 2),
                'prices_include_tax' => array_key_exists('prices_include_tax', $financial) ? (bool) $financial['prices_include_tax'] : true,
                'exchange_rate'       => $bcvRate,
                'available_tax_rates' => app(\App\Services\SaaS\TaxGovernanceService::class)->getActiveRates(),
            ],
            'payment_methods' => [
                'pago_movil' => [
                    'enabled'      => (bool) ($pagoMovil['enabled'] ?? true),
                    'bank_code'    => (string) ($pagoMovil['bank_code'] ?? '0102'),
                    'bank_name'    => (string) ($pagoMovil['bank_name'] ?? 'Banco de Venezuela'),
                    'phone_number' => (string) ($pagoMovil['phone_number'] ?? ($contact['whatsapp_phone'] ?? '+584122722086')),
                    'id_number'    => (string) ($pagoMovil['id_number'] ?? ($row->tax_id ?: 'J-00000000-0')),
                ],
                'gateways' => [
                    'stripe' => [
                        'enabled'    => $allowsGateways ? (bool) ($gateways['stripe']['enabled'] ?? false) : false,
                        'public_key' => (string) ($gateways['stripe']['public_key'] ?? ''),
                        'secret_key' => (string) ($gateways['stripe']['secret_key'] ?? ''),
                    ],
                    'mercadopago' => [
                        'enabled'      => $allowsGateways ? (bool) ($gateways['mercadopago']['enabled'] ?? false) : false,
                        'public_key'   => (string) ($gateways['mercadopago']['public_key'] ?? ''),
                        'access_token' => (string) ($gateways['mercadopago']['access_token'] ?? ''),
                    ],
                    'paypal' => [
                        'enabled'    => $allowsGateways ? (bool) ($gateways['paypal']['enabled'] ?? false) : false,
                        'client_id'  => (string) ($gateways['paypal']['client_id'] ?? ''),
                        'secret_key' => (string) ($gateways['paypal']['secret_key'] ?? ''),
                    ],
                ],
            ],
        ];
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
