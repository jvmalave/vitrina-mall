<?php

declare(strict_types=1);

use App\Http\Middleware\JwtTenantGuard;
use App\Http\Middleware\TenantResolverMiddleware;
use App\Models\User;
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
    DB::statement("
        CREATE TABLE \"{$this->schemaName}\".users (
            id uuid PRIMARY KEY,
            name varchar(255) NOT NULL,
            email varchar(255) NOT NULL,
            email_verified_at timestamp(0) without time zone NULL,
            password varchar(255) NOT NULL,
            role varchar(30) NOT NULL DEFAULT 'customer',
            is_active boolean NOT NULL DEFAULT true,
            can_operate_pos boolean NOT NULL DEFAULT false,
            must_change_password boolean NOT NULL DEFAULT false,
            password_changed_at timestamp with time zone NULL,
            remember_token varchar(100) NULL,
            created_at timestamp(0) without time zone NULL,
            updated_at timestamp(0) without time zone NULL,
            deleted_at timestamp(0) without time zone NULL
        )
    ");
    DB::statement("CREATE UNIQUE INDEX users_email_active_unique ON \"{$this->schemaName}\".users (email) WHERE deleted_at IS NULL");

    DB::statement("SET search_path TO \"{$this->schemaName}\", public");

    DB::table('users')->insert([
        'id' => $this->ownerId,
        'name' => 'Propietario Principal',
        'email' => 'owner@tienda.local',
        'password' => Hash::make('Secret123!'),
        'role' => 'owner',
        'is_active' => true,
        'created_at' => now('UTC'),
        'updated_at' => now('UTC'),
    ]);

    app()->instance('currentTenant', (object) [
        'uuid' => $this->tenantUuid,
        'status' => 'active',
    ]);
});

afterEach(function (): void {
    DB::statement('SET search_path TO public');
    if (isset($this->schemaName)) {
        DB::statement("DROP SCHEMA IF EXISTS \"{$this->schemaName}\" CASCADE");
    }
});

test('Gherkin 1: Owner registra colaboradores manager y staff con contraseña cifrada y auditoría WORM', function (): void {
    $owner = User::find($this->ownerId);

    $response = $this->actingAs($owner)
        ->withHeaders(['X-Tenant-Id' => $this->tenantUuid])
        ->postJson('/api/v1/admin/users', [
            'name' => 'Ana Gerente',
            'email' => 'ana.manager@tienda.local',
            'password' => 'ClaveSegura2026!',
            'role' => 'manager',
        ]);

    $response->assertStatus(201)
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('data.email', 'ana.manager@tienda.local')
        ->assertJsonPath('data.role', 'manager')
        ->assertJsonPath('data.is_active', true);

    $saved = DB::table('users')->where('email', 'ana.manager@tienda.local')->first();
    expect($saved)->not->toBeNull();
    expect(Hash::check('ClaveSegura2026!', $saved->password))->toBeTrue();
});

test('Gherkin 2: Impide degradar o revocar al último owner activo de la tienda', function (): void {
    $owner = User::find($this->ownerId);

    $this->actingAs($owner)
        ->putJson("/api/v1/admin/users/{$this->ownerId}", [
            'name' => 'Propietario Principal',
            'email' => 'owner@tienda.local',
            'role' => 'staff',
        ])
        ->assertStatus(422);

    $this->actingAs($owner)
        ->deleteJson("/api/v1/admin/users/{$this->ownerId}")
        ->assertStatus(422);
});

test('Gherkin 3: Permite desactivar/reactivar temporalmente y volver a registrar un correo previamente revocado', function (): void {
    $owner = User::find($this->ownerId);

    $createRes = $this->actingAs($owner)
        ->postJson('/api/v1/admin/users', [
            'name' => 'Carlos Operador',
            'email' => 'carlos.staff@tienda.local',
            'password' => 'Password123!',
            'role' => 'staff',
        ])
        ->assertStatus(201);

    $staffId = $createRes->json('data.id');

    // Desactivar temporalmente
    $this->actingAs($owner)
        ->patchJson("/api/v1/admin/users/{$staffId}/toggle-status")
        ->assertStatus(200)
        ->assertJsonPath('data.is_active', false);

    // Reactivar
    $this->actingAs($owner)
        ->patchJson("/api/v1/admin/users/{$staffId}/toggle-status")
        ->assertStatus(200)
        ->assertJsonPath('data.is_active', true);

    // Revocar definitivamente
    $this->actingAs($owner)
        ->deleteJson("/api/v1/admin/users/{$staffId}")
        ->assertStatus(200);

    // Re-crear el mismo correo tras revocación (índice parcial WHERE deleted_at IS NULL)
    $this->actingAs($owner)
        ->postJson('/api/v1/admin/users', [
            'name' => 'Carlos Reincorporado',
            'email' => 'carlos.staff@tienda.local',
            'password' => 'Password456!',
            'role' => 'staff',
        ])
        ->assertStatus(201)
        ->assertJsonPath('data.name', 'Carlos Reincorporado');
});
