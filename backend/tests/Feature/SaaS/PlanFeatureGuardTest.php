<?php

declare(strict_types=1);

use App\Services\Tenant\PlanFeatureGuardService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(Tests\TestCase::class);

it('aplica las restricciones de Créditos a Clientes y Cupones según el plan contratado (Demo, Emprendedor, Crecimiento, Consolidado)', function () {
    $communityId = (int) (DB::table('tenancy.communities')->value('id') ?? 1);
    $uuid = (string) Str::uuid();
    $slug = 'plan-guard-' . substr($uuid, 0, 8);

    $tenantId = DB::table('tenancy.tenants')->insertGetId([
        'uuid' => $uuid,
        'community_id' => $communityId,
        'name' => 'Tienda Prueba Planes',
        'slug' => $slug,
        'status' => 'active',
        'settings' => json_encode([]),
        'created_at' => now('UTC'),
        'updated_at' => now('UTC'),
    ]);

    DB::table('tenancy.subscriptions')->insert([
        'tenant_id' => $tenantId,
        'plan_level' => 1, // Plan Emprendedor
        'plan_price' => '6.0000',
        'status' => 'active',
        'current_period_ends_at' => now('UTC')->addMonth(),
        'created_at' => now('UTC'),
        'updated_at' => now('UTC'),
    ]);

    app()->instance('current_tenant', (object) ['id' => $tenantId, 'uuid' => $uuid]);

    try {
        $guard = app(PlanFeatureGuardService::class);

        // Nivel 1 (Plan Emprendedor): debe bloquear créditos a clientes (fiado)
        expect(fn () => $guard->assertCanUseCustomerCredit())
            ->toThrow(ValidationException::class);

        // Nivel 1 (Plan Emprendedor): permite Ventas Flash básicas hasta 7 días, pero bloquea duraciones mayores a 7 días (168h)
        expect(fn () => $guard->assertCanCreateFlashSales(1, now('UTC')->toIso8601String(), now('UTC')->addDays(10)->toIso8601String()))
            ->toThrow(ValidationException::class);

        // Nivel 1 (Plan Emprendedor): bloquea reglas avanzadas de cupones (monto mínimo de compra)
        expect(fn () => $guard->assertCanCreateCoupon(['min_purchase_amount' => 25]))
            ->toThrow(ValidationException::class);

        // Actualizar suscripción a Nivel 2 (Plan Crecimiento)
        DB::table('tenancy.subscriptions')->where('tenant_id', $tenantId)->update(['plan_level' => 2]);

        // Nivel 2 (Plan Crecimiento): permite créditos a clientes y Ventas Flash
        $guard->assertCanUseCustomerCredit();
        $guard->assertCanCreateFlashSales(1);
        expect(true)->toBeTrue();
    } finally {
        DB::table('tenancy.subscriptions')->where('tenant_id', $tenantId)->delete();
        DB::table('tenancy.tenants')->where('id', $tenantId)->delete();
    }
});
