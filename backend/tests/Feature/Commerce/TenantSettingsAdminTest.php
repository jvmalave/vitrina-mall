<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

const SETTINGS_PRO_UUID = '8ae1f717-04e0-4b36-9474-e8044f1fbbc1';
const SETTINGS_PRO_HOST = 'calzados.elencantado.mall.local';
const SETTINGS_PRO_SCHEMA = 'tenant_8ae1f717-04e0-4b36-9474-e8044f1fbbc1';

const SETTINGS_BASIC_UUID = '01a1db8f-854c-735a-aa6d-78a3088e46a0';
const SETTINGS_BASIC_HOST = 'dulceriadulcebocado.sebucan.mall.local';
const SETTINGS_BASIC_SCHEMA = 'tenant_01a1db8f-854c-735a-aa6d-78a3088e46a0';

function base64UrlEncodeSettings(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function ensureSettingsTenantsProvisioned(): void
{
    $communityId = DB::table('tenancy.communities')->value('id');
    if (! $communityId) {
        $communityId = DB::table('tenancy.communities')->insertGetId([
            'uuid'       => (string) Str::uuid(),
            'name'       => 'Comunidad El Encantado',
            'slug'       => 'el-encantado',
            'status'     => 'active',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
    }

    $proPlanId = DB::table('tenancy.plans')->where('level', 2)->value('id')
        ?: DB::table('tenancy.plans')->insertGetId([
            'name'                    => 'Pro',
            'slug'                    => 'pro',
            'level'                   => 2,
            'monthly_price'           => '29.00',
            'allows_payment_gateways' => true,
            'is_active'               => true,
            'created_at'              => now('UTC'),
            'updated_at'              => now('UTC'),
        ]);

    $basicPlanId = DB::table('tenancy.plans')->where('level', 1)->value('id')
        ?: DB::table('tenancy.plans')->insertGetId([
            'name'                    => 'Single',
            'slug'                    => 'single',
            'level'                   => 1,
            'monthly_price'           => '0.00',
            'allows_payment_gateways' => false,
            'is_active'               => true,
            'created_at'              => now('UTC'),
            'updated_at'              => now('UTC'),
        ]);

    $tenants = [
        [SETTINGS_PRO_UUID, SETTINGS_PRO_SCHEMA, SETTINGS_PRO_HOST, 'Calzados El Encantado', 'calzados-el-encantado', $proPlanId],
        [SETTINGS_BASIC_UUID, SETTINGS_BASIC_SCHEMA, SETTINGS_BASIC_HOST, 'Dulcería Dulce Bocado', 'dulceria-dulce-bocado', $basicPlanId],
    ];

    foreach ($tenants as [$uuid, $schema, $host, $name, $slug, $planId]) {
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
                'plan_id'      => $planId,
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
    }
}

function buildSettingsJwtForTenant(string $schema, string $tenantUuid, string $role = 'owner'): string
{
    ensureSettingsTenantsProvisioned();
    DB::statement(sprintf('SET search_path TO "%s", public;', $schema));
    $user = User::query()->where('role', $role)->whereNull('deleted_at')->first();

    if (! $user) {
        $userId = (string) Str::uuid();
        DB::table('users')->insert([
            'id' => $userId,
            'name' => 'Owner Test',
            'email' => "owner_{$role}@test.mall.local",
            'password' => bcrypt('password123'),
            'role' => $role,
            'is_active' => true,
            'must_change_password' => false,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $user = User::findOrFail($userId);
    }

    $userId = (string) $user->id;
    DB::statement('SET search_path TO public;');

    $secret = (string) (config('jwt.secret') ?: env('JWT_SECRET', 'super-secret-jwt-key-change-in-production'));
    $now = time();

    $header = ['typ' => 'JWT', 'alg' => 'HS256'];
    $payload = [
        'iss' => 'https://api.mall.local',
        'sub' => $userId,
        'tenant_id' => $tenantUuid,
        'role' => $role,
            'is_active' => true,
            'must_change_password' => false,
        'iat' => $now,
        'exp' => $now + 3600,
    ];

    $encodedHeader = base64UrlEncodeSettings((string) json_encode($header));
    $encodedPayload = base64UrlEncodeSettings((string) json_encode($payload));
    $signature = hash_hmac('sha256', "{$encodedHeader}.{$encodedPayload}", $secret, true);
    $encodedSignature = base64UrlEncodeSettings($signature);

    return "{$encodedHeader}.{$encodedPayload}.{$encodedSignature}";
}

it('permite al owner de una tienda en Plan Pro consultar y actualizar identidad, impuestos, Pago Móvil y pasarelas registrando auditoría WORM e invalidando Redis (CU-11 / RN-E03-01.2)', function () {
    $token = buildSettingsJwtForTenant(SETTINGS_PRO_SCHEMA, SETTINGS_PRO_UUID, 'owner');

    $getResponse = $this->withHeaders([
        'X-Tenant-Domain' => SETTINGS_PRO_HOST,
        'Authorization' => "Bearer {$token}",
    ])->getJson('/api/v1/admin/settings');

    $getResponse->assertStatus(200)
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.plan.level', 2)
        ->assertJsonPath('data.plan.allows_payment_gateways', true);

    $payload = [
        'name' => 'Calzados El Encantado',
        'tax_id' => 'J-40112233-9',
        'contact' => [
            'email' => 'admin@calzados.mall.local',
            'whatsapp_phone' => '+584122722086',
            'address' => 'Centro Comercial El Encantado, Nivel Terraza, Caracas',
        ],
        'branding' => [
            'primary_color' => '#1E3A8A',
            'secondary_color' => '#3B82F6',
            'logo_url' => null,
        ],
        'financial' => [
            'currency' => 'USD',
            'tax_rate' => 16.00,
        ],
        'payment_methods' => [
            'pago_movil' => [
                'enabled' => true,
                'bank_code' => '0134',
                'bank_name' => 'Banesco Banco Universal',
                'phone_number' => '04122722086',
                'id_number' => 'J-401122339',
            ],
            'gateways' => [
                'stripe' => [
                    'enabled' => true,
                    'public_key' => 'pk_test_calzados_123',
                    'secret_key' => 'sk_test_calzados_456',
                ],
                'mercadopago' => [
                    'enabled' => false,
                    'public_key' => '',
                    'access_token' => '',
                ],
                'paypal' => [
                    'enabled' => false,
                    'client_id' => '',
                    'secret_key' => '',
                ],
            ],
        ],
    ];

    $putResponse = $this->withHeaders([
        'X-Tenant-Domain' => SETTINGS_PRO_HOST,
        'Authorization' => "Bearer {$token}",
    ])->putJson('/api/v1/admin/settings', $payload);

    $putResponse->assertStatus(200)
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.tax_id', 'J-40112233-9')
        ->assertJsonPath('data.payment_methods.pago_movil.bank_code', '0134')
        ->assertJsonPath('data.payment_methods.gateways.stripe.enabled', true);

    // Verificar registro forense WORM en audit.trail_logs
    $auditExists = DB::table('audit.trail_logs')
        ->where('tenant_id', SETTINGS_PRO_UUID)
        ->where('action', 'TENANT_SETTINGS_UPDATED')
        ->exists();

    expect($auditExists)->toBeTrue();

    // Verificar refresco de caché en Redis
    $cachedDomain = Redis::get('tenant_domain:' . SETTINGS_PRO_HOST);
    expect($cachedDomain)->not->toBeNull();
});

it('bloquea con HTTP 422 la activación de pasarelas externas (Stripe/MP/PayPal) si la tienda opera bajo el Plan Básico Single, pero permite actualizar Pago Móvil', function () {
    $token = buildSettingsJwtForTenant(SETTINGS_BASIC_SCHEMA, SETTINGS_BASIC_UUID, 'owner');

    $invalidGatewayPayload = [
        'name' => 'Dulcería Dulce Bocado',
        'tax_id' => 'V-15618001-6',
        'contact' => [
            'email' => 'francyssmr@gmail.com',
            'whatsapp_phone' => '+584122722086',
            'address' => 'Sebucán, Caracas',
        ],
        'branding' => [
            'primary_color' => '#0F172A',
            'secondary_color' => '#D97706',
            'logo_url' => null,
        ],
        'financial' => [
            'currency' => 'USD',
            'tax_rate' => 16.00,
        ],
        'payment_methods' => [
            'pago_movil' => [
                'enabled' => true,
                'bank_code' => '0102',
                'bank_name' => 'Banco de Venezuela',
                'phone_number' => '04122722086',
                'id_number' => 'V-15618001',
            ],
            'gateways' => [
                'stripe' => [
                    'enabled' => true,
                    'public_key' => 'pk_test_unallowed',
                    'secret_key' => 'sk_test_unallowed',
                ],
            ],
        ],
    ];

    $rejected = $this->withHeaders([
        'X-Tenant-Domain' => SETTINGS_BASIC_HOST,
        'Authorization' => "Bearer {$token}",
    ])->putJson('/api/v1/admin/settings', $invalidGatewayPayload);

    $rejected->assertStatus(422)
        ->assertJsonValidationErrors(['payment_methods.gateways']);

    // Ahora enviamos con pasarelas deshabilitadas (exclusivo Pago Móvil en Plan Básico)
    $invalidGatewayPayload['payment_methods']['gateways']['stripe']['enabled'] = false;

    $accepted = $this->withHeaders([
        'X-Tenant-Domain' => SETTINGS_BASIC_HOST,
        'Authorization' => "Bearer {$token}",
    ])->putJson('/api/v1/admin/settings', $invalidGatewayPayload);

    $accepted->assertStatus(200)
        ->assertJsonPath('data.name', 'Dulcería Dulce Bocado')
        ->assertJsonPath('data.plan.level', 1)
        ->assertJsonPath('data.plan.allows_payment_gateways', false)
        ->assertJsonPath('data.payment_methods.pago_movil.enabled', true)
        ->assertJsonPath('data.payment_methods.gateways.stripe.enabled', false);
});

it('deniega con HTTP 403 Forbidden el acceso a la configuración administrativa a un operador con rol staff (RN-E05-01.1)', function () {
    $staffToken = buildSettingsJwtForTenant(SETTINGS_PRO_SCHEMA, SETTINGS_PRO_UUID, 'staff');

    $response = $this->withHeaders([
        'X-Tenant-Domain' => SETTINGS_PRO_HOST,
        'Authorization' => "Bearer {$staffToken}",
    ])->getJson('/api/v1/admin/settings');

    $response->assertStatus(403);
});
