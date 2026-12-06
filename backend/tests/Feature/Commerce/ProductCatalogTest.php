<?php

declare(strict_types=1);

use App\Events\ProductPublishedEvent;
use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

const TEST_TENANT_UUID = '00000000-0000-0000-0000-000000000099';
const TEST_SCHEMA = 'tenant_' . TEST_TENANT_UUID;
const TEST_SCHEMA_UNDERSCORE = 'tenant_00000000_0000_0000_0000_000000000099';
const TEST_HOST = 'sandbox.test.mall.local';

function base64UrlEncodeCatalog(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function generateCatalogTestJwt(array $payload, string $secret): string
{
    $header = ['typ' => 'JWT', 'alg' => 'HS256'];
    $encodedHeader = base64UrlEncodeCatalog((string) json_encode($header));
    $encodedPayload = base64UrlEncodeCatalog((string) json_encode($payload));
    $signature = hash_hmac('sha256', "{$encodedHeader}.{$encodedPayload}", $secret, true);
    $encodedSignature = base64UrlEncodeCatalog($signature);

    return "{$encodedHeader}.{$encodedPayload}.{$encodedSignature}";
}

beforeEach(function () {
    // 1. Asegurar ambos esquemas sandbox en PostgreSQL
    DB::statement("CREATE SCHEMA IF NOT EXISTS \"" . TEST_SCHEMA . "\";");
    DB::statement("CREATE SCHEMA IF NOT EXISTS \"" . TEST_SCHEMA_UNDERSCORE . "\";");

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

        $tenant = DB::table('tenancy.tenants')->where('uuid', TEST_TENANT_UUID)->first();
        if (!$tenant) {
            $tenantId = DB::table('tenancy.tenants')->insertGetId([
                'uuid' => TEST_TENANT_UUID,
                'community_id' => 1,
                'name' => 'Tienda Sandbox Pruebas',
                'slug' => 'sandbox-tienda',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('tenancy.domains')->insert([
                'tenant_id' => $tenantId,
                'domain' => TEST_HOST,
                'is_primary' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    } catch (\Throwable $e) {}

    // 3. Calentar caché en Redis para el TenantResolverMiddleware (< 2ms)
    $tenantObj = (object) [
        'id' => 99999,
        'uuid' => TEST_TENANT_UUID,
        'domain' => TEST_HOST,
        'status' => 'active',
        'is_active' => true,
    ];

    Cache::put('tenant:domain:' . md5(TEST_HOST), $tenantObj, 3600);
    Redis::setex('tenant_domain:' . TEST_HOST, 3600, json_encode([
        'tenant_uuid' => TEST_TENANT_UUID,
        'community_slug' => 'sandbox-comunidad',
        'status' => 'active',
    ]));

    app()->instance('current_tenant', $tenantObj);
    app()->instance('currentTenant', $tenantObj);

    // 4. Ejecutar migraciones en el esquema Sandbox
    DB::statement("SET search_path TO \"" . TEST_SCHEMA . "\", \"" . TEST_SCHEMA_UNDERSCORE . "\", public;");
    Artisan::call('migrate', [
        '--path' => 'database/migrations/tenant',
        '--database' => 'pgsql',
        '--force' => true,
    ]);

    // 5. SANEAMIENTO CALIFICADO ESTRICTO (Afecta únicamente al esquema Sandbox de pruebas)
    DB::statement("TRUNCATE TABLE \"" . TEST_SCHEMA . "\".variant_attribute_values CASCADE;");
    DB::statement("TRUNCATE TABLE \"" . TEST_SCHEMA . "\".product_variants CASCADE;");
    DB::statement("TRUNCATE TABLE \"" . TEST_SCHEMA . "\".products CASCADE;");
    DB::statement("TRUNCATE TABLE \"" . TEST_SCHEMA . "\".attribute_values CASCADE;");
    DB::statement("TRUNCATE TABLE \"" . TEST_SCHEMA . "\".attributes CASCADE;");
    DB::statement("TRUNCATE TABLE \"" . TEST_SCHEMA . "\".categories CASCADE;");
    DB::statement("TRUNCATE TABLE \"" . TEST_SCHEMA . "\".users CASCADE;");

    // 6. Sembrar usuario de pruebas y taxonomía en el esquema Sandbox
    DB::statement("SET search_path TO \"" . TEST_SCHEMA . "\", public;");

    User::create([
        'id' => '99999999-9999-9999-9999-999999999999',
        'name' => 'Admin Comercio',
        'email' => 'admin@calzados.mall.local',
        'password' => Hash::make('Secret123!'),
        'role' => 'owner',
    ]);

    Category::create([
        'name' => 'Calzado Deportivo',
        'slug' => 'calzado-deportivo',
        'description' => 'Categoría base para calzado deportivo de pruebas',
        'is_active' => true,
    ]);

    $colorAttr = Attribute::create(['name' => 'Color']);
    AttributeValue::create(['attribute_id' => $colorAttr->id, 'value' => 'Rojo']);
    AttributeValue::create(['attribute_id' => $colorAttr->id, 'value' => 'Azul']);

    $sizeAttr = Attribute::create(['name' => 'Talla']);
    AttributeValue::create(['attribute_id' => $sizeAttr->id, 'value' => '42']);
    AttributeValue::create(['attribute_id' => $sizeAttr->id, 'value' => '43']);
});

afterEach(function () {
    DB::statement('SET search_path TO public;');
});

it('registra un producto maestro con su matriz de variantes exitosamente (Happy Path)', function () {
    DB::statement("SET search_path TO \"" . TEST_SCHEMA . "\", public;");
    Event::fake([ProductPublishedEvent::class]);

    $user = User::where('email', 'admin@calzados.mall.local')->firstOrFail();
    $category = Category::where('slug', 'calzado-deportivo')->firstOrFail();
    $colorAttr = Attribute::where('name', 'Color')->firstOrFail();
    $sizeAttr = Attribute::where('name', 'Talla')->firstOrFail();
    
    $colorRed = AttributeValue::where('attribute_id', $colorAttr->id)->where('value', 'Rojo')->firstOrFail();
    $colorBlue = AttributeValue::where('attribute_id', $colorAttr->id)->where('value', 'Azul')->firstOrFail();
    $size42 = AttributeValue::where('attribute_id', $sizeAttr->id)->where('value', '42')->firstOrFail();
    $size43 = AttributeValue::where('attribute_id', $sizeAttr->id)->where('value', '43')->firstOrFail();

    $jwtSecret = env('JWT_SECRET', config('jwt.secret', config('app.key')));
    $token = generateCatalogTestJwt([
        'iss' => 'https://api.mall.local',
        'sub' => $user->id,
        'tenant_id' => TEST_TENANT_UUID,
        'role' => 'owner',
        'iat' => time(),
        'exp' => time() + 3600,
    ], (string) $jwtSecret);

    $payload = [
        'name' => 'Calzado Runner Alpha',
        'description' => 'Zapatillas de alto rendimiento para atletismo',
        'base_price' => 150.00,
        'base_cost_price' => 80.00,
        'category_id' => $category->id,
        'variants' => [
            [
                'sku' => 'RUN-ALP-RED-42',
                'price' => 150.00,
                'cost_price' => 80.00,
                'stock' => 15,
                'low_stock_threshold' => 3,
                'attribute_value_ids' => [
                    $colorRed->id,
                    $size42->id,
                ],
            ],
            [
                'sku' => 'RUN-ALP-BLU-43',
                'price' => 160.00,
                'cost_price' => 85.00,
                'stock' => 8,
                'low_stock_threshold' => 2,
                'attribute_value_ids' => [
                    $colorBlue->id,
                    $size43->id,
                ],
            ],
        ],
    ];

    $response = $this->withHeaders([
        'Host' => TEST_HOST,
        'X-Tenant-Domain' => TEST_HOST,
        'X-Tenant-ID' => TEST_TENANT_UUID,
        'Authorization' => "Bearer {$token}",
    ])->postJson('/api/v1/products', $payload);

    $response->assertStatus(201)
        ->assertJsonPath('data.name', 'Calzado Runner Alpha')
        ->assertJsonCount(2, 'data.variants');

    DB::statement("SET search_path TO \"" . TEST_SCHEMA . "\", public;");
    
    // 1. Validación flexible por base de datos 
    // Usamos string exacto de 4 decimales para el precio para PostgreSQL (numeric(12,4))
    $this->assertDatabaseHas('products', [
        'name' => 'Calzado Runner Alpha',
        'base_price' => '150.0000', 
    ]);
    
    // Verificamos que el slug comience con 'calzado-runner-alpha'
    $product = Product::where('name', 'Calzado Runner Alpha')->first();
    $this->assertTrue(Str::startsWith($product->slug, 'calzado-runner-alpha'));

    $this->assertDatabaseHas('product_variants', [
        'sku' => 'RUN-ALP-RED-42',
        'price' => '150.0000',
        'stock' => 15,
    ]);

    $this->assertDatabaseHas('product_variants', [
        'sku' => 'RUN-ALP-BLU-43',
        'price' => '160.0000',
        'stock' => 8,
    ]);

    Event::assertDispatched(ProductPublishedEvent::class);
});

it('aplica la herencia determinista de precios y costos base cuando la variante los omite (RN-E04-02.2)', function () {
    DB::statement("SET search_path TO \"" . TEST_SCHEMA . "\", public;");
    Event::fake([ProductPublishedEvent::class]);

    $user = User::where('email', 'admin@calzados.mall.local')->firstOrFail();
    $category = Category::where('slug', 'calzado-deportivo')->firstOrFail();
    $colorAttr = Attribute::where('name', 'Color')->firstOrFail();
    $sizeAttr = Attribute::where('name', 'Talla')->firstOrFail();
    $colorRed = AttributeValue::where('attribute_id', $colorAttr->id)->where('value', 'Rojo')->firstOrFail();
    $size42 = AttributeValue::where('attribute_id', $sizeAttr->id)->where('value', '42')->firstOrFail();

    $jwtSecret = env('JWT_SECRET', config('jwt.secret', config('app.key')));
    $token = generateCatalogTestJwt([
        'iss' => 'https://api.mall.local',
        'sub' => $user->id,
        'tenant_id' => TEST_TENANT_UUID,
        'role' => 'owner',
        'iat' => time(),
        'exp' => time() + 3600,
    ], (string) $jwtSecret);

    $payload = [
        'name' => 'Calzado Classic Heritage',
        'base_price' => 95.50,
        'base_cost_price' => 45.00,
        'category_id' => $category->id,
        'variants' => [
            [
                'sku' => 'CLA-HER-RED-42',
                'stock' => 10,
                'attribute_value_ids' => [
                    $colorRed->id,
                    $size42->id,
                ],
            ],
        ],
    ];

    $response = $this->withHeaders([
        'Host' => TEST_HOST,
        'X-Tenant-Domain' => TEST_HOST,
        'X-Tenant-ID' => TEST_TENANT_UUID,
        'Authorization' => "Bearer {$token}",
    ])->postJson('/api/v1/products', $payload);

    $response->assertStatus(201);
    
    DB::statement("SET search_path TO \"" . TEST_SCHEMA . "\", public;");
    // Validación estricta a 4 decimales en BD PostgreSQL
    $this->assertDatabaseHas('product_variants', [
        'sku' => 'CLA-HER-RED-42',
        'price' => '95.5000',
        'cost_price' => '45.0000',
    ]);
});

it('rechaza la creación si el SKU de la variante ya existe dentro del catálogo del tenant (RN-E04-02.1)', function () {
    DB::statement("SET search_path TO \"" . TEST_SCHEMA . "\", public;");

    $user = User::where('email', 'admin@calzados.mall.local')->firstOrFail();
    $category = Category::where('slug', 'calzado-deportivo')->firstOrFail();
    $colorAttr = Attribute::where('name', 'Color')->firstOrFail();
    $colorBlue = AttributeValue::where('attribute_id', $colorAttr->id)->where('value', 'Azul')->firstOrFail();

    $product = Product::create([
        'id' => (string) Str::uuid(),
        'name' => 'Producto Preexistente',
        'slug' => 'producto-preexistente-' . uniqid(),
        'base_price' => 50.00,
        'category_id' => $category->id,
        'is_active' => true,
    ]);

    ProductVariant::create([
        'product_id' => $product->id,
        'sku' => 'SKU-DUPLICADO-TEST',
        'price' => 50.00,
        'stock' => 5,
        'is_active' => true,
    ]);

    $jwtSecret = env('JWT_SECRET', config('jwt.secret', config('app.key')));
    $token = generateCatalogTestJwt([
        'iss' => 'https://api.mall.local',
        'sub' => $user->id,
        'tenant_id' => TEST_TENANT_UUID,
        'role' => 'owner',
        'iat' => time(),
        'exp' => time() + 3600,
    ], (string) $jwtSecret);

    $payload = [
        'name' => 'Nuevo Calzado en Conflicto',
        'base_price' => 70.00,
        'category_id' => $category->id,
        'variants' => [
            [
                'sku' => 'SKU-DUPLICADO-TEST',
                'stock' => 12,
                'attribute_value_ids' => [
                    $colorBlue->id,
                ],
            ],
        ],
    ];

    $response = $this->withHeaders([
        'Host' => TEST_HOST,
        'X-Tenant-Domain' => TEST_HOST,
        'X-Tenant-ID' => TEST_TENANT_UUID,
        'Authorization' => "Bearer {$token}",
    ])->postJson('/api/v1/products', $payload);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['variants.0.sku']);
});

it('rechaza la creación cuando el inventario inicial es negativo (RN-E04-02.3)', function () {
    DB::statement("SET search_path TO \"" . TEST_SCHEMA . "\", public;");

    $user = User::where('email', 'admin@calzados.mall.local')->firstOrFail();
    $category = Category::where('slug', 'calzado-deportivo')->firstOrFail();
    $sizeAttr = Attribute::where('name', 'Talla')->firstOrFail();
    $size42 = AttributeValue::where('attribute_id', $sizeAttr->id)->where('value', '42')->firstOrFail();

    $jwtSecret = env('JWT_SECRET', config('jwt.secret', config('app.key')));
    $token = generateCatalogTestJwt([
        'iss' => 'https://api.mall.local',
        'sub' => $user->id,
        'tenant_id' => TEST_TENANT_UUID,
        'role' => 'owner',
        'iat' => time(),
        'exp' => time() + 3600,
    ], (string) $jwtSecret);

    $payload = [
        'name' => 'Calzado Inválido Stock',
        'base_price' => 120.00,
        'category_id' => $category->id,
        'variants' => [
            [
                'sku' => 'STOCK-NEG-TEST',
                'stock' => -5,
                'attribute_value_ids' => [
                    $size42->id,
                ],
            ],
        ],
    ];

    $response = $this->withHeaders([
        'Host' => TEST_HOST,
        'X-Tenant-Domain' => TEST_HOST,
        'X-Tenant-ID' => TEST_TENANT_UUID,
        'Authorization' => "Bearer {$token}",
    ])->postJson('/api/v1/products', $payload);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['variants.0.stock']);
});

it('rechaza la creación si se envían SKUs duplicados dentro del mismo payload', function () {
    DB::statement("SET search_path TO \"" . TEST_SCHEMA . "\", public;");

    $user = User::where('email', 'admin@calzados.mall.local')->firstOrFail();
    $category = Category::where('slug', 'calzado-deportivo')->firstOrFail();
    $colorAttr = Attribute::where('name', 'Color')->firstOrFail();
    $colorRed = AttributeValue::where('attribute_id', $colorAttr->id)->where('value', 'Rojo')->firstOrFail();
    $colorBlue = AttributeValue::where('attribute_id', $colorAttr->id)->where('value', 'Azul')->firstOrFail();

    $jwtSecret = env('JWT_SECRET', config('jwt.secret', config('app.key')));
    $token = generateCatalogTestJwt([
        'iss' => 'https://api.mall.local',
        'sub' => $user->id,
        'tenant_id' => TEST_TENANT_UUID,
        'role' => 'owner',
        'iat' => time(),
        'exp' => time() + 3600,
    ], (string) $jwtSecret);

    $payload = [
        'name' => 'Calzado Payload Conflicto',
        'base_price' => 110.00,
        'category_id' => $category->id,
        'variants' => [
            [
                'sku' => 'SKU-REPETIDO-PAYLOAD',
                'stock' => 10,
                'attribute_value_ids' => [
                    $colorRed->id,
                ],
            ],
            [
                'sku' => 'SKU-REPETIDO-PAYLOAD',
                'stock' => 5,
                'attribute_value_ids' => [
                    $colorBlue->id,
                ],
            ],
        ],
    ];

    $response = $this->withHeaders([
        'Host' => TEST_HOST,
        'X-Tenant-Domain' => TEST_HOST,
        'X-Tenant-ID' => TEST_TENANT_UUID,
        'Authorization' => "Bearer {$token}",
    ])->postJson('/api/v1/products', $payload);

    $response->assertStatus(422);
});