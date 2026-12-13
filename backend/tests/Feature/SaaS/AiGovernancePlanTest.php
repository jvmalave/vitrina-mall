<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

uses(Tests\TestCase::class);

it('hereda la cuota de Créditos IA desde el plan de suscripción (Demo 20 / Emprendedor 50) y permite override/reset en SuperAdmin', function () {
    $tenant = DB::table('tenancy.tenants')->first();
    if (!$tenant) {
        $this->markTestSkipped('No hay tenant activo en la base de datos de prueba.');
    }

    Redis::del("ai:quota:{$tenant->uuid}");

    $overview = $this->getJson('/api/v1/saas/ai/governance');
    $overview->assertOk()
        ->assertJsonPath('status', 'success');

    $demoPlan = DB::table('tenancy.plans')->where('level', 0)->first();
    expect($demoPlan)->not->toBeNull()
        ->and((int) $demoPlan->ai_monthly_credits)->toBe(20);

    $basicPlan = DB::table('tenancy.plans')->where('level', 1)->first();
    expect($basicPlan)->not->toBeNull()
        ->and((int) $basicPlan->ai_monthly_credits)->toBe(50);

    $this->postJson("/api/v1/saas/tenants/{$tenant->id}/ai-credits", [
        'monthly_quota' => 200,
    ])->assertOk()
      ->assertJsonPath('data.monthly_quota', 200)
      ->assertJsonPath('data.quota_source', 'custom');

    $this->postJson("/api/v1/saas/tenants/{$tenant->id}/ai-credits", [
        'reset_to_plan' => true,
    ])->assertOk()
      ->assertJsonPath('data.quota_source', 'plan');
});
