<?php

declare(strict_types=1);

use App\Models\ProductVariant;
use App\Observers\Audit\AuditModelObserver;
use App\Services\Audit\ForensicAuditService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(Tests\TestCase::class);

beforeEach(function (): void {
    // Limpieza controlada usando la bandera exclusiva de test antes de validar el bloqueo WORM
    DB::statement("SET SESSION audit.worm_bypass_for_forensic_test = 'on';");
    DB::table('audit.trail_logs')->delete();
    DB::statement("SET SESSION audit.worm_bypass_for_forensic_test = 'off';");
});

it('inserta un registro forense con UUIDv7, timestamp UTC, before_state y after_state en JSONB (US-E03-01)', function (): void {
    $auditService = app(ForensicAuditService::class);
    $tenantUuid = (string) Str::uuid();
    $userUuid = (string) Str::uuid();

    $dto = $auditService->recordEvent(
        action: 'UPDATE',
        entityType: 'App\\Models\\ProductVariant',
        entityId: '104',
        beforeState: ['price' => '120.0000', 'stock' => 15],
        afterState: ['price' => '99.5000', 'stock' => 12],
        tenantId: $tenantUuid,
        userId: $userUuid,
    );

    $row = DB::table('audit.trail_logs')->where('id', $dto->id)->first();

    expect($row)->not->toBeNull()
        ->and($row->tenant_id)->toBe($tenantUuid)
        ->and($row->user_id)->toBe($userUuid)
        ->and($row->action)->toBe('UPDATE')
        ->and(json_decode((string) $row->before_state, true))->toBe(['price' => '120.0000', 'stock' => 15])
        ->and(json_decode((string) $row->after_state, true))->toBe(['price' => '99.5000', 'stock' => 12])
        ->and(strlen((string) $row->previous_hash))->toBe(64)
        ->and(strlen((string) $row->entry_hash))->toBe(64);
});

it('bloquea sentencias UPDATE, DELETE y TRUNCATE sobre audit.trail_logs con SQLSTATE 42501 cumpliendo la política WORM (RN-E03-01.1)', function (): void {
    $auditService = app(ForensicAuditService::class);

    $dto = $auditService->recordEvent(
        action: 'CREATE',
        entityType: 'Tenancy\\BankConfig',
        entityId: '1',
        beforeState: [],
        afterState: ['bank_code' => '0102', 'account' => '0102-XXXX'],
    );

    // 1. Intento de UPDATE debe fallar con SQLSTATE 42501
    expect(fn () => DB::table('audit.trail_logs')
        ->where('id', $dto->id)
        ->update(['action' => 'TAMPERED']))
        ->toThrow(QueryException::class, '42501');

    // 2. Intento de DELETE debe fallar con SQLSTATE 42501
    expect(fn () => DB::table('audit.trail_logs')
        ->where('id', $dto->id)
        ->delete())
        ->toThrow(QueryException::class, '42501');

    // 3. Intento de TRUNCATE debe fallar con SQLSTATE 42501
    expect(fn () => DB::statement('TRUNCATE TABLE audit.trail_logs;'))
        ->toThrow(QueryException::class, '42501');
});

it('garantiza atomicidad transaccional revirtiendo la mutación de negocio si falla la inserción del log forense (RN-E03-01.2)', function (): void {
    $communityId = DB::table('tenancy.communities')->value('id') ?? DB::table('tenancy.communities')->insertGetId([
        'uuid'       => (string) Str::uuid(),
        'name'       => 'Comunidad Audit Test',
        'slug'       => 'comunidad-audit-test',
        'domain'     => 'audittest.mall.local',
        'status'     => 'active',
        'created_at' => now('UTC'),
        'updated_at' => now('UTC'),
    ]);

    $tenantUuid = (string) Str::uuid();

    try {
        DB::transaction(function () use ($communityId, $tenantUuid): void {
            DB::table('tenancy.tenants')->insert([
                'uuid'         => $tenantUuid,
                'community_id' => $communityId,
                'name'         => 'Tienda Atomica',
                'slug'         => 'tienda-atomica',
                'status'       => 'active',
                'created_at'   => now('UTC'),
                'updated_at'   => now('UTC'),
            ]);

            // Forzar fallo de integridad en audit.trail_logs dentro de la misma transacción
            DB::table('audit.trail_logs')->insert([
                'id' => null, // Violación NOT NULL
            ]);
        });
    } catch (Throwable) {
        // Excepción esperada
    }

    $exists = DB::table('tenancy.tenants')->where('uuid', $tenantUuid)->exists();
    expect($exists)->toBeFalse();
});
