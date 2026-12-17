<?php

declare(strict_types=1);

use App\Http\Middleware\JwtTenantGuard;
use App\Http\Middleware\TenantResolverMiddleware;
use App\Models\User;
use App\Models\WebauthnCredential;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

uses(Tests\TestCase::class);

beforeEach(function (): void {
    $this->withoutMiddleware([
        TenantResolverMiddleware::class,
        JwtTenantGuard::class,
    ]);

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
            updated_at timestamp(0) without time zone NULL,
            deleted_at timestamp(0) without time zone NULL
        )
    ");

    DB::statement("
        CREATE TABLE \"{$this->schemaName}\".webauthn_credentials (
            id bigserial PRIMARY KEY,
            user_id uuid NOT NULL REFERENCES \"{$this->schemaName}\".users(id) ON DELETE CASCADE,
            credential_id varchar(512) NOT NULL UNIQUE,
            public_key text NOT NULL,
            sign_count bigint NOT NULL DEFAULT 0,
            device_label varchar(120) NULL,
            last_used_at timestamp(0) without time zone NULL,
            created_at timestamp(0) without time zone NULL,
            updated_at timestamp(0) without time zone NULL
        )
    ");

    DB::table('users')->insert([
        'id' => $this->ownerId,
        'name' => 'Owner Biometric Test',
        'email' => 'owner.bio@test.local',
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

it('genera opciones de registro WebAuthn con reto efimero para el usuario autenticado', function (): void {
    $res = $this->actingAs($this->owner)->postJson('/api/v1/auth/webauthn/register/options');

    $res->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonStructure([
            'data' => [
                'publicKey' => ['challenge', 'rp', 'user', 'pubKeyCredParams'],
            ],
        ]);
});

it('lista y elimina credenciales biometricas del usuario autenticado', function (): void {
    $cred = WebauthnCredential::create([
        'user_id' => $this->ownerId,
        'credential_id' => 'cred-test-001',
        'public_key' => '-----BEGIN PUBLIC KEY-----\nTEST\n-----END PUBLIC KEY-----',
        'sign_count' => 1,
        'device_label' => 'Pixel 9 Huella',
    ]);

    $this->actingAs($this->owner)
        ->getJson('/api/v1/auth/webauthn/credentials')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.device_label', 'Pixel 9 Huella');

    $this->actingAs($this->owner)
        ->deleteJson("/api/v1/auth/webauthn/credentials/{$cred->id}")
        ->assertOk()
        ->assertJsonPath('data.deleted', 1);

    expect(WebauthnCredential::count())->toBe(0);
});

it('genera opciones de login WebAuthn y rechaza un reto expirado o invalido', function (): void {
    $opt = $this->postJson('/api/v1/auth/webauthn/login/options', [
        'email' => 'owner.bio@test.local',
    ]);

    $opt->assertOk()
        ->assertJsonStructure([
            'data' => ['challenge_token', 'publicKey' => ['challenge']],
        ]);

    $this->postJson('/api/v1/auth/webauthn/login/verify', [
        'challenge_token' => 'token-inexistente',
        'id' => 'cred-inexistente',
        'clientDataJSON' => 'e30',
        'authenticatorData' => 'e30',
        'signature' => 'e30',
    ])->assertUnauthorized();
});
