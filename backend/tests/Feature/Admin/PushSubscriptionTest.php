<?php

declare(strict_types=1);

use App\Http\Middleware\JwtTenantGuard;
use App\Http\Middleware\TenantResolverMiddleware;
use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

uses(Tests\TestCase::class);

beforeEach(function (): void {
    $this->withoutMiddleware([
        TenantResolverMiddleware::class,
        JwtTenantGuard::class,
    ]);

    Config::set('webpush.vapid.public_key', 'BTestVapidPublicKey123456789');
    Config::set('webpush.vapid.private_key', 'TestVapidPrivateKey123456789');

    $this->tenantUuid = (string) Str::uuid();
    $this->schemaName = 'tenant_' . $this->tenantUuid;
    $this->ownerId = (string) Str::uuid();

    DB::statement("DROP SCHEMA IF EXISTS \"{$this->schemaName}\" CASCADE");
    DB::statement("CREATE SCHEMA \"{$this->schemaName}\"");
    DB::statement("SET search_path TO \"{$this->schemaName}\", public");

    DB::statement("
        CREATE TABLE \"{$this->schemaName}\".users (
            id uuid PRIMARY KEY,
            name varchar(255) NOT NULL,
            email varchar(255) NOT NULL,
            password varchar(255) NOT NULL,
            role varchar(30) NOT NULL DEFAULT 'owner',
            is_active boolean NOT NULL DEFAULT true,
            created_at timestamp(0) without time zone NULL,
            updated_at timestamp(0) without time zone NULL
        )
    ");

    DB::statement("
        CREATE TABLE \"{$this->schemaName}\".push_subscriptions (
            id bigserial PRIMARY KEY,
            user_id uuid NOT NULL REFERENCES \"{$this->schemaName}\".users(id) ON DELETE CASCADE,
            endpoint text NOT NULL,
            endpoint_hash varchar(64) NOT NULL UNIQUE,
            public_key varchar(255) NOT NULL,
            auth_token varchar(255) NOT NULL,
            content_encoding varchar(32) NOT NULL DEFAULT 'aes128gcm',
            device_label varchar(120) NULL,
            last_used_at timestamp(0) without time zone NULL,
            created_at timestamp(0) without time zone NULL,
            updated_at timestamp(0) without time zone NULL
        )
    ");

    DB::table('users')->insert([
        'id' => $this->ownerId,
        'name' => 'Owner Push Test',
        'email' => 'owner.push@test.local',
        'password' => Hash::make('Secret123!'),
        'role' => 'owner',
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->owner = User::findOrFail($this->ownerId);
});

afterEach(function (): void {
    DB::statement('SET search_path TO public');
    DB::statement("DROP SCHEMA IF EXISTS \"{$this->schemaName}\" CASCADE");
});

it('retorna la llave publica VAPID configurada', function (): void {
    $res = $this->actingAs($this->owner)->getJson('/api/v1/admin/push/vapid-public-key');

    $res->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('data.enabled', true)
        ->assertJsonPath('data.public_key', 'BTestVapidPublicKey123456789');
});

it('registra, consulta estado y elimina una suscripcion push del usuario', function (): void {
    $payload = [
        'endpoint' => 'https://fcm.googleapis.com/fcm/send/test-device-001',
        'keys' => [
            'p256dh' => 'BTestP256dhKeyValue',
            'auth' => 'TestAuthSecretValue',
        ],
        'device_label' => 'Android Chrome',
    ];

    $this->actingAs($this->owner)
        ->postJson('/api/v1/admin/push/subscribe', $payload)
        ->assertCreated()
        ->assertJsonPath('data.device_label', 'Android Chrome');

    expect(PushSubscription::count())->toBe(1);

    $this->actingAs($this->owner)
        ->getJson('/api/v1/admin/push/status')
        ->assertOk()
        ->assertJsonPath('data.subscribed_devices', 1);

    $this->actingAs($this->owner)
        ->postJson('/api/v1/admin/push/unsubscribe', ['endpoint' => $payload['endpoint']])
        ->assertOk()
        ->assertJsonPath('data.deleted', 1);

    expect(PushSubscription::count())->toBe(0);
});
