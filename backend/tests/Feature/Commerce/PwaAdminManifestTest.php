<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

uses(Tests\TestCase::class);

it('entrega un Web App Manifest dinámico personalizado por tienda para la PWA del backoffice', function () {
    $communitySlug = 'comunidadpwa' . substr((string) Str::uuid(), 0, 6);
    $communityId = DB::table('tenancy.communities')->insertGetId([
        'name'       => 'Comunidad PWA Test',
        'slug'       => $communitySlug,
        'domain'     => "{$communitySlug}.mall.local",
        'created_at' => now('UTC'),
        'updated_at' => now('UTC'),
    ]);

    $tenantUuid = (string) Str::uuid();
    $tenantSlug = 'panaderia' . substr($tenantUuid, 0, 6);
    $domain = "{$tenantSlug}.{$communitySlug}.mall.local";

    $tenantId = DB::table('tenancy.tenants')->insertGetId([
        'uuid'         => $tenantUuid,
        'community_id' => $communityId,
        'name'         => 'Panadería El Trigo',
        'slug'         => $tenantSlug,
        'status'       => 'active',
        'settings'     => json_encode([]),
        'created_at'   => now('UTC'),
        'updated_at'   => now('UTC'),
    ]);

    DB::table('tenancy.domains')->insert([
        'tenant_id'  => $tenantId,
        'domain'     => $domain,
        'created_at' => now('UTC'),
        'updated_at' => now('UTC'),
    ]);

    try {
        $host = "admin.{$domain}";

        $response = $this->withHeaders([
            'Host'            => $host,
            'X-Tenant-Domain' => $host,
        ])->get('/api/v1/pwa/admin-manifest.webmanifest');

        $response->assertOk()
            ->assertHeader('Content-Type', 'application/manifest+json; charset=utf-8')
            ->assertJsonPath('name', 'Panadería El Trigo — Admin')
            ->assertJsonPath('short_name', 'Panadería')
            ->assertJsonPath('display', 'standalone')
            ->assertJsonPath('scope', '/')
            ->assertJsonPath('start_url', '/')
            ->assertJsonPath('theme_color', '#0F172A');

        $icons = $response->json('icons');
        expect($icons)->toBeArray()->toHaveCount(4);
        expect(collect($icons)->pluck('purpose')->all())->toContain('any', 'maskable');

        $shortcuts = $response->json('shortcuts');
        expect(collect($shortcuts)->pluck('url')->all())->toContain('/pos', '/orders', '/products', '/dashboard');
    } finally {
        Redis::del("tenant_domain:{$domain}");
        DB::table('tenancy.domains')->where('tenant_id', $tenantId)->delete();
        DB::table('tenancy.tenants')->where('id', $tenantId)->delete();
        DB::table('tenancy.communities')->where('id', $communityId)->delete();
    }
});
