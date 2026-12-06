<?php

declare(strict_types=1);

use Tests\TestCase;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

uses(TestCase::class);

const TEST_TENANT_UUID = '00000000-0000-0000-0000-000000000099';
const TEST_SCHEMA = 'tenant_' . TEST_TENANT_UUID;
const TEST_HOST = 'sandbox.test.mall.local';

beforeEach(function () {
    // 1. Configuración de gobernanza bi-nivel en el esquema central tenancy
    DB::statement('SET search_path TO tenancy, public;');

    $communityId = DB::table('communities')->where('slug', 'sandbox-comunidad')->value('id');
    if (! $communityId) {
        $communityId = DB::table('communities')->insertGetId([
            'uuid'       => '00000000-0000-0000-0000-000000000001',
            'name'       => 'Comunidad Sandbox',
            'slug'       => 'sandbox-comunidad',
            'domain'     => 'sandbox-comunidad.mall.local',
            'status'     => 'active',
            'metadata'   => json_encode([]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    $tenantId = DB::table('tenants')->where('uuid', TEST_TENANT_UUID)->value('id');
    if (! $tenantId) {
        $tenantId = DB::table('tenants')->insertGetId([
            'uuid'         => TEST_TENANT_UUID,
            'community_id' => $communityId,
            'name'         => 'Tienda Sandbox Test',
            'slug'         => 'tienda-sandbox-test',
            'status'       => 'active',
            'settings'     => json_encode([]),
            'created_at'   => now(),
            'updated_at'   => now(),
        ]);
    }

    DB::table('domains')->updateOrInsert(
        ['domain' => TEST_HOST],
        [
            'tenant_id'  => $tenantId,
            'is_primary' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]
    );

    // 2. Calentar caché en memoria (Redis y Cache de Laravel)
    $tenantPayload = [
        'id'             => $tenantId,
        'uuid'           => TEST_TENANT_UUID,
        'tenant_uuid'    => TEST_TENANT_UUID,
        'domain'         => TEST_HOST,
        'community_slug' => 'sandbox-comunidad',
        'status'         => 'active',
        'is_active'      => true,
    ];

    Cache::put('tenant:domain:' . md5(TEST_HOST), (object) $tenantPayload, 3600);
    Redis::setex('tenant_domain:' . TEST_HOST, 3600, json_encode($tenantPayload));

    app()->instance('current_tenant', (object) $tenantPayload);
    app()->instance('currentTenant', (object) $tenantPayload);

    // 3. Crear y conmutar al esquema transaccional de prueba y ejecutar migraciones dinámicas
    DB::statement('CREATE SCHEMA IF NOT EXISTS "' . TEST_SCHEMA . '";');
    DB::statement('SET search_path TO "' . TEST_SCHEMA . '", public;');

    \Illuminate\Support\Facades\Artisan::call('migrate', [
        '--path'     => 'database/migrations/tenant',
        '--database' => 'pgsql',
        '--force'    => true,
    ]);

    // Limpieza de datos en el esquema aislado de prueba
    DB::table('product_variants')->delete();
    DB::table('products')->delete();
    DB::table('categories')->delete();
});

afterEach(function () {
    DB::statement('SET search_path TO public;');
});

it('entrega metadatos de oferta flash y timestamp exacto del servidor UTC en catálogo público (RN-E07-03.1)', function () {
    DB::statement('SET search_path TO "' . TEST_SCHEMA . '", public;');

    $category = Category::create([
        'name'        => 'Calzado Deportivo',
        'slug'        => 'calzado-deportivo',
        'description' => 'Categoría de prueba',
    ]);

    $productId = (string) Str::uuid();

    $product = Product::create([
        'id'          => $productId,
        'category_id' => $category->id,
        'name'        => 'Zapatos Running Ultra',
        'slug'        => 'zapatos-running-ultra',
        'description' => 'Zapatos de alto impacto',
        'base_price'  => 120.00,
        'is_active'   => true,
    ]);

    $flashStartsAt = Carbon::now('UTC')->subHour();
    $flashEndsAt = Carbon::now('UTC')->addHours(4);

    ProductVariant::create([
        'product_id'          => $product->id,
        'sku'                 => 'ZAP-RUN-42',
        'price'               => 120.00,
        'flash_price'         => 79.99,
        'flash_starts_at'     => $flashStartsAt,
        'flash_ends_at'       => $flashEndsAt,
        'stock'               => 15,
        'low_stock_threshold' => 3,
        'is_active'           => true,
    ]);

    $response = $this->withHeaders([
        'Host'            => TEST_HOST,
        'X-Tenant-Domain' => TEST_HOST,
        'X-Tenant-ID'     => TEST_TENANT_UUID,
    ])->getJson("/api/v1/catalog/products/{$product->slug}");

    $response->assertStatus(200)
        ->assertJsonStructure([
            'data' => [
                'id',
                'name',
                'slug',
                'base_price',
                'server_time_utc',
                'variants' => [
                    '*' => [
                        'id',
                        'sku',
                        'price',
                        'effective_price',
                        'flash_price',
                        'is_flash_active',
                        'flash_starts_at',
                        'flash_ends_at',
                    ],
                ],
            ],
        ]);

    $variantData = $response->json('data.variants.0');
    expect($variantData['is_flash_active'])->toBeTrue();
    expect($variantData['effective_price'])->toBe('79.99');
    expect($variantData['flash_price'])->toBe('79.99');
    expect($response->json('data.server_time_utc'))->not()->toBeNull();
});

it('resuelve correctamente la expiración y retorna precio base cuando la oferta ha caducado (RN-E07-03.2)', function () {
    DB::statement('SET search_path TO "' . TEST_SCHEMA . '", public;');

    $category = Category::create([
        'name' => 'Accesorios',
        'slug' => 'accesorios',
    ]);

    $productId = (string) Str::uuid();

    $product = Product::create([
        'id'          => $productId,
        'category_id' => $category->id,
        'name'        => 'Gorra Deportiva',
        'slug'        => 'gorra-deportiva',
        'base_price'  => 30.00,
        'is_active'   => true,
    ]);

    $variant = ProductVariant::create([
        'product_id'      => $product->id,
        'sku'             => 'GOR-DEP-UNICA',
        'price'           => 30.00,
        'flash_price'     => 15.00,
        'flash_starts_at' => Carbon::now('UTC')->subDays(2),
        'flash_ends_at'   => Carbon::now('UTC')->subMinutes(10),
        'stock'           => 8,
        'is_active'       => true,
    ]);

    expect($variant->isFlashActiveNow())->toBeFalse();
    expect($variant->getEffectivePrice())->toBe('30.00');

    $response = $this->withHeaders([
        'Host'            => TEST_HOST,
        'X-Tenant-Domain' => TEST_HOST,
        'X-Tenant-ID'     => TEST_TENANT_UUID,
    ])->getJson("/api/v1/catalog/products/{$product->slug}");

    $response->assertStatus(200);
    $variantData = $response->json('data.variants.0');

    expect($variantData['is_flash_active'])->toBeFalse();
    expect($variantData['effective_price'])->toBe('30.00');
});

it('filtra variantes con ofertas activas mediante scopeFlashActive', function () {
    DB::statement('SET search_path TO "' . TEST_SCHEMA . '", public;');

    $category = Category::create([
        'name' => 'Ropa',
        'slug' => 'ropa',
    ]);

    $productId = (string) Str::uuid();

    $product = Product::create([
        'id'          => $productId,
        'category_id' => $category->id,
        'name'        => 'Camiseta Técnica',
        'slug'        => 'camiseta-tecnica',
        'base_price'  => 50.00,
        'is_active'   => true,
    ]);

    // Variante 1: Oferta activa
    ProductVariant::create([
        'product_id'      => $product->id,
        'sku'             => 'CAM-ACTIVA',
        'price'           => 50.00,
        'flash_price'     => 35.00,
        'flash_starts_at' => Carbon::now('UTC')->subHour(),
        'flash_ends_at'   => Carbon::now('UTC')->addHours(2),
        'stock'           => 10,
        'is_active'       => true,
    ]);

    // Variante 2: Oferta vencida
    ProductVariant::create([
        'product_id'      => $product->id,
        'sku'             => 'CAM-VENCIDA',
        'price'           => 50.00,
        'flash_price'     => 25.00,
        'flash_starts_at' => Carbon::now('UTC')->subDays(2),
        'flash_ends_at'   => Carbon::now('UTC')->subHour(),
        'stock'           => 5,
        'is_active'       => true,
    ]);

    $activeFlashVariants = ProductVariant::query()->flashActive()->get();

    expect($activeFlashVariants)->toHaveCount(1);
    expect($activeFlashVariants->first()->sku)->toBe('CAM-ACTIVA');
});