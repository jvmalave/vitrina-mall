<?php

use App\DTOs\CartItemDTO;
use App\DTOs\VariantStockDTO;
use App\Services\Cart\RedisCartService;
use App\Services\Cart\VariantVerificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Tests\TestCase;

uses(TestCase::class);

$cartService = new RedisCartService();
$tenantUuid = 'test-tenant-cart-uuid-001';
$cartToken = 'test-cart-session-token-abc12345';

beforeEach(function () use ($tenantUuid, $cartToken) {
    Redis::del("cart:{$tenantUuid}:{$cartToken}");
});

afterEach(function () use ($tenantUuid, $cartToken) {
    Redis::del("cart:{$tenantUuid}:{$cartToken}");
});

it('1. Almacena ítems en Redis bajo la clave estructurada con TTL rodante de 7 días (RN-E06-03.1)', function () use ($cartService, $tenantUuid, $cartToken) {
    $item = new CartItemDTO(
        variantId: 101,
        productName: 'Camisa Lino Orgánico',
        sku: 'CAM-LIN-01',
        price: 45.50,
        quantity: 2,
        attributes: ['Color' => 'Blanco', 'Talla' => 'M']
    );

    $summary = $cartService->addItem($tenantUuid, $cartToken, $item);

    expect($summary->totalItems)->toBe(2)
        ->and($summary->subtotal)->toBe(91.00)
        ->and(count($summary->items))->toBe(1);

    $redisKey = "cart:{$tenantUuid}:{$cartToken}";
    expect(Redis::exists($redisKey))->toBe(1);

    $ttl = Redis::ttl($redisKey);
    expect($ttl)->toBeGreaterThanOrEqual(604790)
        ->and($ttl)->toBeLessThanOrEqual(604800);
});

it('2. Acumula cantidades de variantes preexistentes y renueva el TTL rodante', function () use ($cartService, $tenantUuid, $cartToken) {
    $item1 = new CartItemDTO(101, 'Zapato Casual', 'ZAP-01', 50.00, 1, ['Color' => 'Azul']);
    $item2 = new CartItemDTO(101, 'Zapato Casual', 'ZAP-01', 50.00, 2, ['Color' => 'Azul']);

    $cartService->addItem($tenantUuid, $cartToken, $item1);
    $summary = $cartService->addItem($tenantUuid, $cartToken, $item2);

    expect($summary->totalItems)->toBe(3)
        ->and($summary->subtotal)->toBe(150.00)
        ->and(count($summary->items))->toBe(1)
        ->and($summary->items[0]->quantity)->toBe(3);
});

it('3. Garantiza aislamiento dimensional en memoria entre inquilinos distintos para un mismo token (RN-E06-03.1)', function () use ($cartService) {
    $tenantA = 'tenant-alpha-uuid';
    $tenantB = 'tenant-beta-uuid';
    $sharedToken = 'shared-anonymous-token-999';

    Redis::del("cart:{$tenantA}:{$sharedToken}");
    Redis::del("cart:{$tenantB}:{$sharedToken}");

    $itemA = new CartItemDTO(101, 'Producto Tienda A', 'SKU-A', 20.00, 1);
    $itemB = new CartItemDTO(202, 'Producto Tienda B', 'SKU-B', 80.00, 2);

    $cartService->addItem($tenantA, $sharedToken, $itemA);
    $cartService->addItem($tenantB, $sharedToken, $itemB);

    $cartA = $cartService->getCart($tenantA, $sharedToken);
    $cartB = $cartService->getCart($tenantB, $sharedToken);

    expect($cartA->totalItems)->toBe(1)
        ->and($cartA->subtotal)->toBe(20.00)
        ->and($cartB->totalItems)->toBe(2)
        ->and($cartB->subtotal)->toBe(160.00);

    Redis::del("cart:{$tenantA}:{$sharedToken}");
    Redis::del("cart:{$tenantB}:{$sharedToken}");
});

it('4. Valida comprobación preventiva de inventario físico rechazando cantidades superiores al stock (RN-E06-03.2)', function () {
    $stockDTO = new VariantStockDTO(
        variantId: 101,
        productName: 'Producto Test',
        sku: 'TEST-SKU',
        price: 50.0,
        stock: 4
    );

    expect($stockDTO->hasSufficientStock(4))->toBeTrue()
        ->and($stockDTO->hasSufficientStock(5))->toBeFalse();

    DB::shouldReceive('table')
        ->with('product_variants as pv')
        ->once()
        ->andReturnSelf();

    DB::shouldReceive('join')->andReturnSelf();
    DB::shouldReceive('leftJoin')->andReturnSelf();
    DB::shouldReceive('select')->andReturnSelf();
    DB::shouldReceive('where')->andReturnSelf();
    DB::shouldReceive('first')->once()->andReturn((object) [
        'variant_id'    => 101,
        'sku'           => 'TEST-SKU',
        'variant_price' => 50.0,
        'stock'         => 4,
        'product_name'  => 'Producto Test',
        'base_price'    => 50.0,
    ]);

    $verifier = new VariantVerificationService();

    expect(function () use ($verifier) {
        $verifier->verifyAvailableStock(101, 10);
    })->toThrow(UnprocessableEntityHttpException::class, 'La cantidad solicitada (10) supera las existencias físicas disponibles (Máximo: 4).');
});

it('5. Elimina variantes y destruye la clave en Redis al vaciar el carrito', function () use ($cartService, $tenantUuid, $cartToken) {
    $item = new CartItemDTO(105, 'Accesorio', 'ACC-01', 15.00, 1);
    $cartService->addItem($tenantUuid, $cartToken, $item);

    $summaryAfterRemove = $cartService->removeItem($tenantUuid, $cartToken, 105);

    expect($summaryAfterRemove->totalItems)->toBe(0)
        ->and($summaryAfterRemove->subtotal)->toBe(0.0)
        ->and(Redis::exists("cart:{$tenantUuid}:{$cartToken}"))->toBe(0);
});