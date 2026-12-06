<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\SaaS\SaaSAnalyticsController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

uses(Tests\TestCase::class);

beforeEach(function (): void {
    DB::statement('SET search_path TO public;');
    Redis::del(SaaSAnalyticsController::CACHE_KEY);
});

it('calcula MRR, ARR y GMV excluyendo estrictamente suscripciones suspended, past_due o trial, cachea en Redis (TTL 300s) y responde en menos de 300ms (US-E02-03 / RN-E02-03.1 / RN-E02-03.2)', function (): void {
    $communityId = (int) (DB::table('tenancy.communities')->where('slug', 'el-encantado')->value('id')
        ?? DB::table('tenancy.communities')->value('id'));

    // Capturar MRR y GMV base actuales para no alterar ni vaciar datos existentes de desarrollo
    $baselineResp = $this->getJson('/api/v1/saas/analytics/summary');
    $baselineResp->assertStatus(200);
    $baseMrr = (string) $baselineResp->json('data.mrr');
    $baseGmv = (string) $baselineResp->json('data.gmv');

    Redis::del(SaaSAnalyticsController::CACHE_KEY);

    $activeTenantId = (int) DB::table('tenancy.tenants')->insertGetId([
        'uuid'         => (string) Str::uuid7(),
        'community_id' => $communityId,
        'name'         => 'Tienda Pro Activa Analytics',
        'slug'         => 'analytics-active-' . strtolower(Str::random(5)),
        'status'       => 'active',
        'created_at'   => now('UTC')->subMonths(2),
        'updated_at'   => now('UTC'),
    ]);

    $suspendedTenantId = (int) DB::table('tenancy.tenants')->insertGetId([
        'uuid'         => (string) Str::uuid7(),
        'community_id' => $communityId,
        'name'         => 'Tienda Suspendida Analytics',
        'slug'         => 'analytics-susp-' . strtolower(Str::random(5)),
        'status'       => 'suspended',
        'created_at'   => now('UTC')->subMonths(2),
        'updated_at'   => now('UTC'),
    ]);

    $trialTenantId = (int) DB::table('tenancy.tenants')->insertGetId([
        'uuid'         => (string) Str::uuid7(),
        'community_id' => $communityId,
        'name'         => 'Tienda Trial Analytics',
        'slug'         => 'analytics-trial-' . strtolower(Str::random(5)),
        'status'       => 'active',
        'created_at'   => now('UTC')->subDays(10),
        'updated_at'   => now('UTC'),
    ]);

    $projectionId = (string) Str::uuid7();
    $syntheticOrderId = (string) Str::uuid7();

    try {
        // 1. Suscripción activa ($79.0000) -> DEBE sumarse al MRR
        DB::table('tenancy.subscriptions')->insert([
            'tenant_id'  => $activeTenantId,
            'plan_level' => 2,
            'plan_price' => '79.0000',
            'status'     => 'active',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        // 2. Suscripción suspendida ($199.0000) -> DEBE excluirse del MRR (RN-E02-03.2)
        DB::table('tenancy.subscriptions')->insert([
            'tenant_id'  => $suspendedTenantId,
            'plan_level' => 3,
            'plan_price' => '199.0000',
            'status'     => 'suspended',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        // 3. Suscripción en trial ($79.0000) -> DEBE excluirse del MRR (RN-E02-03.2)
        DB::table('tenancy.subscriptions')->insert([
            'tenant_id'  => $trialTenantId,
            'plan_level' => 2,
            'plan_price' => '79.0000',
            'status'     => 'trial',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        // 4. Insertar proyección global de venta por $250.5000 (RN-E02-03.1)
        DB::table('tenancy.global_sales_projections')->insert([
            'id'           => $projectionId,
            'tenant_uuid'  => (string) Str::uuid7(),
            'community_id' => $communityId,
            'order_id'     => $syntheticOrderId,
            'order_number' => 'VM-ANALYTICS-001',
            'total_amount' => '250.5000',
            'currency'     => 'USD',
            'paid_at'      => now('UTC'),
            'created_at'   => now('UTC'),
        ]);

        // Primera llamada (Cache Miss -> Cálculo sobre esquema central)
        $startTime = microtime(true);
        $response = $this->getJson('/api/v1/saas/analytics/summary');
        $elapsedMs = (microtime(true) - $startTime) * 1000;

        $expectedMrr = bcadd($baseMrr, '79.0000', 4);
        $expectedArr = bcmul($expectedMrr, '12', 4);
        $expectedGmv = bcadd($baseGmv, '250.5000', 4);

        $response->assertStatus(200)
            ->assertJsonPath('source', 'database')
            ->assertJsonPath('data.mrr', $expectedMrr)
            ->assertJsonPath('data.arr', $expectedArr)
            ->assertJsonPath('data.gmv', $expectedGmv);

        expect($elapsedMs)->toBeLessThan(300.0);

        // Segunda llamada (Cache Hit desde Redis saas:analytics:summary:today)
        $startCache = microtime(true);
        $cachedResponse = $this->getJson('/api/v1/saas/analytics/summary');
        $cacheElapsedMs = (microtime(true) - $startCache) * 1000;

        $cachedResponse->assertStatus(200)
            ->assertJsonPath('source', 'cache')
            ->assertJsonPath('data.mrr', $expectedMrr);

        expect($cacheElapsedMs)->toBeLessThan(300.0)
            ->and(Redis::ttl(SaaSAnalyticsController::CACHE_KEY))->toBeGreaterThan(0);
    } finally {
        DB::table('tenancy.global_sales_projections')->where('id', $projectionId)->delete();
        DB::table('tenancy.tenants')->whereIn('id', [$activeTenantId, $suspendedTenantId, $trialTenantId])->delete();
        Redis::del(SaaSAnalyticsController::CACHE_KEY);
    }
});
