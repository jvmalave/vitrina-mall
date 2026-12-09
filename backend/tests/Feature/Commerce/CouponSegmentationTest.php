<?php

declare(strict_types=1);

use App\Models\Category;
use App\Models\Coupon;
use App\Models\Product;
use App\Services\Commerce\CouponCalculationService;
use App\Services\Commerce\CouponManagementService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

uses(TestCase::class);

if (! function_exists('ensureDemoSchemasReady')) {
function ensureDemoSchemasReady(): void
{
    $communityId = DB::table('tenancy.communities')->where('slug', 'el-encantado')->value('id');
    if (! $communityId) {
        $communityId = DB::table('tenancy.communities')->insertGetId([
            'uuid'       => (string) \Illuminate\Support\Str::uuid(),
            'name'       => 'Comunidad El Encantado',
            'slug'       => 'el-encantado',
            'domain'     => 'elencantado.mall.local',
            'status'     => 'active',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
    }

    $tenants = [
        ['8ae1f717-04e0-4b36-9474-e8044f1fbbc1', 'tenant_8ae1f717-04e0-4b36-9474-e8044f1fbbc1', 'calzados.elencantado.mall.local', 'Calzados El Encantado', 'calzados-el-encantado', 2],
        ['01a1db8f-854c-735a-aa6d-78a3088e46a0', 'tenant_01a1db8f-854c-735a-aa6d-78a3088e46a0', 'dulceriadulcebocado.sebucan.mall.local', 'Dulcería Dulce Bocado', 'dulceria-dulce-bocado', 1],
    ];

    foreach ($tenants as [$uuid, $schema, $host, $name, $slug, $planLevel]) {
        $exists = DB::selectOne("SELECT schema_name FROM information_schema.schemata WHERE schema_name = ?", [$schema]);
        if (! $exists) {
            DB::statement(sprintf('CREATE SCHEMA IF NOT EXISTS "%s";', $schema));
            DB::statement(sprintf('SET search_path TO "%s", public;', $schema));
            \Illuminate\Support\Facades\Artisan::call('migrate', ['--path' => 'database/migrations/tenant', '--force' => true]);
            DB::statement('SET search_path TO public;');
        }

        DB::table('tenancy.tenants')->updateOrInsert(
            ['uuid' => $uuid],
            [
                'community_id' => $communityId,
                'name'         => $name,
                'slug'         => $slug,
                'status'       => 'active',
                'created_at'   => now('UTC'),
                'updated_at'   => now('UTC'),
            ]
        );

        $tenantId = DB::table('tenancy.tenants')->where('uuid', $uuid)->value('id');
        DB::table('tenancy.domains')->updateOrInsert(
            ['domain' => $host],
            [
                'tenant_id'  => $tenantId,
                'is_primary' => true,
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]
        );

        DB::table('tenancy.subscriptions')->updateOrInsert(
            ['tenant_id' => $tenantId],
            [
                'plan_level' => $planLevel,
                'status'     => 'active',
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]
        );
    }
}
}

beforeEach(function () {
    ensureDemoSchemasReady();
    // Fijar el search_path en el esquema de prueba del tenant
    DB::statement('SET search_path TO "tenant_8ae1f717-04e0-4b36-9474-e8044f1fbbc1", public;');
    if (! \App\Models\Product::first()) {
        \App\Models\Product::create([
            'name' => 'Producto Segmentacion Test',
            'slug' => 'producto-segmentacion-' . rand(100, 999),
            'base_price' => 50.00,
            'is_active' => true,
        ]);
    }
});

test('comerciante crea exitosamente cupon segmentado por categoria con persistencia en pivote', function () {
    $category = Category::first() ?? Category::create([
        'name' => 'Calzado Test ' . rand(100, 999),
        'slug' => 'calzado-test-' . rand(100, 999),
    ]);

    $service = app(CouponManagementService::class);
    $code = 'SEGCAT' . rand(1000, 9999);

    $coupon = $service->createCoupon([
        'code'                => $code,
        'type'                => 'percentage',
        'scope'               => 'CATEGORIES',
        'exclude_flash_items' => true,
        'value'               => '15.0000',
        'min_purchase_amount' => '0.0000',
        'expires_at'          => Carbon::now('UTC')->addDays(5)->toIso8601String(),
        'category_ids'        => [$category->id],
    ]);

    expect($coupon)->toBeInstanceOf(Coupon::class)
        ->and($coupon->code)->toBe($code)
        ->and($coupon->scope)->toBe('CATEGORIES')
        ->and($coupon->exclude_flash_items)->toBeTrue()
        ->and($coupon->categories->pluck('id')->toArray())->toContain($category->id);
});

test('comerciante crea exitosamente cupon segmentado por producto con persistencia en pivote', function () {
    $product = Product::first();
    expect($product)->not->toBeNull('Se requiere al menos un producto en el catalogo de prueba.');

    $service = app(CouponManagementService::class);
    $code = 'SEGPROD' . rand(1000, 9999);

    $coupon = $service->createCoupon([
        'code'                => $code,
        'type'                => 'fixed_amount',
        'scope'               => 'PRODUCTS',
        'exclude_flash_items' => true,
        'value'               => '20.0000',
        'min_purchase_amount' => '50.0000',
        'expires_at'          => Carbon::now('UTC')->addDays(7)->toIso8601String(),
        'product_ids'         => [(string) $product->id],
    ]);

    expect($coupon)->toBeInstanceOf(Coupon::class)
        ->and($coupon->code)->toBe($code)
        ->and($coupon->scope)->toBe('PRODUCTS')
        ->and($coupon->exclude_flash_items)->toBeTrue()
        ->and($coupon->products->pluck('id')->toArray())->toContain($product->id);
});

test('validador StoreCouponRequest rechaza categorias si el ambito es PRODUCTS o viceversa', function () {
    $category = Category::first();
    $product = Product::first();

    // Intentar validar categorías cuando el scope es PRODUCTS
    $validator = validator([
        'code'         => 'CONFLICT' . rand(10, 99),
        'type'         => 'percentage',
        'scope'        => 'PRODUCTS',
        'value'        => '10.0000',
        'expires_at'   => Carbon::now('UTC')->addDays(2)->toIso8601String(),
        'product_ids'  => [(string) $product->id],
        'category_ids' => [$category->id], // Ilegal: prohibited_unless:scope,CATEGORIES
    ], (new \App\Http\Requests\StoreCouponRequest())->rules());

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->has('category_ids'))->toBeTrue();
});

test('calculo financiero aplica descuento exclusivamente sobre subtotal elegible en carrito mixto', function () {
    $category = Category::first();
    $serviceMgmt = app(CouponManagementService::class);
    $serviceCalc = app(CouponCalculationService::class);

    $code = 'MIXTO' . rand(1000, 9999);
    $coupon = $serviceMgmt->createCoupon([
        'code'                => $code,
        'type'                => 'percentage',
        'scope'               => 'CATEGORIES',
        'exclude_flash_items' => true,
        'value'               => '10.0000', // 10%
        'expires_at'          => Carbon::now('UTC')->addDays(4)->toIso8601String(),
        'category_ids'        => [$category->id],
    ]);

    // Carrito Mixto:
    // 1. Elegible: 1 x $100 (categoría del cupón, sin flash) -> Base: $100.00
    // 2. No elegible por Scope: 1 x $25 (otra categoría)
    // 3. No elegible por Flash: 1 x $80 (misma categoría, pero en oferta flash)
    $cartItems = [
        ['category_id' => $category->id, 'price' => 100.00, 'quantity' => 1, 'is_flash_active' => false],
        ['category_id' => $category->id + 999, 'price' => 25.00, 'quantity' => 1, 'is_flash_active' => false],
        ['category_id' => $category->id, 'price' => 80.00, 'quantity' => 1, 'is_flash_active' => true],
    ];
    $subtotal = '205.00'; // 100 + 25 + 80

    $breakdown = $serviceCalc->evaluateAndCalculate($coupon->code, $subtotal, null, '0.16', $cartItems);

    // 10% sobre los $100 elegibles = $10.00 exactos de descuento
    expect($breakdown->originalSubtotal)->toBe('205.00')
        ->and($breakdown->discountAmount)->toBe('10.00')
        ->and($breakdown->taxableBase)->toBe('195.00') // 205 - 10
        ->and($breakdown->taxAmount)->toBe('31.20')    // 195 * 0.16
        ->and($breakdown->grandTotal)->toBe('226.20'); // 195 + 31.20
});

test('rechaza cupon cuando el carrito contiene exclusivamente ofertas flash bajo exclude_flash_items', function () {
    $category = Category::first();
    $serviceMgmt = app(CouponManagementService::class);
    $serviceCalc = app(CouponCalculationService::class);

    $code = 'NOFLASH' . rand(1000, 9999);
    $serviceMgmt->createCoupon([
        'code'                => $code,
        'type'                => 'percentage',
        'scope'               => 'ALL',
        'exclude_flash_items' => true,
        'value'               => '15.0000',
        'expires_at'          => Carbon::now('UTC')->addDays(3)->toIso8601String(),
    ]);

    $cartItems = [
        ['category_id' => $category->id, 'price' => 70.00, 'quantity' => 1, 'is_flash_active' => true],
        ['category_id' => $category->id, 'price' => 90.00, 'quantity' => 1, 'is_flash_active' => true],
    ];

    expect(fn () => $serviceCalc->evaluateAndCalculate($code, '160.00', null, '0.16', $cartItems))
        ->toThrow(ValidationException::class);
});

test('rechaza cupon cuando el carrito no posee ningun articulo del scope configurado', function () {
    $category = Category::first();
    $serviceMgmt = app(CouponManagementService::class);
    $serviceCalc = app(CouponCalculationService::class);

    $code = 'OUTSCOPE' . rand(1000, 9999);
    $serviceMgmt->createCoupon([
        'code'                => $code,
        'type'                => 'fixed_amount',
        'scope'               => 'CATEGORIES',
        'exclude_flash_items' => true,
        'value'               => '25.0000',
        'expires_at'          => Carbon::now('UTC')->addDays(3)->toIso8601String(),
        'category_ids'        => [$category->id],
    ]);

    // Carrito con artículos de una categoría ajena
    $cartItems = [
        ['category_id' => $category->id + 500, 'price' => 120.00, 'quantity' => 1, 'is_flash_active' => false],
    ];

    expect(fn () => $serviceCalc->evaluateAndCalculate($code, '120.00', null, '0.16', $cartItems))
        ->toThrow(ValidationException::class);
});