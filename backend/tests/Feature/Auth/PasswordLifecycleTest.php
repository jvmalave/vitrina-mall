<?php

declare(strict_types=1);

use App\Jobs\Auth\SendPasswordChangePinEmailJob;
use App\Models\User;
use App\Services\Auth\PasswordPolicyService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    $this->withoutMiddleware([\App\Http\Middleware\TenantResolverMiddleware::class]);
    $this->tenantUuid = (string) Str::uuid();
    $this->schemaName = 'tenant_' . $this->tenantUuid;
    $this->host = 'seguridad-test.elencantado.mall.local';

    DB::statement("DROP SCHEMA IF EXISTS \"{$this->schemaName}\" CASCADE");
    DB::statement("CREATE SCHEMA \"{$this->schemaName}\"");
    DB::statement("
        CREATE TABLE \"{$this->schemaName}\".users (
            id uuid PRIMARY KEY,
            name varchar(255) NOT NULL,
            email varchar(255) NOT NULL,
            email_verified_at timestamp(0) without time zone NULL,
            password varchar(255) NOT NULL,
            role varchar(30) NOT NULL DEFAULT 'owner',
            is_active boolean NOT NULL DEFAULT true,
            must_change_password boolean NOT NULL DEFAULT false,
            password_changed_at timestamp with time zone NULL,
            remember_token varchar(100) NULL,
            created_at timestamp(0) without time zone NULL,
            updated_at timestamp(0) without time zone NULL,
            deleted_at timestamp(0) without time zone NULL
        )
    ");
    DB::statement("
        CREATE TABLE \"{$this->schemaName}\".password_reset_pins (
            id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
            user_id uuid NOT NULL REFERENCES \"{$this->schemaName}\".users(id) ON DELETE CASCADE,
            pin_hash varchar(255) NOT NULL,
            attempts smallint NOT NULL DEFAULT 0,
            expires_at timestamp with time zone NOT NULL,
            used_at timestamp with time zone NULL,
            created_at timestamp with time zone NOT NULL DEFAULT CURRENT_TIMESTAMP
        )
    ");

    DB::statement("SET search_path TO \"{$this->schemaName}\", public");

    app()->instance('currentTenant', (object) [
        'uuid'   => $this->tenantUuid,
        'name'   => 'Tienda Seguridad Test',
        'status' => 'active',
    ]);
    app()->instance('current_tenant', app('currentTenant'));
});

afterEach(function (): void {
    DB::statement('SET search_path TO public');
    if (isset($this->schemaName)) {
        DB::statement("DROP SCHEMA IF EXISTS \"{$this->schemaName}\" CASCADE");
    }
});

test('Gherkin 1: Valida política estricta de complejidad (6-10 chars, mayúscula, minúscula, número, *._- y distinta a la anterior)', function (): void {
    $policy = app(PasswordPolicyService::class);
    $currentHash = Hash::make('Init2026*');

    // Longitud menor a 6 o mayor a 10
    expect(fn () => $policy->validateOrFail('Ab1*x', $currentHash))->toThrow(InvalidArgumentException::class);
    expect(fn () => $policy->validateOrFail('Abcdef1234*', $currentHash))->toThrow(InvalidArgumentException::class);

    // Falta mayúscula, minúscula, número o símbolo permitido
    expect(fn () => $policy->validateOrFail('abcd123*', $currentHash))->toThrow(InvalidArgumentException::class);
    expect(fn () => $policy->validateOrFail('ABCD123*', $currentHash))->toThrow(InvalidArgumentException::class);
    expect(fn () => $policy->validateOrFail('Abcdefg*', $currentHash))->toThrow(InvalidArgumentException::class);
    expect(fn () => $policy->validateOrFail('Abcd1234', $currentHash))->toThrow(InvalidArgumentException::class);

    // Símbolo no permitido (!)
    expect(fn () => $policy->validateOrFail('Abcd123!', $currentHash))->toThrow(InvalidArgumentException::class);

    // Igual a la contraseña actual
    expect(fn () => $policy->validateOrFail('Init2026*', $currentHash))->toThrow(InvalidArgumentException::class);

    // Contraseña válida de 8 caracteres con símbolo permitido
    $policy->validateOrFail('Nova2026_', $currentHash);
    expect(true)->toBeTrue();
});

test('Gherkin 2: Bloquea endpoints con HTTP 403 MUST_CHANGE_PASSWORD hasta completar primer ingreso obligatorio', function (): void {
    $userId = (string) Str::uuid();
    DB::table('users')->insert([
        'id'                   => $userId,
        'name'                 => 'Owner Inicial',
        'email'                => 'owner.init@tienda.local',
        'password'             => Hash::make('Temp1234*'),
        'role'                 => 'owner',
        'is_active'            => true,
        'must_change_password' => true,
        'password_changed_at'  => null,
        'created_at'           => now('UTC'),
        'updated_at'           => now('UTC'),
    ]);

    $user = User::findOrFail($userId);
    $token = auth()->guard('api')->claims([
        'tenant_id' => $this->tenantUuid,
        'role'      => 'owner',
    ])->login($user);

    // Intentar acceder a endpoint de negocio estando bloqueado por primer ingreso
    $blocked = $this->withHeaders([
        'Authorization' => "Bearer {$token}",
        'X-Tenant-Id'   => $this->tenantUuid,
    ])->getJson('/api/v1/admin/users');

    $blocked->assertStatus(403)
        ->assertJsonPath('code', 'MUST_CHANGE_PASSWORD');

    // Completar cambio obligatorio de contraseña
    $forceRes = $this->withHeaders([
        'Authorization' => "Bearer {$token}",
        'X-Tenant-Id'   => $this->tenantUuid,
    ])->postJson('/api/v1/auth/force-change-password', [
        'new_password'              => 'Clave2026_',
        'new_password_confirmation' => 'Clave2026_',
    ]);

    $forceRes->assertStatus(200)
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.must_change_password', false);

    $updatedUser = DB::table('users')->where('id', $userId)->first();
    expect((bool) $updatedUser->must_change_password)->toBeFalse();
    expect($updatedUser->password_changed_at)->not->toBeNull();
});

test('Gherkin 3: Impide cambio voluntario antes de 24h y permite cambio con PIN de 6 dígitos encolado en Redis después de 24h', function (): void {
    Queue::fake();

    $userId = (string) Str::uuid();
    $recentUtc = CarbonImmutable::now('UTC')->subHours(10)->format('Y-m-d H:i:sP');

    DB::table('users')->insert([
        'id'                   => $userId,
        'name'                 => 'Manager Activo',
        'email'                => 'manager@tienda.local',
        'password'             => Hash::make('Clave2026_'),
        'role'                 => 'manager',
        'is_active'            => true,
        'must_change_password' => false,
        'password_changed_at'  => $recentUtc,
        'created_at'           => now('UTC'),
        'updated_at'           => now('UTC'),
    ]);

    $user = User::findOrFail($userId);
    $token = auth()->guard('api')->claims([
        'tenant_id' => $this->tenantUuid,
        'role'      => 'manager',
    ])->login($user);

    // 1. Solicitar PIN antes de cumplir 24 horas debe rechazarse con HTTP 422
    $earlyPin = $this->withHeaders([
        'Authorization' => "Bearer {$token}",
        'X-Tenant-Id'   => $this->tenantUuid,
    ])->postJson('/api/v1/auth/password/request-pin');

    $earlyPin->assertStatus(422);

    // 2. Simular que transcurrieron 25 horas en UTC y solicitar PIN
    $expiredCooldownUtc = CarbonImmutable::now('UTC')->subHours(25)->format('Y-m-d H:i:sP');
    DB::table('users')->where('id', $userId)->update(['password_changed_at' => $expiredCooldownUtc]);

    $pinRes = $this->withHeaders([
        'Authorization' => "Bearer {$token}",
        'X-Tenant-Id'   => $this->tenantUuid,
    ])->postJson('/api/v1/auth/password/request-pin');

    $pinRes->assertStatus(200)
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.ttl_minutes', 15);

    $dispatchedPin = null;
    Queue::assertPushed(SendPasswordChangePinEmailJob::class, function (SendPasswordChangePinEmailJob $job) use (&$dispatchedPin): bool {
        $dispatchedPin = $job->pin;
        return $job->recipientEmail === 'manager@tienda.local' && strlen($job->pin) === 6;
    });

    expect($dispatchedPin)->not->toBeNull();

    // 3. Confirmar cambio voluntario con el PIN recibido
    $changeRes = $this->withHeaders([
        'Authorization' => "Bearer {$token}",
        'X-Tenant-Id'   => $this->tenantUuid,
    ])->postJson('/api/v1/auth/password/change', [
        'pin'                       => $dispatchedPin,
        'new_password'              => 'Nueva2026.',
        'new_password_confirmation' => 'Nueva2026.',
    ]);

    $changeRes->assertStatus(200)
        ->assertJsonPath('success', true);

    $finalUser = DB::table('users')->where('id', $userId)->first();
    expect(Hash::check('Nueva2026.', $finalUser->password))->toBeTrue();
});
