<?php

declare(strict_types=1);

use App\Jobs\SaaS\SendBcvSyncFailureWhatsAppJob;
use App\Services\Tenant\BcvExchangeRateService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(Tests\TestCase::class);

beforeEach(function (): void {
    Http::fake([
        '*127.0.0.1*' => Http::response(['key' => ['id' => 'MSG-CI-2026'], 'status' => 'PENDING'], 201),
        '*evolution_api*' => Http::response(['key' => ['id' => 'MSG-CI-2026'], 'status' => 'PENDING'], 201),
    ]);
    DB::table('tenancy.exchange_rate_sync_alerts')->delete();
});

test('Gherkin 1: Ante fallo en el escaneo del BCV registra alerta crítica y encola notificación WhatsApp al SuperAdmin', function (): void {
    Queue::fake();
    Http::fake([
        'https://www.bcv.org.ve*' => Http::response('<html><body>Servicio temporalmente no disponible</body></html>', 503),
    ]);

    /** @var BcvExchangeRateService $service */
    $service = app(BcvExchangeRateService::class);

    expect(fn () => $service->syncFromOfficialBcv())
        ->toThrow(\RuntimeException::class);

    $alert = DB::table('tenancy.exchange_rate_sync_alerts')
        ->where('status', 'unresolved')
        ->first();

    expect($alert)->not->toBeNull()
        ->and($alert->error_message)->toContain('503');

    Queue::assertPushedOn('notifications', SendBcvSyncFailureWhatsAppJob::class, function (SendBcvSyncFailureWhatsAppJob $job) use ($alert): bool {
        return $job->alertId === (int) $alert->id;
    });

    // Verificar endpoint GET /api/v1/saas/exchange-rates/status
    $response = $this->getJson('/api/v1/saas/exchange-rates/status');

    $response->assertStatus(200)
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('data.active_alert.id', (int) $alert->id)
        ->assertJsonPath('data.active_alert.status', 'unresolved');
});

test('Gherkin 2: Carga manual de contingencia registra tasa en numeric(12,4), resuelve alerta activa y registra auditoría WORM', function (): void {
    /** @var BcvExchangeRateService $service */
    $service = app(BcvExchangeRateService::class);
    $alertId = $service->recordSyncFailureAndNotify('Timeout conectando con portal BCV');

    $payload = [
        'rate_ves' => '918.4525',
        'operation_date' => '2026-11-17',
        'value_date' => '2026-11-18',
    ];

    $response = $this->postJson('/api/v1/saas/exchange-rates/manual', $payload);

    $response->assertStatus(201)
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('data.current_rate.rate_ves', '918.4525')
        ->assertJsonPath('data.current_rate.source', 'BCV_SUPERADMIN_MANUAL')
        ->assertJsonPath('data.active_alert', null);

    // Verificar resolución de alerta en PostgreSQL
    $resolvedAlert = DB::table('tenancy.exchange_rate_sync_alerts')
        ->where('id', $alertId)
        ->first();

    expect($resolvedAlert->status)->toBe('resolved')
        ->and($resolvedAlert->resolved_at)->not->toBeNull();

    // Verificar registro forense WORM en audit.trail_logs
    $auditLog = DB::table('audit.trail_logs')
        ->where('action', 'BCV_EXCHANGE_RATE_SYNCED')
        ->where('entity_id', 'USD_VES:2026-11-18')
        ->orderByDesc('created_at')
        ->first();

    expect($auditLog)->not->toBeNull();
});

test('Gherkin 3: Rechaza carga manual con formato inválido o tasa negativa/cero (HTTP 422)', function (): void {
    $response = $this->postJson('/api/v1/saas/exchange-rates/manual', [
        'rate_ves' => '0.0000',
        'operation_date' => '2026-11-17',
        'value_date' => '2026-11-18',
    ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['rate_ves']);
});
