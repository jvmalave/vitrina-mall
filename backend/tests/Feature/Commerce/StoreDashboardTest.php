<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

if (! function_exists('ensureDemoSchemasReady')) {
function ensureDemoSchemasReady(): void
{
    $communityId = DB::table('tenancy.communities')->where('slug', 'el-encantado')->value('id');
    if (! $communityId) {
        $communityId = DB::table('tenancy.communities')->insertGetId([
            'uuid'       => (string) \Illuminate\Support\Str::uuid(),
            'name'       => 'Comunidad El Encantado',
            'slug'       => 'el-encantado',
            'domain'     => 'elencantado.mall.local',
            'status'     => 'active',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
    }

    $tenants = [
        ['8ae1f717-04e0-4b36-9474-e8044f1fbbc1', 'tenant_8ae1f717-04e0-4b36-9474-e8044f1fbbc1', 'calzados.elencantado.mall.local', 'Calzados El Encantado', 'calzados-el-encantado', 2],
        ['01a1db8f-854c-735a-aa6d-78a3088e46a0', 'tenant_01a1db8f-854c-735a-aa6d-78a3088e46a0', 'dulceriadulcebocado.sebucan.mall.local', 'Dulcería Dulce Bocado', 'dulceria-dulce-bocado', 1],
    ];

    foreach ($tenants as [$uuid, $schema, $host, $name, $slug, $planLevel]) {
        $exists = DB::selectOne("SELECT schema_name FROM information_schema.schemata WHERE schema_name = ?", [$schema]);
        if (! $exists) {
            DB::statement(sprintf('CREATE SCHEMA IF NOT EXISTS "%s";', $schema));
            DB::statement(sprintf('SET search_path TO "%s", public;', $schema));
            \Illuminate\Support\Facades\Artisan::call('migrate', ['--path' => 'database/migrations/tenant', '--force' => true]);
            DB::statement('SET search_path TO public;');
        }

        DB::table('tenancy.tenants')->updateOrInsert(
            ['uuid' => $uuid],
            [
                'community_id' => $communityId,
                'name'         => $name,
                'slug'         => $slug,
                'status'       => 'active',
                'created_at'   => now('UTC'),
                'updated_at'   => now('UTC'),
            ]
        );

        $tenantId = DB::table('tenancy.tenants')->where('uuid', $uuid)->value('id');
        DB::table('tenancy.domains')->updateOrInsert(
            ['domain' => $host],
            [
                'tenant_id'  => $tenantId,
                'is_primary' => true,
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]
        );

        DB::table('tenancy.subscriptions')->updateOrInsert(
            ['tenant_id' => $tenantId],
            [
                'plan_level' => $planLevel,
                'status'     => 'active',
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]
        );
    }
}
}

beforeEach(function () {
    ensureDemoSchemasReady();
});

test('retorna resumen del dashboard con alertas de quiebre de stock', function () {
    // 1. Resolver el tenant activo de desarrollo existente
    $tenant = DB::table('tenancy.tenants')->where('slug', 'calzados-el-encantado')->first()
        ?? DB::table('tenancy.tenants')->where('id', 2)->first();

    $schemaName = "tenant_{$tenant->uuid}";
    DB::statement("SET search_path TO \"{$schemaName}\", public;");

    app()->instance('current_tenant', $tenant);

    // 1.1 Fixture determinista: sembrar producto padre y variante con stock crítico (<= 5)
    $productId = DB::table('products')->value('id');
    if (! $productId) {
        $productId = (string) Str::uuid();
        DB::table('products')->insert([
            'id'          => $productId,
            'name'        => 'Zapato Deportivo Runner Pro',
            'slug'        => 'zapato-deportivo-runner-pro',
            'base_price'  => 85.00,
            'is_active'   => true,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);
    }

    DB::table('product_variants')->updateOrInsert(
        ['sku' => 'ZAPATO-D-AZUL-42'],
        [
            'product_id'          => $productId,
            'price'               => 85.00,
            'stock'               => 3, // Stock crítico <= 5 (RN-E05-03.2)
            'low_stock_threshold' => 5,
            'is_active'           => true,
            'created_at'          => now(),
            'updated_at'          => now(),
        ]
    );

    // 2. Resolver usuario administrativo existente
    $user = User::query()->first() ?? User::factory()->create(['role' => 'tenant_admin']);

    // 3. Generar token JWT con claims multi-tenant
    $token = auth()->guard('api')->claims([
        'tenant_id' => $tenant->uuid,
        'role'      => $user->role ?? 'tenant_admin',
    ])->login($user);

    // 4. Petición HTTP al dashboard de operaciones
    $response = $this->withToken($token)
        ->withHeaders([
            'Host'            => 'calzados.elencantado.mall.local',
            'X-Tenant-Domain' => 'calzados.elencantado.mall.local',
        ])
        ->getJson('http://calzados.elencantado.mall.local/api/v1/admin/dashboard/summary');

    // $response->dump();

    $response->assertStatus(200)
        ->assertJson([
            'success' => true,
        ]);

    $alerts = $response->json('data.low_stock_alerts');
    expect($alerts)->toBeArray()->and(count($alerts))->toBeGreaterThan(0);

    // Validar que reporte las variantes reales con stock <= low_stock_threshold
    $alertSkus = array_column($alerts, 'sku');
    expect($alertSkus)->toContain('ZAPATO-D-AZUL-42');

    // Validar que los ítems vengan ordenados ascendentemente por stock
    $stocks = array_column($alerts, 'current_stock');
    $sortedStocks = $stocks;
    sort($sortedStocks);
    expect($stocks)->toEqual($sortedStocks);

    DB::statement("SET search_path TO public;");
});

test('retorna estructura correcta de respuesta para el dashboard de la tienda', function () {
    $tenant = DB::table('tenancy.tenants')->where('slug', 'calzados-el-encantado')->first()
        ?? DB::table('tenancy.tenants')->where('id', 2)->first();

    $user = User::query()->first() ?? User::factory()->create(['role' => 'tenant_admin']);

    $token = auth()->guard('api')->claims([
        'tenant_id' => $tenant->uuid,
        'role'      => $user->role ?? 'tenant_admin',
    ])->login($user);

    $response = $this->withToken($token)
        ->withHeaders([
            'Host'            => 'calzados.elencantado.mall.local',
            'X-Tenant-Domain' => 'calzados.elencantado.mall.local',
        ])
        ->getJson('http://calzados.elencantado.mall.local/api/v1/admin/dashboard/summary');

    $response->assertStatus(200)
        ->assertJsonStructure([
            'success',
            'data' => [
                'total_sales',
                'pending_orders',
                'average_ticket',
                'has_transactions',
                'low_stock_alerts',
            ],
        ]);
});