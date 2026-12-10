<?php

declare(strict_types=1);

use App\Rules\ValidActiveTaxRate;
use App\Services\SaaS\TaxGovernanceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    DB::statement('SET search_path TO public;');
    DB::table('tenancy.tax_rates')->whereNotIn('code', ['EXEMPT', 'REDUCED', 'GENERAL', 'LUXURY'])->delete();
    DB::table('tenancy.tax_rates')->where('code', 'EXEMPT')->update(['name' => 'Exento (E)', 'rate' => '0.00', 'is_default' => false, 'is_active' => true]);
    DB::table('tenancy.tax_rates')->where('code', 'REDUCED')->update(['name' => 'Alícuota Reducida', 'rate' => '8.00', 'is_default' => false, 'is_active' => true]);
    DB::table('tenancy.tax_rates')->where('code', 'GENERAL')->update(['name' => 'Alícuota General', 'rate' => '16.00', 'is_default' => true, 'is_active' => true]);
    DB::table('tenancy.tax_rates')->where('code', 'LUXURY')->update(['name' => 'Alícuota Adicional Suntuaria', 'rate' => '31.00', 'is_default' => false, 'is_active' => true]);
});

test('Gherkin 1: SuperAdmin lista las 4 alícuotas vigentes y crea una nueva alícuota transitoria con auditoría WORM', function (): void {
    $response = $this->getJson('/api/v1/saas/tax-rates');
    $response->assertStatus(200)
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('data.default_rate', '16.00');

    expect(count($response->json('data.tax_rates')))->toBe(4);

    $createRes = $this->postJson('/api/v1/saas/tax-rates', [
        'code'           => 'TRANSITORY_12',
        'name'           => 'Alícuota Transitoria Especial',
        'rate'           => 12.00,
        'is_default'     => false,
        'effective_from' => '2026-12-15',
    ]);

    $createRes->assertStatus(201)
        ->assertJsonPath('data.code', 'TRANSITORY_12')
        ->assertJsonPath('data.rate', '12.00')
        ->assertJsonPath('data.is_active', true);

    // Verificar en listado HTTP y regla de validación sobre la misma conexión transaccional
    $listAfter = $this->getJson('/api/v1/saas/tax-rates')->json('data.tax_rates');
    expect(collect($listAfter)->pluck('code'))->toContain('TRANSITORY_12');

    $validator = Validator::make(['tax_rate' => '12.00'], ['tax_rate' => [new ValidActiveTaxRate()]]);
    expect($validator->passes())->toBeTrue();
});

test('Gherkin 2: Reforma de alícuota con propagación actualiza tiendas y productos activos preservando órdenes históricas', function (): void {
    $tenantUuid = (string) Str::uuid();
    $schema = "tenant_{$tenantUuid}";
    $communityId = DB::table('tenancy.communities')->value('id')
        ?: DB::table('tenancy.communities')->insertGetId([
            'uuid'       => (string) Str::uuid(),
            'name'       => 'Comunidad Fiscal Test',
            'slug'       => 'comunidad-fiscal-' . Str::random(5),
            'domain'     => 'fiscal-' . Str::random(5) . '.mall.local',
            'status'     => 'active',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

    $tenantId = DB::table('tenancy.tenants')->insertGetId([
        'uuid'         => $tenantUuid,
        'community_id' => $communityId,
        'name'         => 'Tienda Reforma IVA',
        'slug'         => 'tienda-reforma-' . Str::random(5),
        'status'       => 'active',
        'settings'     => json_encode(['financial' => ['currency' => 'USD', 'tax_rate' => '16.00', 'prices_include_tax' => true]]),
        'created_at'   => now('UTC'),
        'updated_at'   => now('UTC'),
    ]);

    DB::statement(sprintf('CREATE SCHEMA IF NOT EXISTS "%s";', $schema));
    DB::statement(sprintf('SET search_path TO "%s", public;', $schema));
    \Illuminate\Support\Facades\Artisan::call('migrate', ['--path' => 'database/migrations/tenant', '--force' => true]);

    $productId = (string) Str::uuid();
    DB::table('products')->insert([
        'id'         => $productId,
        'name'       => 'Artículo Gravado General',
        'slug'       => 'articulo-gravado-' . Str::random(5),
        'base_price' => '100.00',
        'tax_rate'   => '16.00',
        'is_active'  => true,
        'created_at' => now('UTC'),
        'updated_at' => now('UTC'),
    ]);

    DB::statement('SET search_path TO public;');

    $generalRow = DB::table('tenancy.tax_rates')->where('code', 'GENERAL')->first();

    $updateRes = $this->putJson("/api/v1/saas/tax-rates/{$generalRow->id}", [
        'name'                 => 'Alícuota General Reformada',
        'rate'                 => 15.00,
        'propagate_to_tenants' => true,
    ]);

    $updateRes->assertStatus(200)
        ->assertJsonPath('data.rate', '15.00');

    expect($updateRes->json('data.propagation.tenants_updated'))->toBeGreaterThanOrEqual(1)
        ->and($updateRes->json('data.propagation.products_updated'))->toBeGreaterThanOrEqual(1);

    $updatedSettings = json_decode((string) DB::table('tenancy.tenants')->where('id', $tenantId)->value('settings'), true);
    expect($updatedSettings['financial']['tax_rate'])->toBe('15.00');

    DB::statement(sprintf('SET search_path TO "%s", public;', $schema));
    $updatedProductRate = DB::table('products')->where('id', $productId)->value('tax_rate');
    expect(number_format((float) $updatedProductRate, 2, '.', ''))->toBe('15.00');

    // Restaurar tiendas locales a 16.00% y limpiar esquema temporal
    DB::statement('SET search_path TO public;');
    app(TaxGovernanceService::class)->propagateRateChange('15.00', '16.00');
    DB::statement(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE;', $schema));
    DB::table('tenancy.tenants')->where('id', $tenantId)->delete();
});

test('Gherkin 3: Derogar una alícuota impide su uso en nuevos productos/tiendas y protege la alícuota Exenta', function (): void {
    $exemptRow = DB::table('tenancy.tax_rates')->where('code', 'EXEMPT')->first();

    $this->patchJson("/api/v1/saas/tax-rates/{$exemptRow->id}/toggle-status", [
        'is_active' => false,
    ])->assertStatus(422);

    $luxuryRow = DB::table('tenancy.tax_rates')->where('code', 'LUXURY')->first();
    $this->patchJson("/api/v1/saas/tax-rates/{$luxuryRow->id}/toggle-status", [
        'is_active' => false,
    ])->assertStatus(200)
        ->assertJsonPath('data.is_active', false);

    $validator = Validator::make(['tax_rate' => '31.00'], ['tax_rate' => [new ValidActiveTaxRate()]]);
    expect($validator->fails())->toBeTrue();
});
