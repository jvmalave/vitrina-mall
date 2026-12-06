<?php

use Mockery;
use App\DTOs\CartItemDTO;
use App\Services\Cart\CartMergerService;
use App\Services\Cart\RedisCartService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

uses(TestCase::class);

$redisCartService = new RedisCartService();
$tenantUuid = 'test-tenant-merge-uuid-001';
$cartToken = 'test-guest-session-token-999';
$userId = 42;

beforeEach(function () use ($tenantUuid, $cartToken) {
    Redis::del("cart:{$tenantUuid}:{$cartToken}");

    $schemaBuilderMock = Mockery::mock();
    $schemaBuilderMock->shouldReceive('hasTable')->zeroOrMoreTimes()->andReturn(true);

    DB::shouldReceive('connection')->zeroOrMoreTimes()->andReturnSelf();
    DB::shouldReceive('getSchemaBuilder')->zeroOrMoreTimes()->andReturn($schemaBuilderMock);
    DB::shouldReceive('raw')->zeroOrMoreTimes()->andReturnUsing(function ($value) {
        return new \Illuminate\Database\Query\Expression($value);
    });
});

afterEach(function () use ($tenantUuid, $cartToken) {
    Redis::del("cart:{$tenantUuid}:{$cartToken}");
});

it('1. Fusiona atómicamente ítems de Redis a PostgreSQL y elimina la clave de Redis pos-commit (RN-E06-04.1)', function () use ($redisCartService, $tenantUuid, $cartToken, $userId) {
    // 1. Sembrar ítem anónimo en Redis
    $guestItem = new CartItemDTO(
        variantId: 101,
        productName: 'Chaqueta Denim Clásica',
        sku: 'CHQ-DEN-01',
        price: 85.00,
        quantity: 2,
        attributes: ['Color' => 'Azul', 'Talla' => 'L']
    );
    $redisCartService->addItem($tenantUuid, $cartToken, $guestItem);

    // 2. Mocks de base de datos relacional para simular la persistencia
    DB::shouldReceive('beginTransaction')->once();
    DB::shouldReceive('commit')->once();
    

    // Consulta de variante en PostgreSQL (stock disponible = 10)
    $variantMock = (object) [
        'variant_id'    => 101,
        'stock'         => 10,
        'effective_unit_price' => 85.00,
        'variant_price' => 85.00,
        'sku'           => 'CHQ-DEN-01',
        'product_name'  => 'Chaqueta Denim Clásica',
        'base_price'    => 85.00,
    ];

    $queryVariantBuilder = Mockery::mock();
    $queryVariantBuilder->shouldReceive('join')->andReturnSelf();
    $queryVariantBuilder->shouldReceive('select')->andReturnSelf();
    $queryVariantBuilder->shouldReceive('where')->with('pv.id', 101)->andReturnSelf();
    $queryVariantBuilder->shouldReceive('lockForUpdate')->andReturnSelf();
    $queryVariantBuilder->shouldReceive('first')->andReturn($variantMock);

    // Consulta si ya existía el ítem en cart_items del usuario (retorna null)
    $queryCartItemsBuilder = Mockery::mock();
    $queryCartItemsBuilder->shouldReceive('where')->with('user_id', $userId)->andReturnSelf();
    $queryCartItemsBuilder->shouldReceive('where')->with('variant_id', 101)->andReturnSelf();
    $queryCartItemsBuilder->shouldReceive('first')->andReturn(null);
    $queryCartItemsBuilder->shouldReceive('insert')->once()->andReturn(true);

    // Consulta consolidada post-merge en getPersistentCart
    $queryPersistentBuilder = Mockery::mock();
    $queryPersistentBuilder->shouldReceive('join')->andReturnSelf();
    $queryPersistentBuilder->shouldReceive('select')->andReturnSelf();
    $queryPersistentBuilder->shouldReceive('where')->with('ci.user_id', $userId)->andReturnSelf();
    $queryPersistentBuilder->shouldReceive('get')->andReturn(collect([
        (object) [
            'variant_id'    => 101,
            'quantity'      => 2,
            'sku'           => 'CHQ-DEN-01',
            'variant_price' => 85.00,
            'effective_unit_price' => 85.00,
            'product_name'  => 'Chaqueta Denim Clásica',
            'base_price'    => 85.00,
        ],
    ]));

    DB::shouldReceive('table')->with('product_variants as pv')->andReturn($queryVariantBuilder);
    DB::shouldReceive('table')->with('cart_items')->andReturn($queryCartItemsBuilder);
    DB::shouldReceive('table')->with('cart_items as ci')->andReturn($queryPersistentBuilder);

    $merger = new CartMergerService($redisCartService);
    $result = $merger->mergeGuestCart($tenantUuid, $userId, $cartToken);

    // Validaciones de negocio
    expect($result->totalItems)->toBe(2)
        ->and($result->subtotal)->toBe(170.00)
        ->and($result->stockWarnings)->toBeEmpty();

    // Verificación de eliminación de la clave en Redis pos-commit
    $redisKey = "cart:{$tenantUuid}:{$cartToken}";
    expect(Redis::exists($redisKey))->toBe(0);
});

it('2. Acumula cantidades de variantes cuando ya existían en la cuenta persistente', function () use ($redisCartService, $tenantUuid, $cartToken, $userId) {
    // Ítem de 2 unidades en Redis
    $guestItem = new CartItemDTO(102, 'Pantalón Chino', 'PNT-CH-01', 40.00, 2);
    $redisCartService->addItem($tenantUuid, $cartToken, $guestItem);

    DB::shouldReceive('beginTransaction')->once();
    DB::shouldReceive('commit')->once();
    
    $variantMock = (object) [
        'variant_id'    => 102,
        'stock'         => 8, // Stock suficiente (8 >= 1 + 2 = 3)
        'variant_price' => 40.00,
        'effective_unit_price' => 40.00,
        'sku'           => 'PNT-CH-01',
        'product_name'  => 'Pantalón Chino',
        'base_price'    => 40.00,
    ];

    $queryVariantBuilder = Mockery::mock();
    $queryVariantBuilder->shouldReceive('join')->andReturnSelf();
    $queryVariantBuilder->shouldReceive('select')->andReturnSelf();
    $queryVariantBuilder->shouldReceive('where')->with('pv.id', 102)->andReturnSelf();
    $queryVariantBuilder->shouldReceive('lockForUpdate')->andReturnSelf();
    $queryVariantBuilder->shouldReceive('first')->andReturn($variantMock);

    // Simula que el usuario ya tenía 1 unidad guardada
    $existingCartItem = (object) [
        'id'         => 55,
        'user_id'    => $userId,
        'variant_id' => 102,
        'quantity'   => 1,
    ];

    $queryCartItemsBuilder = Mockery::mock();
    $queryCartItemsBuilder->shouldReceive('where')->with('user_id', $userId)->andReturnSelf();
    $queryCartItemsBuilder->shouldReceive('where')->with('variant_id', 102)->andReturnSelf();
    $queryCartItemsBuilder->shouldReceive('first')->andReturn($existingCartItem);
    $queryCartItemsBuilder->shouldReceive('where')->with('id', 55)->andReturnSelf();
    // Debe actualizar a 3 unidades (1 previa + 2 de Redis)
    $queryCartItemsBuilder->shouldReceive('update')->with(Mockery::on(function ($data) {
        return $data['quantity'] === 3;
    }))->once()->andReturn(1);

    $queryPersistentBuilder = Mockery::mock();
    $queryPersistentBuilder->shouldReceive('join')->andReturnSelf();
    $queryPersistentBuilder->shouldReceive('select')->andReturnSelf();
    $queryPersistentBuilder->shouldReceive('where')->with('ci.user_id', $userId)->andReturnSelf();
    $queryPersistentBuilder->shouldReceive('get')->andReturn(collect([
        (object) [
            'variant_id'    => 102,
            'quantity'      => 3,
            'sku'           => 'PNT-CH-01',
            'variant_price' => 40.00,
            'effective_unit_price' => 40.00,
            'product_name'  => 'Pantalón Chino',
            'base_price'    => 40.00,
        ],
    ]));

    DB::shouldReceive('table')->with('product_variants as pv')->andReturn($queryVariantBuilder);
    DB::shouldReceive('table')->with('cart_items')->andReturn($queryCartItemsBuilder);
    DB::shouldReceive('table')->with('cart_items as ci')->andReturn($queryPersistentBuilder);

    $merger = new CartMergerService($redisCartService);
    $result = $merger->mergeGuestCart($tenantUuid, $userId, $cartToken);

    expect($result->totalItems)->toBe(3)
        ->and($result->subtotal)->toBe(120.00)
        ->and($result->stockWarnings)->toBeEmpty();
});

it('3. Trunca la cantidad acumulada al stock físico máximo si se supera la bodega (RN-E06-04.2)', function () use ($redisCartService, $tenantUuid, $cartToken, $userId) {
    // 4 unidades en Redis
    $guestItem = new CartItemDTO(103, 'Zapato Derby Cuero', 'ZAP-DR-01', 90.00, 4);
    $redisCartService->addItem($tenantUuid, $cartToken, $guestItem);

    DB::shouldReceive('beginTransaction')->once();
    DB::shouldReceive('commit')->once();
    

    // Solo quedan 5 unidades físicas en inventario
    $variantMock = (object) [
        'variant_id'    => 103,
        'stock'         => 5,
        'variant_price' => 90.00,
        'effective_unit_price' => 90.00,
        'sku'           => 'ZAP-DR-01',
        'product_name'  => 'Zapato Derby Cuero',
        'base_price'    => 90.00,
    ];

    $queryVariantBuilder = Mockery::mock();
    $queryVariantBuilder->shouldReceive('join')->andReturnSelf();
    $queryVariantBuilder->shouldReceive('select')->andReturnSelf();
    $queryVariantBuilder->shouldReceive('where')->with('pv.id', 103)->andReturnSelf();
    $queryVariantBuilder->shouldReceive('lockForUpdate')->andReturnSelf();
    $queryVariantBuilder->shouldReceive('first')->andReturn($variantMock);

    // El usuario ya tenía 3 unidades (3 + 4 = 7 unidades demandadas, superior a stock 5)
    $existingCartItem = (object) [
        'id'         => 77,
        'user_id'    => $userId,
        'variant_id' => 103,
        'quantity'   => 3,
    ];

    $queryCartItemsBuilder = Mockery::mock();
    $queryCartItemsBuilder->shouldReceive('where')->with('user_id', $userId)->andReturnSelf();
    $queryCartItemsBuilder->shouldReceive('where')->with('variant_id', 103)->andReturnSelf();
    $queryCartItemsBuilder->shouldReceive('first')->andReturn($existingCartItem);
    $queryCartItemsBuilder->shouldReceive('where')->with('id', 77)->andReturnSelf();
    // La actualización debe truncarse exactamente al stock máximo (5 unidades)
    $queryCartItemsBuilder->shouldReceive('update')->with(Mockery::on(function ($data) {
        return $data['quantity'] === 5;
    }))->once()->andReturn(1);

    $queryPersistentBuilder = Mockery::mock();
    $queryPersistentBuilder->shouldReceive('join')->andReturnSelf();
    $queryPersistentBuilder->shouldReceive('select')->andReturnSelf();
    $queryPersistentBuilder->shouldReceive('where')->with('ci.user_id', $userId)->andReturnSelf();
    $queryPersistentBuilder->shouldReceive('get')->andReturn(collect([
        (object) [
            'variant_id'    => 103,
            'quantity'      => 5,
            'sku'           => 'ZAP-DR-01',
            'variant_price' => 90.00,
            'effective_unit_price' => 90.00,
            'product_name'  => 'Zapato Derby Cuero',
            'base_price'    => 90.00,
        ],
    ]));

    DB::shouldReceive('table')->with('product_variants as pv')->andReturn($queryVariantBuilder);
    DB::shouldReceive('table')->with('cart_items')->andReturn($queryCartItemsBuilder);
    DB::shouldReceive('table')->with('cart_items as ci')->andReturn($queryPersistentBuilder);

    $merger = new CartMergerService($redisCartService);
    $result = $merger->mergeGuestCart($tenantUuid, $userId, $cartToken);

    // Verificamos que la cantidad quedó en 5 y se emitió la advertencia correspondiente
    expect($result->totalItems)->toBe(5)
        ->and($result->subtotal)->toBe(450.00)
        ->and(count($result->stockWarnings))->toBe(1)
        ->and($result->stockWarnings[0])->toContain('se ajustó a 5 unidad(es) disponible(s)');
});

it('4. Omite ítems cuyo inventario físico cayó a 0 antes de iniciar sesión emitiendo advertencia', function () use ($redisCartService, $tenantUuid, $cartToken, $userId) {
    $guestItem = new CartItemDTO(104, 'Cinturón Reversible', 'CIN-REV-01', 25.00, 1);
    $redisCartService->addItem($tenantUuid, $cartToken, $guestItem);

    DB::shouldReceive('beginTransaction')->once();
    DB::shouldReceive('commit')->once();


    // Variante con stock agotado (0)
    $variantMock = (object) [
        'variant_id'    => 104,
        'stock'         => 0,
        'variant_price' => 25.00,
        'effective_unit_price' => 25.00,
        'sku'           => 'CIN-REV-01',
        'product_name'  => 'Cinturón Reversible',
        'base_price'    => 25.00,
    ];

    $queryVariantBuilder = Mockery::mock();
    $queryVariantBuilder->shouldReceive('join')->andReturnSelf();
    $queryVariantBuilder->shouldReceive('select')->andReturnSelf();
    $queryVariantBuilder->shouldReceive('where')->with('pv.id', 104)->andReturnSelf();
    $queryVariantBuilder->shouldReceive('lockForUpdate')->andReturnSelf();
    $queryVariantBuilder->shouldReceive('first')->andReturn($variantMock);

    $queryPersistentBuilder = Mockery::mock();
    $queryPersistentBuilder->shouldReceive('join')->andReturnSelf();
    $queryPersistentBuilder->shouldReceive('select')->andReturnSelf();
    $queryPersistentBuilder->shouldReceive('where')->with('ci.user_id', $userId)->andReturnSelf();
    $queryPersistentBuilder->shouldReceive('get')->andReturn(collect([]));

    DB::shouldReceive('table')->with('product_variants as pv')->andReturn($queryVariantBuilder);
    DB::shouldReceive('table')->with('cart_items as ci')->andReturn($queryPersistentBuilder);

    $merger = new CartMergerService($redisCartService);
    $result = $merger->mergeGuestCart($tenantUuid, $userId, $cartToken);

    expect($result->totalItems)->toBe(0)
        ->and(count($result->stockWarnings))->toBe(1)
        ->and($result->stockWarnings[0])->toContain('está agotado y no pudo ser añadido');
});

it('5. Preserva la clave en Redis si la base de datos relacional falla durante la transacción (RN-E06-04.1)', function () use ($redisCartService, $tenantUuid, $cartToken, $userId) {
    $guestItem = new CartItemDTO(105, 'Billetera Cuero', 'BIL-01', 30.00, 1);
    $redisCartService->addItem($tenantUuid, $cartToken, $guestItem);

    DB::shouldReceive('beginTransaction')->once();
    DB::shouldReceive('rollBack')->once();
    

    // Simula fallo inesperado de base de datos
    $queryVariantBuilder = Mockery::mock();
    $queryVariantBuilder->shouldReceive('join')->andReturnSelf();
    $queryVariantBuilder->shouldReceive('select')->andReturnSelf();
    $queryVariantBuilder->shouldReceive('where')->andReturnSelf();
    $queryVariantBuilder->shouldReceive('lockForUpdate')->andReturnSelf();
    $queryVariantBuilder->shouldReceive('first')->andThrow(new RuntimeException('Error de conexión a PostgreSQL'));

    DB::shouldReceive('table')->with('product_variants as pv')->andReturn($queryVariantBuilder);

    $merger = new CartMergerService($redisCartService);

    expect(function () use ($merger, $tenantUuid, $userId, $cartToken) {
        $merger->mergeGuestCart($tenantUuid, $userId, $cartToken);
    })->toThrow(RuntimeException::class);

    // REGLA CRÍTICA RN-E06-04.1: La clave en Redis NO se eliminó
    $redisKey = "cart:{$tenantUuid}:{$cartToken}";
    expect(Redis::exists($redisKey))->toBe(1);
});