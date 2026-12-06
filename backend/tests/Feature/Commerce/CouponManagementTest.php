<?php

use Tests\TestCase;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/*
- Suite de Pruebas Automatizadas: Parametrización y Gobierno de Cupones (US-E07-01 / CU-E07-01)
- Ecosistema Multi-Tenant Bi-Nivel (Comunidad -> Tienda)
 */
uses(TestCase::class);

const TEST_TENANT_UUID = '00000000-0000-0000-0000-000000000099';
const TEST_HOST = 'sandbox.test.mall.local';

/**
- Función auxiliar para codificar Base64Url según el estándar RFC 7515.
 */
function base64UrlEncodeCoupon(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

/**
- Generador nativo de JWT firmado con HMAC-SHA256 para el sandbox multi-tenant.
 */
function generateCouponTestJwt(string $userUuid, string $tenantUuid, string $secret, string $role = 'owner'): string
{
    $header = ['typ' => 'JWT', 'alg' => 'HS256'];
    $payload = [
        'iss' => 'https://api.mall.local',
        'sub' => $userUuid,
        'tenant_id' => $tenantUuid,
        'community_id' => 1,
        'role' => $role,
        'iat' => time(),
        'exp' => time() + 3600,
    ];

    $encodedHeader = base64UrlEncodeCoupon((string) json_encode($header));
    $encodedPayload = base64UrlEncodeCoupon((string) json_encode($payload));
    $signature = hash_hmac('sha256', "{$encodedHeader}.{$encodedPayload}", $secret, true);
    $encodedSignature = base64UrlEncodeCoupon($signature);

    return "{$encodedHeader}.{$encodedPayload}.{$encodedSignature}";
}

beforeEach(function () {
    /** @var TestCase $this */
    $this->tenantUuid = TEST_TENANT_UUID;
    $this->schemaName = "tenant_{$this->tenantUuid}";
    $this->domain = TEST_HOST;

    // 1. Asegurar esquema sandbox
    DB::statement("CREATE SCHEMA IF NOT EXISTS \"{$this->schemaName}\";");

    // 2. Conmutar search_path al esquema del tenant
    DB::statement("SET search_path TO \"{$this->schemaName}\", public;");

    // 3. Crear tablas físicas en el esquema sandbox
    DB::statement("
        CREATE TABLE IF NOT EXISTS \"{$this->schemaName}\".users (
            id UUID PRIMARY KEY,
            name VARCHAR(255) NOT NULL,
            email VARCHAR(255) NOT NULL UNIQUE,
            password VARCHAR(255) NOT NULL,
            role VARCHAR(50) DEFAULT 'owner',
            created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
        );
    ");

    DB::statement("
        CREATE TABLE IF NOT EXISTS \"{$this->schemaName}\".coupons (
            id BIGSERIAL PRIMARY KEY,
            code VARCHAR(50) NOT NULL UNIQUE,
            type VARCHAR(20) NOT NULL,
            value NUMERIC(12, 4) NOT NULL,
            min_purchase_amount NUMERIC(12, 4) DEFAULT 0.0000,
            usage_limit_global INTEGER NULL,
            usage_limit_per_user INTEGER DEFAULT 1,
            times_used INTEGER DEFAULT 0,
            status VARCHAR(20) DEFAULT 'active',
            starts_at TIMESTAMP WITH TIME ZONE NULL,
            expires_at TIMESTAMP WITH TIME ZONE NOT NULL,
            created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
        );
    ");

    // 4. Limpieza de tablas del sandbox (AQUÍ ESTÁ LA CORRECCIÓN CLAVE)
    DB::statement("TRUNCATE TABLE \"{$this->schemaName}\".coupons RESTART IDENTITY CASCADE;");
    DB::statement("TRUNCATE TABLE \"{$this->schemaName}\".users CASCADE;");

    // 5. Resolución de clave secreta del JWT
    $this->jwtSecret = env('JWT_SECRET', config('jwt.secret', config('app.key')));

    // 6. Sembrar usuario de prueba autenticado
    $this->userUuid = (string) Str::uuid();
    User::create([
        'id' => $this->userUuid,
        'name' => 'Admin Comercio Sandbox',
        'email' => 'admin@sandbox.mall.local',
        'password' => Hash::make('Secret123!'),
        'role' => 'owner',
    ]);

    // 7. Asegurar comunidad sandbox para el modelo bi-nivel
    $community = DB::table('tenancy.communities')->where('domain', 'sandbox.mall.local')->first()
        ?? DB::table('tenancy.communities')->first();

    if (!$community) {
        $communityId = DB::table('tenancy.communities')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => 'Comunidad Sandbox',
            'slug' => 'sandbox-comunidad',
            'domain' => 'sandbox.mall.local',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    } else {
        $communityId = $community->id;
    }

    // 8. Asegurar tenant sandbox vinculado a la comunidad
    $tenant = DB::table('tenancy.tenants')->where('uuid', $this->tenantUuid)->first();
    if (!$tenant) {
        $tenantId = DB::table('tenancy.tenants')->insertGetId([
            'uuid' => $this->tenantUuid,
            'community_id' => $communityId,
            'name' => 'Tienda Sandbox Pruebas',
            'slug' => 'sandbox-tienda',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    } else {
        $tenantId = $tenant->id;
        DB::table('tenancy.tenants')->where('id', $tenantId)->update([
            'community_id' => $communityId,
            'status' => 'active',
        ]);
    }

    // 9. Asegurar dominio asignado al tenant
    $domain = DB::table('tenancy.domains')->where('domain', $this->domain)->first();
    if (!$domain) {
        DB::table('tenancy.domains')->insert([
            'tenant_id' => $tenantId,
            'domain' => $this->domain,
            'is_primary' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    } else {
        DB::table('tenancy.domains')->where('id', $domain->id)->update([
            'tenant_id' => $tenantId,
        ]);
    }

    // 10. Limpiar caché en Redis del dominio
    try {
        Redis::del("tenant_domain:{$this->domain}");
    } catch (\Throwable $e) {
        // Continuar si Redis opera de forma volátil
    }

    // Restablecer search_path para las aserciones
    DB::statement("SET search_path TO \"{$this->schemaName}\", public;");
});

afterEach(function () {
    DB::statement('SET search_path TO public;');
});

test('comerciante crea exitosamente un cupón de descuento porcentual con código en mayúsculas', function () {
    $token = generateCouponTestJwt($this->userUuid, $this->tenantUuid, $this->jwtSecret, 'owner');

    $payload = [
        'code' => ' promo10 ',
        'type' => 'percentage',
        'value' => 10.00,
        'min_purchase_amount' => 50.00,
        'usage_limit_global' => 100,
        'usage_limit_per_user' => 1,
        'starts_at' => now()->toIso8601String(),
        'expires_at' => now()->addDays(30)->toIso8601String(),
    ];

    $response = $this->withHeaders([
        'Host' => $this->domain,
        'X-Tenant-Domain' => $this->domain,
        'Authorization' => 'Bearer ' . $token,
        'Accept' => 'application/json',
    ])->postJson("http://{$this->domain}/api/v1/admin/coupons", $payload);

    $response->assertStatus(201)
        ->assertJsonPath('data.code', 'PROMO10')
        ->assertJsonPath('data.type', 'percentage')
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.times_used', 0);

    DB::statement("SET search_path TO \"{$this->schemaName}\", public;");
    $this->assertDatabaseHas('coupons', [
        'code' => 'PROMO10',
        'type' => 'percentage',
        'status' => 'active',
    ]);
});

test('comerciante crea exitosamente un cupón de monto fijo con precisión numérica', function () {
    $token = generateCouponTestJwt($this->userUuid, $this->tenantUuid, $this->jwtSecret, 'owner');

    $payload = [
        'code' => 'REBAJA5',
        'type' => 'fixed_amount',
        'value' => 5.0000,
        'min_purchase_amount' => 20.0000,
        'usage_limit_global' => 50,
        'usage_limit_per_user' => 2,
        'starts_at' => now()->toIso8601String(),
        'expires_at' => now()->addDays(15)->toIso8601String(),
    ];

    $response = $this->withHeaders([
        'Host' => $this->domain,
        'X-Tenant-Domain' => $this->domain,
        'Authorization' => 'Bearer ' . $token,
        'Accept' => 'application/json',
    ])->postJson("http://{$this->domain}/api/v1/admin/coupons", $payload);

    $response->assertStatus(201)
        ->assertJsonPath('data.code', 'REBAJA5')
        ->assertJsonPath('data.type', 'fixed_amount')
        // Validamos contra 4 decimales como se espera en la BD
        ->assertJsonPath('data.value', '5.0000');
});

test('rechaza la creación de un cupón duplicado dentro de la misma tienda según regla RN-E07-01.1', function () {
    $token = generateCouponTestJwt($this->userUuid, $this->tenantUuid, $this->jwtSecret, 'owner');

    DB::statement("SET search_path TO \"{$this->schemaName}\", public;");
    DB::table('coupons')->insert([
        'code' => 'PROMO10',
        'type' => 'percentage',
        'value' => 10.0000,
        'min_purchase_amount' => 30.0000,
        'status' => 'active',
        'expires_at' => now()->addDays(20),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $payload = [
        'code' => ' promo10 ',
        'type' => 'percentage',
        'value' => 15.00,
        'expires_at' => now()->addDays(10)->toIso8601String(),
    ];

    $response = $this->withHeaders([
        'Host' => $this->domain,
        'X-Tenant-Domain' => $this->domain,
        'Authorization' => 'Bearer ' . $token,
        'Accept' => 'application/json',
    ])->postJson("http://{$this->domain}/api/v1/admin/coupons", $payload);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['code']);
});

test('rechaza cupones con fecha de expiración pasada según regla RN-E07-01.2', function () {
    $token = generateCouponTestJwt($this->userUuid, $this->tenantUuid, $this->jwtSecret, 'owner');

    $payload = [
        'code' => 'EXPIRED',
        'type' => 'percentage',
        'value' => 20.00,
        'expires_at' => now()->subDay()->toIso8601String(),
    ];

    $response = $this->withHeaders([
        'Host' => $this->domain,
        'X-Tenant-Domain' => $this->domain,
        'Authorization' => 'Bearer ' . $token,
        'Accept' => 'application/json',
    ])->postJson("http://{$this->domain}/api/v1/admin/coupons", $payload);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['expires_at']);
});

test('rechaza cupón de tipo porcentaje con valor mayor a 100', function () {
    $token = generateCouponTestJwt($this->userUuid, $this->tenantUuid, $this->jwtSecret, 'owner');

    $payload = [
        'code' => 'INVALIDPCT',
        'type' => 'percentage',
        'value' => 150.00,
        'expires_at' => now()->addDays(5)->toIso8601String(),
    ];

    $response = $this->withHeaders([
        'Host' => $this->domain,
        'X-Tenant-Domain' => $this->domain,
        'Authorization' => 'Bearer ' . $token,
        'Accept' => 'application/json',
    ])->postJson("http://{$this->domain}/api/v1/admin/coupons", $payload);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['value']);
});