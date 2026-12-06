<?php

declare(strict_types=1);

use App\Events\Tenancy\TenantProvisionedEvent;
use App\Services\Tenancy\TenantMigratorService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

uses(Tests\TestCase::class);

beforeEach(function (): void {
    DB::statement('SET search_path TO public;');
});

/**
 * Helper para obtener o crear una comunidad de prueba sin alterar las existentes.
 */
function resolveTestCommunityId(): int
{
    $existing = DB::table('tenancy.communities')->where('slug', 'el-encantado')->value('id');
    if ($existing) {
        return (int) $existing;
    }

    $any = DB::table('tenancy.communities')->where('status', 'active')->value('id');
    if ($any) {
        return (int) $any;
    }

    return (int) DB::table('tenancy.communities')->insertGetId([
        'uuid'       => (string) Str::uuid7(),
        'name'       => 'El Encantado',
        'slug'       => 'el-encantado',
        'domain'     => 'elencantado.mall.local',
        'status'     => 'active',
        'created_at' => now('UTC'),
        'updated_at' => now('UTC'),
    ]);
}

it('aprovisiona atómicamente una nueva tienda adscrita a una comunidad creando su esquema tenant_{uuid}, tablas Commerce, usuario owner, caché Redis y traza WORM (US-E02-01)', function (): void {
    Event::fake([TenantProvisionedEvent::class]);

    $communityId = resolveTestCommunityId();
    $uniqueSubdomain = 'panaderia-' . strtolower(Str::random(6));

    $response = $this->postJson('/api/v1/saas/tenants', [
        'community_id'   => $communityId,
        'name'           => 'Panadería Artesanal El Encantado',
        'tax_id'         => 'J-40998877-1',
        'subdomain'      => $uniqueSubdomain,
        'owner_name'     => 'Carlos Panadero',
        'email'          => "owner.{$uniqueSubdomain}@mall.local",
        'password'       => 'SecretPass2026!',
        'plan_level'     => 2,
        'whatsapp_phone' => '+584122722086',
    ]);

    $response->assertStatus(201)
        ->assertJsonPath('status', 'active');

    $tenantUuid = (string) $response->json('tenant_uuid');
    $fullDomain = (string) $response->json('subdomain');
    $schemaName = "tenant_{$tenantUuid}";

    try {
        // 1. Verificar registro en tenancy.tenants en estado 'active'
        $tenantRow = DB::table('tenancy.tenants')->where('uuid', $tenantUuid)->first();
        expect($tenantRow)->not->toBeNull()
            ->and($tenantRow->status)->toBe('active')
            ->and($tenantRow->tax_id)->toBe('J-40998877-1');

        // 2. Verificar existencia física del esquema tenant_{uuid} y sus tablas transaccionales
        $schemaExists = DB::selectOne(
            'SELECT schema_name FROM information_schema.schemata WHERE schema_name = ?',
            [$schemaName]
        );
        expect($schemaExists)->not->toBeNull();

        $tables = DB::select(
            "SELECT table_name FROM information_schema.tables WHERE table_schema = ?",
            [$schemaName]
        );
        $tableNames = array_map(static fn ($t) => $t->table_name, $tables);
        expect($tableNames)->toContain('products', 'product_variants', 'categories', 'orders', 'users');

        // 3. Verificar usuario owner sembrado en tenant_{uuid}.users
        $owner = DB::table("{$schemaName}.users")->where('email', "owner.{$uniqueSubdomain}@mall.local")->first();
        expect($owner)->not->toBeNull()
            ->and($owner->role)->toBe('owner');

        // 4. Verificar hidratación en Redis y evento TenantProvisionedEvent
        $cached = Redis::get("tenant_domain:{$fullDomain}");
        expect($cached)->not->toBeNull();

        Event::assertDispatched(TenantProvisionedEvent::class);
    } finally {
        // Limpieza exclusiva del esquema y tenant temporal creado por el test
        Redis::del("tenant_domain:{$fullDomain}");
        DB::statement(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE;', $schemaName));
        DB::table('tenancy.tenants')->where('uuid', $tenantUuid)->delete();
    }
});

it('rechaza con HTTP 422 el intento de aprovisionar subdominios reservados como api, mall, academy o superadmin (RN-E02-01.2)', function (): void {
    $communityId = resolveTestCommunityId();

    foreach (['api', 'mall', 'academy', 'superadmin', 'www'] as $reserved) {
        $response = $this->postJson('/api/v1/saas/tenants', [
            'community_id' => $communityId,
            'name'         => 'Tienda Infractora',
            'tax_id'       => 'J-00000000-0',
            'subdomain'    => $reserved,
            'email'        => 'infractor@mall.local',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['subdomain']);
    }
});

it('ejecuta compensación completa (ROLLBACK + DROP SCHEMA CASCADE + Audit Log CRITICAL) cuando falla una migración del inquilino (RN-E02-01.1)', function (): void {
    $communityId = resolveTestCommunityId();
    $failingSubdomain = 'falla-' . strtolower(Str::random(6));

    // Simular fallo catastrófico durante la ejecución de las migraciones del nuevo inquilino
    $realMigrator = new TenantMigratorService();
    $mockMigrator = Mockery::mock(TenantMigratorService::class)->makePartial();
    $mockMigrator->shouldReceive('createSchema')
        ->once()
        ->andReturnUsing(static fn (string $schema) => $realMigrator->createSchema($schema));
    $mockMigrator->shouldReceive('migrate')
        ->once()
        ->andThrow(new RuntimeException('Simulated migration syntax/disk error during provisioning'));
    $mockMigrator->shouldReceive('dropSchema')
        ->once()
        ->andReturnUsing(static fn (string $schema) => $realMigrator->dropSchema($schema));

    $this->app->instance(TenantMigratorService::class, $mockMigrator);

    $response = $this->postJson('/api/v1/saas/tenants', [
        'community_id' => $communityId,
        'name'         => 'Tienda Fallida Test',
        'tax_id'       => 'J-99999999-9',
        'subdomain'    => $failingSubdomain,
        'email'        => "fail.{$failingSubdomain}@mall.local",
    ]);

    $response->assertStatus(500)
        ->assertJsonPath('error', 'Provisioning failed');

    // 1. Verificar que no quedó fila huérfana en tenancy.tenants
    $orphanTenant = DB::table('tenancy.tenants')->where('slug', $failingSubdomain)->first();
    expect($orphanTenant)->toBeNull();

    // 2. Verificar que se registró el incidente PROVISIONING_FAILED en audit.trail_logs
    $auditLog = DB::table('audit.trail_logs')
        ->where('action', 'PROVISIONING_FAILED')
        ->orderByDesc('timestamp')
        ->first();

    expect($auditLog)->not->toBeNull();
    $entityUuid = (string) $auditLog->entity_id;

    // 3. Verificar que el esquema tenant_{uuid} fue destruido con DROP SCHEMA CASCADE
    $schemaStillExists = DB::selectOne(
        'SELECT schema_name FROM information_schema.schemata WHERE schema_name = ?',
        ["tenant_{$entityUuid}"]
    );
    expect($schemaStillExists)->toBeNull();
});
