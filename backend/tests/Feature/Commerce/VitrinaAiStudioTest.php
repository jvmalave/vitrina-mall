<?php

declare(strict_types=1);

use App\Services\AI\VitrinaAiStudioService;
use Illuminate\Support\Facades\Redis;

uses(Tests\TestCase::class);

beforeEach(function () {
    $this->tenantUuid = '99999999-8888-7777-6666-555555555555';
    $period = now('UTC')->format('Y-m');
    Redis::del("ai:quota:{$this->tenantUuid}");
    Redis::del("ai:used:{$this->tenantUuid}:{$period}");
});

it('genera textos creativos de producto con enlace de tienda y descuenta 1 Crédito IA atómicamente en Redis', function () {
    $service = app(VitrinaAiStudioService::class);

    $initial = $service->getCreditsStatus($this->tenantUuid);
    expect($initial['remaining_credits'])->toBe(50);

    $response = $service->generateProductCreativeCopy($this->tenantUuid, [
        'name' => 'Torta Temática Olaf Verano Tropical',
        'category_name' => 'Repostería Artesanal',
        'attributes_summary' => '15 porciones, Vainilla y Arepa dulce',
        'price' => 25.00,
        'store_url' => 'http://reposteria.elencantado.mall.local',
        'product_url' => 'http://reposteria.elencantado.mall.local/product/torta-olaf',
    ]);

    expect($response['creative']['suggested_title'])->toContain('Torta Temática Olaf')
        ->and($response['creative']['description'])->toBeString()->not->toBeEmpty()
        ->and($response['creative']['whatsapp_copy'])->toContain('http://reposteria.elencantado.mall.local/product/torta-olaf')
        ->and($response['creative']['instagram_caption'])->toContain('http://reposteria.elencantado.mall.local/product/torta-olaf')
        ->and($response['credits']['used_credits'])->toBe(1)
        ->and($response['credits']['remaining_credits'])->toBe(49);
});

it('analiza el contexto del negocio y bloquea consumo al agotar cuota mensual de Créditos IA', function () {
    $service = app(VitrinaAiStudioService::class);

    $service->setTenantMonthlyQuota($this->tenantUuid, 1);

    $analysis = $service->analyzeBusinessQuestion(
        $this->tenantUuid,
        '¿Qué productos debo reponer esta semana según mi inventario?'
    );

    expect($analysis['analysis']['answer'])->toBeString()
        ->and($analysis['analysis']['key_insights'])->toHaveCount(3)
        ->and($analysis['credits']['remaining_credits'])->toBe(0);

    expect(fn () => $service->generateProductCreativeCopy($this->tenantUuid, [
        'name' => 'Alpargatas Tejidas',
    ]))->toThrow(\RuntimeException::class);
});
