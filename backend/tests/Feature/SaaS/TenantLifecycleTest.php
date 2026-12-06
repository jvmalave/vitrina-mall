<?php

declare(strict_types=1);

use App\Events\Tenancy\PaymentReminderEvent;
use App\Events\Tenancy\TenantSuspendedEvent;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

uses(Tests\TestCase::class);

beforeEach(function (): void {
    DB::statement('SET search_path TO public;');
});

it('suspende automáticamente tiendas con suscripción past_due cuyo período de gracia expiró y bloquea el acceso en TenantResolverMiddleware con HTTP 403 preservando el esquema (US-E02-02 / RN-E02-02.1 / RN-E02-02.2)', function (): void {
    Event::fake([TenantSuspendedEvent::class, PaymentReminderEvent::class]);

    $communityId = (int) (DB::table('tenancy.communities')->where('slug', 'el-encantado')->value('id')
        ?? DB::table('tenancy.communities')->value('id'));

    $subdomain = 'mora-' . strtolower(Str::random(6));

    // 1. Aprovisionar tienda real para verificar preservación de datos de su esquema
    $provisionResp = $this->postJson('/api/v1/saas/tenants', [
        'community_id' => $communityId,
        'name'         => 'Tienda Morosa Test',
        'tax_id'       => 'J-12312312-1',
        'subdomain'    => $subdomain,
        'email'        => "owner.{$subdomain}@mall.local",
        'plan_level'   => 2,
    ]);
    $provisionResp->assertStatus(201);

    $tenantUuid = (string) $provisionResp->json('tenant_uuid');
    $fullDomain = (string) $provisionResp->json('subdomain');
    $tenantId = (int) $provisionResp->json('data.tenant_id');
    $schemaName = "tenant_{$tenantUuid}";

    try {
        // 2. Simular que la suscripción cayó en 'past_due' y su grace_period_ends_at venció ayer
        DB::table('tenancy.subscriptions')
            ->where('tenant_id', $tenantId)
            ->update([
                'status'                 => 'past_due',
                'current_period_ends_at' => now('UTC')->subDays(7),
                'grace_period_ends_at'   => now('UTC')->subDay(),
            ]);

        // 3. Ejecutar el comando programado del cron (Escenario A)
        $exitCode = Artisan::call('subscriptions:check-lifecycle');
        expect($exitCode)->toBe(0);

        // 4. Verificar que tenant y suscripción pasaron a 'suspended' y Redis fue actualizado
        $tenantRow = DB::table('tenancy.tenants')->where('id', $tenantId)->first();
        $subRow = DB::table('tenancy.subscriptions')->where('tenant_id', $tenantId)->first();

        expect($tenantRow->status)->toBe('suspended')
            ->and($subRow->status)->toBe('suspended');

        $cached = json_decode((string) Redis::get("tenant_domain:{$fullDomain}"), true);
        expect($cached['status'] ?? null)->toBe('suspended');

        Event::assertDispatched(TenantSuspendedEvent::class);

        // 5. Verificar que cualquier petición entrante a la tienda es cortada con HTTP 403 Forbidden (RN-E02-02.1)
        $catalogResp = $this->withHeaders([
            'Host'            => $fullDomain,
            'X-Tenant-Domain' => $fullDomain,
        ])->getJson('/api/v1/catalog/products');

        $catalogResp->assertStatus(403)
            ->assertJsonPath('error', 'Tenant access suspended');

        // 6. Verificar que el esquema tenant_{uuid} y sus usuarios siguen intactos (RN-E02-02.2)
        $ownerStillExists = DB::table("{$schemaName}.users")
            ->where('email', "owner.{$subdomain}@mall.local")
            ->exists();
        expect($ownerStillExists)->toBeTrue();

        // 7. Escenario B: Conciliar pago y reactivar la tienda desde el endpoint SuperAdmin
        $reactivateResp = $this->postJson("/api/v1/saas/tenants/{$tenantId}/reactivate", [
            'plan_level' => 2,
        ]);
        $reactivateResp->assertStatus(200)
            ->assertJsonPath('data.status', 'active');

        // 8. Verificar que el middleware restaura inmediatamente el acceso HTTP 200 OK
        $restoredResp = $this->withHeaders([
            'Host'            => $fullDomain,
            'X-Tenant-Domain' => $fullDomain,
        ])->getJson('/api/v1/catalog/products');

        $restoredResp->assertStatus(200);
    } finally {
        Redis::del("tenant_domain:{$fullDomain}");
        DB::statement(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE;', $schemaName));
        DB::table('tenancy.tenants')->where('id', $tenantId)->delete();
    }
});

it('mantiene activa la tienda y despacha PaymentReminderEvent cuando está en past_due pero dentro del período de gracia vigente (CU-E02-02 Flujo 2a)', function (): void {
    Event::fake([TenantSuspendedEvent::class, PaymentReminderEvent::class]);

    $communityId = (int) (DB::table('tenancy.communities')->where('slug', 'el-encantado')->value('id')
        ?? DB::table('tenancy.communities')->value('id'));

    $tenantUuid = (string) Str::uuid7();
    $domain = 'gracia-' . strtolower(Str::random(6)) . '.elencantado.mall.local';

    $tenantId = (int) DB::table('tenancy.tenants')->insertGetId([
        'uuid'         => $tenantUuid,
        'community_id' => $communityId,
        'name'         => 'Tienda En Gracia',
        'slug'         => 'gracia-' . strtolower(Str::random(6)),
        'status'       => 'active',
        'created_at'   => now('UTC'),
        'updated_at'   => now('UTC'),
    ]);

    try {
        DB::table('tenancy.domains')->insert([
            'tenant_id'  => $tenantId,
            'domain'     => $domain,
            'is_primary' => true,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        DB::table('tenancy.subscriptions')->insert([
            'tenant_id'              => $tenantId,
            'plan_level'             => 1,
            'plan_price'             => '29.0000',
            'status'                 => 'past_due',
            'current_period_ends_at' => now('UTC')->subDay(),
            'grace_period_ends_at'   => now('UTC')->addDays(3),
            'created_at'             => now('UTC'),
            'updated_at'             => now('UTC'),
        ]);

        Artisan::call('subscriptions:check-lifecycle');

        $tenantRow = DB::table('tenancy.tenants')->where('id', $tenantId)->first();
        expect($tenantRow->status)->toBe('active');

        Event::assertDispatched(PaymentReminderEvent::class);
        Event::assertNotDispatched(TenantSuspendedEvent::class);
    } finally {
        DB::table('tenancy.tenants')->where('id', $tenantId)->delete();
    }
});
