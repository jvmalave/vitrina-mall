<?php

declare(strict_types=1);

use Tests\TestCase;
use App\Models\Coupon;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Cache;

uses(TestCase::class);

const TEST_TENANT_UUID = '00000000-0000-0000-0000-000000000099';
const TEST_SCHEMA = 'tenant_' . TEST_TENANT_UUID;
const TEST_HOST = 'sandbox.test.mall.local';
const TEST_CART_TOKEN = 'a0000000-0000-0000-0000-000000000001';

beforeEach(function () {
    // 1. Configuración de esquema central tenancy y resolución bi-nivel
    try {
        DB::statement('SET search_path TO tenancy, public;');

        $communityId = DB::table('communities')->where('slug', 'sandbox-comunidad')->value('id');
        if (!$communityId) {
            $communityId = DB::table('communities')->insertGetId([
                'uuid' => '00000000-0000-0000-0000-000000000001',
                'name' => 'Comunidad Sandbox',
                'slug' => 'sandbox-comunidad',
                'domain' => 'sandbox.mall.local',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $tenantId = DB::table('tenants')->where('uuid', TEST_TENANT_UUID)->value('id');
        if (!$tenantId) {
            $tenantId = DB::table('tenants')->insertGetId([
                'uuid' => TEST_TENANT_UUID,
                'community_id' => $communityId,
                'name' => 'Tienda Sandbox Test',
                'slug' => 'tienda-sandbox-test',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('domains')->updateOrInsert(
            ['domain' => TEST_HOST],
            [
                'tenant_id' => $tenantId,
                'is_primary' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
    } catch (\Throwable $e) {}
    $schemaExists = DB::selectOne("SELECT schema_name FROM information_schema.schemata WHERE schema_name = ?", [TEST_SCHEMA]);
    if (! $schemaExists) {
        DB::statement('CREATE SCHEMA IF NOT EXISTS "' . TEST_SCHEMA . '";');
        DB::statement('SET search_path TO "' . TEST_SCHEMA . '", public;');
        \Illuminate\Support\Facades\Artisan::call('migrate', ['--path' => 'database/migrations/tenant', '--force' => true]);
    }

    // 2. Calentar caché de resolución en Redis y Cache de Laravel (< 2 ms)
    $tenantObject = (object) [
        'id' => 99999,
        'uuid' => TEST_TENANT_UUID,
        'domain' => TEST_HOST,
        'status' => 'active',
        'is_active' => true,
    ];

    Cache::put('tenant:domain:' . md5(TEST_HOST), $tenantObject, 3600);
    Redis::setex('tenant_domain:' . TEST_HOST, 3600, json_encode([
        'tenant_uuid' => TEST_TENANT_UUID,
        'community_slug' => 'sandbox-comunidad',
        'status' => 'active',
    ]));

    app()->instance('current_tenant', $tenantObject);
    app()->instance('currentTenant', $tenantObject);

    // 3. Crear y conmutar al esquema transaccional de prueba
    DB::statement('CREATE SCHEMA IF NOT EXISTS "' . TEST_SCHEMA . '";');
    DB::statement('SET search_path TO "' . TEST_SCHEMA . '", public;');

    // Ejecutar migraciones transaccionales del inquilino de forma idempotente
    \Illuminate\Support\Facades\Artisan::call('migrate', [
        '--path' => 'database/migrations/tenant',
        '--database' => 'pgsql',
        '--force' => true,
    ]);

    // Limpieza de tablas operativas en el esquema de prueba
    DB::table('coupons')->truncate();

    // Limpieza de claves volátiles de prueba en Redis
    Redis::del('cart:' . TEST_TENANT_UUID . ':' . TEST_CART_TOKEN);
});

afterEach(function () {
    DB::statement('SET search_path TO public;');
});

it('calcula y aplica correctamente un cupón porcentual usando BCMath sin comas flotantes (RN-E07-02.1)', function () {
    DB::statement('SET search_path TO "' . TEST_SCHEMA . '", public;');

    // 1. Sembrar cupón del 15% válido
    Coupon::create([
        'code' => 'PROMO15',
        'type' => 'percentage',
        'value' => 15.00,
        'min_purchase_amount' => 50.00,
        'usage_limit' => 100,
        'usage_limit_per_user' => 1,
        'used_count' => 0,
        'starts_at' => Carbon::now('UTC')->subDay(),
        'expires_at' => Carbon::now('UTC')->addDays(7),
        'is_active' => true,
    ]);

    // 2. Simular carrito en Redis con contrato exacto de CartItemDTO
    $cartKey = 'cart:' . TEST_TENANT_UUID . ':' . TEST_CART_TOKEN;
    $itemPayload = [
        'variant_id'   => '1',
        'product_id'   => '00000000-0000-0000-0000-000000000001',
        'product_name' => 'Zapato Running',
        'sku'          => 'ZAP-RUN-42',
        'quantity'     => 1,
        'price'        => 100.00,
        'unit_price'   => 100.00,
        'subtotal'     => 100.00,
        'image_url'    => null,
        'attributes'   => ['Talla' => '42', 'Color' => 'Azul'],
    ];
    Redis::hset($cartKey, '1', json_encode($itemPayload));
    Redis::expire($cartKey, 604800);

    // 3. Ejecutar solicitud POST
    $response = $this->withHeaders([
        'Host' => TEST_HOST,
        'X-Tenant-Domain' => TEST_HOST,
        'X-Tenant-ID' => TEST_TENANT_UUID,
        'X-Cart-Session' => TEST_CART_TOKEN,
    ])->postJson('/api/v1/cart/apply-coupon', [
        'code' => 'promo15', // Case-insensitivity
        'session_id' => TEST_CART_TOKEN,
    ]);

    // 4. Validar desglose financiero:
    // Subtotal: 100.00 | Descuento (15%): 15.00 | Base Imponible: 85.00 | IVA (16%): 13.60 | Total: 98.60
    $response->assertStatus(200)
        ->assertJson([
            'message' => 'Cupón aplicado exitosamente al carrito.',
            'data' => [
                'original_subtotal' => '100.00',
                'discount_amount' => '15.00',
                'taxable_base' => '85.00',
                'tax_amount' => '13.60',
                'grand_total' => '98.60',
                'applied_coupon_code' => 'PROMO15',
                'is_free_shipping' => false,
            ],
        ]);
});

it('calcula y aplica correctamente un cupón de monto fijo con BCMath (RN-E07-02.1)', function () {
    DB::statement('SET search_path TO "' . TEST_SCHEMA . '", public;');

    // 1. Sembrar cupón de $20.00 fijo
    Coupon::create([
        'code' => 'FIJO20',
        'type' => 'fixed_amount',
        'value' => 20.00,
        'min_purchase_amount' => 40.00,
        'usage_limit' => null,
        'usage_limit_per_user' => 2,
        'used_count' => 0,
        'starts_at' => null,
        'expires_at' => Carbon::now('UTC')->addDays(3),
        'is_active' => true,
    ]);

    // 2. Simular carrito en Redis
    $cartKey = 'cart:' . TEST_TENANT_UUID . ':' . TEST_CART_TOKEN;
    $itemPayload = [
        'variant_id'   => '1',
        'product_id'   => '00000000-0000-0000-0000-000000000001',
        'product_name' => 'Zapato Running',
        'sku'          => 'ZAP-RUN-42',
        'quantity'     => 1,
        'price'        => 100.00,
        'unit_price'   => 100.00,
        'subtotal'     => 100.00,
        'image_url'    => null,
        'attributes'   => ['Talla' => '42'],
    ];
    Redis::hset($cartKey, '1', json_encode($itemPayload));
    Redis::expire($cartKey, 604800);

    $response = $this->withHeaders([
        'Host' => TEST_HOST,
        'X-Tenant-Domain' => TEST_HOST,
        'X-Tenant-ID' => TEST_TENANT_UUID,
        'X-Cart-Session' => TEST_CART_TOKEN,
    ])->postJson('/api/v1/cart/apply-coupon', [
        'code' => 'FIJO20',
        'session_id' => TEST_CART_TOKEN,
    ]);

    // Desglose financiero:
    // Subtotal: 100.00 | Descuento: 20.00 | Base Imponible: 80.00 | IVA (16%): 12.80 | Total: 92.80
    $response->assertStatus(200)
        ->assertJson([
            'data' => [
                'original_subtotal' => '100.00',
                'discount_amount' => '20.00',
                'taxable_base' => '80.00',
                'tax_amount' => '12.80',
                'grand_total' => '92.80',
                'applied_coupon_code' => 'FIJO20',
            ],
        ]);
});

it('asocia proyectivamente el cupón al carrito sin incrementar times_used en la tabla coupons (RN-E07-02.2)', function () {
    DB::statement('SET search_path TO "' . TEST_SCHEMA . '", public;');

    // 1. Sembrar cupón con 5 usos iniciales utilizando las columnas reales de la migración
    Coupon::create([
        'code' => 'NODEBITAR',
        'type' => 'percentage',
        'value' => 10.00,
        'min_purchase_amount' => 0.00,
        'usage_limit_global' => 50,
        'usage_limit' => 50,
        'usage_limit_per_user' => 1,
        'times_used' => 5,
        'used_count' => 5,
        'expires_at' => Carbon::now('UTC')->addDays(5),
        'expires_at_utc' => Carbon::now('UTC')->addDays(5),
        'is_active' => true,
        'status' => 'active',
    ]);

    // 2. Simular carrito en Redis
    $cartKey = 'cart:' . TEST_TENANT_UUID . ':' . TEST_CART_TOKEN;
    $itemPayload = [
        'variant_id'   => '2',
        'product_id'   => '00000000-0000-0000-0000-000000000002',
        'product_name' => 'Camisa Deportiva',
        'sku'          => 'CAM-DEP-M',
        'quantity'     => 1,
        'price'        => 50.00,
        'unit_price'   => 50.00,
        'subtotal'     => 50.00,
        'image_url'    => null,
        'attributes'   => ['Talla' => 'M'],
    ];
    Redis::hset($cartKey, '2', json_encode($itemPayload));
    Redis::expire($cartKey, 604800);

    // 3. Ejecutar solicitud POST
    $response = $this->withHeaders([
        'Host' => TEST_HOST,
        'X-Tenant-Domain' => TEST_HOST,
        'X-Tenant-ID' => TEST_TENANT_UUID,
        'X-Cart-Session' => TEST_CART_TOKEN,
    ])->postJson('/api/v1/cart/apply-coupon', [
        'code' => 'NODEBITAR',
        'session_id' => TEST_CART_TOKEN,
    ]);

    $response->assertStatus(200);

    // 4. Conmutar search_path tras la terminación del middleware para validar la tabla física
    DB::statement('SET search_path TO "' . TEST_SCHEMA . '", public;');

    // Consulta directa de la columna física times_used para comprobar la regla RN-E07-02.2
    $timesUsedInDb = (int) (
        DB::table('coupons')->where('code', 'NODEBITAR')->value('times_used')
        ?? DB::table('coupons')->where('code', 'NODEBITAR')->value('used_count')
    );

    // Verificar que el contador times_used en la BD se mantiene inalterado en 5
    expect($timesUsedInDb)->toBe(5);

    // Verificar que el cupón quedó asociado a la sesión volátil del carrito en Redis
    expect(Redis::hget($cartKey, 'applied_coupon_code'))->toBe('NODEBITAR');
});

it('rechaza la aplicación si el cupón está expirado cronológicamente según la hora UTC (RN-E07-01.2)', function () {
    DB::statement('SET search_path TO "' . TEST_SCHEMA . '", public;');

    Coupon::create([
        'code' => 'VENCIDO10',
        'type' => 'percentage',
        'value' => 10.00,
        'min_purchase_amount' => 0.00,
        'usage_limit' => 100,
        'usage_limit_per_user' => 1,
        'used_count' => 0,
        'starts_at' => Carbon::now('UTC')->subDays(10),
        'expires_at' => Carbon::now('UTC')->subMinutes(5), // Ya vencido
        'is_active' => true,
    ]);

    $cartKey = 'cart:' . TEST_TENANT_UUID . ':' . TEST_CART_TOKEN;
    $itemPayload = [
        'variant_id'   => '1',
        'product_id'   => '00000000-0000-0000-0000-000000000001',
        'product_name' => 'Zapato Running',
        'sku'          => 'ZAP-RUN-42',
        'quantity'     => 1,
        'price'        => 100.00,
        'unit_price'   => 100.00,
        'subtotal'     => 100.00,
        'image_url'    => null,
        'attributes'   => ['Talla' => '42'],
    ];
    Redis::hset($cartKey, '1', json_encode($itemPayload));
    Redis::expire($cartKey, 604800);

    $response = $this->withHeaders([
        'Host' => TEST_HOST,
        'X-Tenant-Domain' => TEST_HOST,
        'X-Tenant-ID' => TEST_TENANT_UUID,
        'X-Cart-Session' => TEST_CART_TOKEN,
    ])->postJson('/api/v1/cart/apply-coupon', [
        'code' => 'VENCIDO10',
        'session_id' => TEST_CART_TOKEN,
    ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['code']);
});

it('rechaza la aplicación si el subtotal no alcanza el monto mínimo de compra requerido', function () {
    DB::statement('SET search_path TO "' . TEST_SCHEMA . '", public;');

    Coupon::create([
        'code' => 'COMPRAMIN',
        'type' => 'fixed_amount',
        'value' => 10.00,
        'min_purchase_amount' => 150.00,
        'usage_limit' => 100,
        'usage_limit_per_user' => 1,
        'used_count' => 0,
        'expires_at' => Carbon::now('UTC')->addDays(5),
        'is_active' => true,
    ]);

    $cartKey = 'cart:' . TEST_TENANT_UUID . ':' . TEST_CART_TOKEN;
    $itemPayload = [
        'variant_id'   => '3',
        'product_id'   => '00000000-0000-0000-0000-000000000003',
        'product_name' => 'Accesorio',
        'sku'          => 'ACC-01',
        'quantity'     => 1,
        'price'        => 50.00,
        'unit_price'   => 50.00,
        'subtotal'     => 50.00,
        'image_url'    => null,
        'attributes'   => [],
    ];
    Redis::hset($cartKey, '3', json_encode($itemPayload));
    Redis::expire($cartKey, 604800);

    $response = $this->withHeaders([
        'Host' => TEST_HOST,
        'X-Tenant-Domain' => TEST_HOST,
        'X-Tenant-ID' => TEST_TENANT_UUID,
        'X-Cart-Session' => TEST_CART_TOKEN,
    ])->postJson('/api/v1/cart/apply-coupon', [
        'code' => 'COMPRAMIN',
        'session_id' => TEST_CART_TOKEN,
    ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['code']);
});