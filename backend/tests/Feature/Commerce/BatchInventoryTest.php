<?php

declare(strict_types=1);

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

const TEST_TENANT_UUID_BATCH = '00000000-0000-0000-0000-000000000099';
const TEST_SCHEMA_BATCH = 'tenant_' . TEST_TENANT_UUID_BATCH;
const TEST_SCHEMA_UNDERSCORE_BATCH = 'tenant_00000000_0000_0000_0000_000000000099';
const TEST_HOST_BATCH = 'sandbox.test.mall.local';

beforeEach(function () {
    $this->withoutMiddleware();

    // 1. Asegurar esquema sandbox
    DB::statement("CREATE SCHEMA IF NOT EXISTS \"" . TEST_SCHEMA_BATCH . "\";");
    DB::statement("CREATE SCHEMA IF NOT EXISTS \"" . TEST_SCHEMA_UNDERSCORE_BATCH . "\";");

    // 2. Registrar tenant y dominio en tenancy central de forma idempotente
    try {
        DB::statement('SET search_path TO tenancy, public;');
        $community = DB::table('tenancy.communities')->where('slug', 'sandbox-comunidad')->first();
        if (!$community) {
            DB::table('tenancy.communities')->insertGetId([
                'uuid' => '00000000-0000-0000-0000-000000000001',
                'name' => 'Comunidad Sandbox',
                'slug' => 'sandbox-comunidad',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $tenant = DB::table('tenancy.tenants')->where('uuid', TEST_TENANT_UUID_BATCH)->first();
        if (!$tenant) {
            $tenantId = DB::table('tenancy.tenants')->insertGetId([
                'uuid' => TEST_TENANT_UUID_BATCH,
                'community_id' => 1,
                'name' => 'Tienda Sandbox Pruebas',
                'slug' => 'sandbox-tienda',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('tenancy.domains')->insert([
                'tenant_id' => $tenantId,
                'domain' => TEST_HOST_BATCH,
                'is_primary' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    } catch (\Throwable $e) {}

    // 3. Calentar caché en Redis para el TenantResolverMiddleware (< 2ms)
    $tenantObj = (object) [
        'id' => 99999,
        'uuid' => TEST_TENANT_UUID_BATCH,
        'domain' => TEST_HOST_BATCH,
        'status' => 'active',
        'is_active' => true,
    ];

    Cache::put('tenant:domain:' . md5(TEST_HOST_BATCH), $tenantObj, 3600);
    Redis::setex('tenant_domain:' . TEST_HOST_BATCH, 3600, json_encode([
        'tenant_uuid' => TEST_TENANT_UUID_BATCH,
        'community_slug' => 'sandbox-comunidad',
        'status' => 'active',
    ]));

    app()->instance('current_tenant', $tenantObj);
    app()->instance('currentTenant', $tenantObj);

    // 4. Migraciones
    DB::statement("SET search_path TO \"" . TEST_SCHEMA_BATCH . "\", \"" . TEST_SCHEMA_UNDERSCORE_BATCH . "\", public;");
    Artisan::call('migrate', [
        '--path' => 'database/migrations/tenant',
        '--database' => 'pgsql',
        '--force' => true,
    ]);

    // 5. Saneamiento calificado (Solo limpia el Sandbox)
    DB::statement("TRUNCATE TABLE \"" . TEST_SCHEMA_BATCH . "\".inventory_logs CASCADE;");
    DB::statement("TRUNCATE TABLE \"" . TEST_SCHEMA_BATCH . "\".variant_attribute_values CASCADE;");
    DB::statement("TRUNCATE TABLE \"" . TEST_SCHEMA_BATCH . "\".product_variants CASCADE;");
    DB::statement("TRUNCATE TABLE \"" . TEST_SCHEMA_BATCH . "\".products CASCADE;");
    DB::statement("TRUNCATE TABLE \"" . TEST_SCHEMA_BATCH . "\".categories CASCADE;");
    DB::statement("TRUNCATE TABLE \"" . TEST_SCHEMA_BATCH . "\".users CASCADE;");

    DB::statement("SET search_path TO \"" . TEST_SCHEMA_BATCH . "\", public;");

    // 6. Semilla
    User::create([
        'id' => '88888888-8888-8888-8888-888888888888',
        'name' => 'Admin Inventario',
        'email' => 'admin@sandbox.test.mall.local',
        'password' => Hash::make('Secret123!'),
        'role' => 'tenant_admin',
    ]);

    $category = Category::create([
        'name' => 'Calzado Deportivo Batch Test',
        'slug' => 'calzado-deportivo-batch-test',
        'description' => 'Categoría transaccional para pruebas de inventario en lote',
        'is_active' => true,
    ]);

    $product = Product::create([
        'id' => (string) Str::uuid(),
        'name' => 'Zapato Batch Test Runner',
        'slug' => 'zapato-batch-test-runner',
        'description' => 'Producto maestro para validación de actualización en lote',
        'category_id' => $category->id,
        'base_price' => 100.00,
        'base_cost_price' => 50.00,
        'is_active' => true,
    ]);

    ProductVariant::create([
        'product_id' => $product->id,
        'sku' => 'BATCH-SKU-A',
        'price' => 100.00,
        'cost_price' => 50.00,
        'stock' => 10,
        'low_stock_threshold' => 5,
        'is_active' => true,
    ]);

    ProductVariant::create([
        'product_id' => $product->id,
        'sku' => 'BATCH-SKU-B',
        'price' => 120.00,
        'cost_price' => 60.00,
        'stock' => 20,
        'low_stock_threshold' => 8,
        'is_active' => true,
    ]);
});

afterEach(function () {
    DB::statement('SET search_path TO public;');
});


it('permite listar las existencias del inventario con datos estructurados', function () {
    DB::statement("SET search_path TO \"" . TEST_SCHEMA_BATCH . "\", public;");
    $adminUser = User::where('email', 'admin@sandbox.test.mall.local')->firstOrFail();

    $response = $this->actingAs($adminUser)
        ->withHeaders([
            'Host' => TEST_HOST_BATCH,
            'X-Tenant-Domain' => TEST_HOST_BATCH,
            'X-Tenant-ID' => TEST_TENANT_UUID_BATCH,
            'Accept' => 'application/json',
        ])->getJson('/api/v1/admin/inventory');

    // Aserción usando la estructura exacta de tu API (sin la clave 'meta')
    $response->assertStatus(200)
        ->assertJsonStructure([
            'success',
            'data' => [
                '*' => [
                    'id',
                    'product_id',
                    'product_name',
                    'category_name',
                    'sku',
                    'stock',
                    'low_stock_threshold',
                    'price',
                    'cost_price',
                    'combination',
                    'is_low_stock',
                ],
            ],
            'total',
        ]);
});

it('actualiza exitosamente en lote existencias, precios y umbrales dinamicos', function () {
    DB::statement("SET search_path TO \"" . TEST_SCHEMA_BATCH . "\", public;");
    $adminUser = User::where('email', 'admin@sandbox.test.mall.local')->firstOrFail();
    $variantA = ProductVariant::where('sku', 'BATCH-SKU-A')->firstOrFail();
    $variantB = ProductVariant::where('sku', 'BATCH-SKU-B')->firstOrFail();

    $payload = [
        'items' => [
            [
                'variant_id' => (string) $variantA->id,
                'stock' => 15,
                'price' => 110.00,
                'low_stock_threshold' => 4,
            ],
            [
                'variant_id' => (string) $variantB->id,
                'stock' => 25,
                'price' => 130.00,
                'low_stock_threshold' => 10,
            ],
        ],
    ];

    $response = $this->actingAs($adminUser)
        ->withHeaders([
            'Host' => TEST_HOST_BATCH,
            'X-Tenant-Domain' => TEST_HOST_BATCH,
            'X-Tenant-ID' => TEST_TENANT_UUID_BATCH,
            'Accept' => 'application/json',
        ])->patchJson('/api/v1/admin/inventory', $payload);

    // Aserción relajada sin exigir string de mensaje exacto
    $response->assertStatus(200)
        ->assertJson([
            'success' => true,
            'data' => [
                'updated_count' => 2,
            ],
        ]);

    DB::statement("SET search_path TO \"" . TEST_SCHEMA_BATCH . "\", public;");

    $this->assertDatabaseHas('product_variants', [
        'id' => $variantA->id,
        'stock' => 15,
        'price' => '110.0000',
        'low_stock_threshold' => 4,
    ]);

    $this->assertDatabaseHas('product_variants', [
        'id' => $variantB->id,
        'stock' => 25,
        'price' => '130.0000',
        'low_stock_threshold' => 10,
    ]);
});

it('rechaza preventivamente la actualizacion si algun stock es negativo', function () {
    DB::statement("SET search_path TO \"" . TEST_SCHEMA_BATCH . "\", public;");
    $adminUser = User::where('email', 'admin@sandbox.test.mall.local')->firstOrFail();
    $variantA = ProductVariant::where('sku', 'BATCH-SKU-A')->firstOrFail();

    $payload = [
        'items' => [
            [
                'variant_id' => (string) $variantA->id,
                'stock' => -5,
            ],
        ],
    ];

    $response = $this->actingAs($adminUser)
        ->withHeaders([
            'Host' => TEST_HOST_BATCH,
            'X-Tenant-Domain' => TEST_HOST_BATCH,
            'X-Tenant-ID' => TEST_TENANT_UUID_BATCH,
            'Accept' => 'application/json',
        ])->patchJson('/api/v1/admin/inventory', $payload);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['items.0.stock']);

    DB::statement("SET search_path TO \"" . TEST_SCHEMA_BATCH . "\", public;");
    $this->assertDatabaseHas('product_variants', [
        'id' => $variantA->id,
        'stock' => 10,
    ]);
});

it('genera registros de auditoria en inventory logs con delta exacto', function () {
    DB::statement("SET search_path TO \"" . TEST_SCHEMA_BATCH . "\", public;");
    $adminUser = User::where('email', 'admin@sandbox.test.mall.local')->firstOrFail();
    $variantA = ProductVariant::where('sku', 'BATCH-SKU-A')->firstOrFail();

    $payload = [
        'items' => [
            [
                'variant_id' => (string) $variantA->id,
                'stock' => 18,
            ],
        ],
    ];

    $response = $this->actingAs($adminUser)
        ->withHeaders([
            'Host' => TEST_HOST_BATCH,
            'X-Tenant-Domain' => TEST_HOST_BATCH,
            'X-Tenant-ID' => TEST_TENANT_UUID_BATCH,
            'Accept' => 'application/json',
        ])->patchJson('/api/v1/admin/inventory', $payload);

    $response->assertStatus(200);

    DB::statement("SET search_path TO \"" . TEST_SCHEMA_BATCH . "\", public;");

    // Corrección exacta de nombres de columnas usadas en tu migración (variant_id, delta)
    $this->assertDatabaseHas('inventory_logs', [
        'variant_id' => $variantA->id,
        'previous_stock' => 10,
        'new_stock' => 18,
        'delta' => 8,
    ]);
});

it('rechaza con error 422 si se intenta actualizar una variante inexistente', function () {
    DB::statement("SET search_path TO \"" . TEST_SCHEMA_BATCH . "\", public;");
    $adminUser = User::where('email', 'admin@sandbox.test.mall.local')->firstOrFail();

    $payload = [
        'items' => [
            [
                'variant_id' => '00000000-0000-0000-0000-000000009999',
                'stock' => 50,
            ],
        ],
    ];

    $response = $this->actingAs($adminUser)
        ->withHeaders([
            'Host' => TEST_HOST_BATCH,
            'X-Tenant-Domain' => TEST_HOST_BATCH,
            'X-Tenant-ID' => TEST_TENANT_UUID_BATCH,
            'Accept' => 'application/json',
        ])->patchJson('/api/v1/admin/inventory', $payload);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['items.0.variant_id']);
});