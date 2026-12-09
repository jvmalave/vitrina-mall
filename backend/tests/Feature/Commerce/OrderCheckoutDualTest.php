<?php

declare(strict_types=1);

namespace Tests\Feature\Commerce;

use App\Jobs\Commerce\SendOrderCreatedCustomerWhatsAppJob;
use App\Jobs\Commerce\SendOrderCreatedMerchantWhatsAppJob;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentReceipt;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

uses(TestCase::class);

const TEST_TENANT_UUID = '00000000-0000-0000-0000-000000000099';
const TEST_SCHEMA = 'tenant_' . TEST_TENANT_UUID;
const TEST_HOST = 'sandbox.test.mall.local';

beforeEach(function () {
    if (function_exists(__NAMESPACE__ . '\\restoreTenantContext')) {
        restoreTenantContext();
    }
    Storage::fake('local');
    Queue::fake([SendOrderCreatedCustomerWhatsAppJob::class, SendOrderCreatedMerchantWhatsAppJob::class]);
});

/**
 * Helper para re-conmutar el search_path tras la ejecución del ciclo terminate() del middleware.
 */
if (! function_exists(__NAMESPACE__ . '\restoreTenantContext')) {
    function restoreTenantContext(): void
    {
        $exists = DB::selectOne("SELECT schema_name FROM information_schema.schemata WHERE schema_name = ?", [TEST_SCHEMA]);
        if (! $exists) {
            DB::statement("CREATE SCHEMA IF NOT EXISTS \"" . TEST_SCHEMA . "\";");
            DB::statement("SET search_path TO \"" . TEST_SCHEMA . "\", public;");
            \Illuminate\Support\Facades\Artisan::call('migrate', ['--path' => 'database/migrations/tenant', '--force' => true]);
        }
        $communityId = DB::table('tenancy.communities')->value('id');
        if (! $communityId) {
            $communityId = DB::table('tenancy.communities')->insertGetId([
                'uuid'       => (string) Str::uuid(),
                'name'       => 'Comunidad Sandbox',
                'slug'       => 'comunidad-sandbox',
                'status'     => 'active',
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
        }
        DB::table('tenancy.tenants')->updateOrInsert(
            ['uuid' => TEST_TENANT_UUID],
            [
                'community_id' => $communityId,
                'name'         => 'Tienda de Pruebas Sandbox',
                'slug'         => 'tienda-sandbox',
                'status'       => 'active',
                'settings'     => json_encode(['contact' => ['whatsapp_phone' => '+584122722086'], 'financial' => ['currency' => 'USD', 'tax_rate' => '16.00', 'prices_include_tax' => false]]),
                'created_at'   => now('UTC'),
                'updated_at'   => now('UTC'),
            ]
        );
        $tenantId = DB::table('tenancy.tenants')->where('uuid', TEST_TENANT_UUID)->value('id');
        DB::table('tenancy.domains')->updateOrInsert(
            ['domain' => TEST_HOST],
            [
                'tenant_id'  => $tenantId,
                'is_primary' => true,
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]
        );
        \Illuminate\Support\Facades\Redis::del('tenant_domain:' . TEST_HOST);
        DB::statement("SET search_path TO \"" . TEST_SCHEMA . "\", public;");
    }
}

/**
 * Helper para aprovisionar un producto y variante de prueba con stock conocido en el esquema del tenant.
 */
if (! function_exists(__NAMESPACE__ . '\createTestProductVariant')) {
    function createTestProductVariant(string $price = '145.0000', int $stock = 10): ProductVariant
    {
        $product = Product::create([
            'name'        => 'Zapato Deportivo Runner Pro Test',
            'slug'        => 'zapato-runner-test-' . Str::random(8),
            'description' => 'Calzado de prueba',
            'base_price'  => $price,
            'is_active'   => true,
        ]);

        return ProductVariant::create([
            'product_id' => $product->id,
            'sku'        => 'SKU-TEST-' . strtoupper(Str::random(6)),
            'price'      => $price,
            'stock'      => $stock,
        ]);
    }
}

test('comprador procesa orden pro con pasarela stripe y congela snapshot inmutable (US-E08-01)', function () {
    $variant = createTestProductVariant(price: '50.0000', stock: 5);

    $payload = [
        'payment_tier'     => 'pro',
        'payment_method'   => 'stripe',
        'customer_name'    => 'Juan Pérez',
        'customer_email'   => 'juan.perez@example.com',
        'customer_phone'   => '+584121234567',
        'cart_items'       => [
            [
                'variant_id' => $variant->id,
                'quantity'   => 2,
            ],
        ],
    ];

    $response = $this->withHeaders([
        'Host'            => TEST_HOST,
        'X-Tenant-Domain' => TEST_HOST,
    ])->postJson('/api/v1/checkout/orders', $payload);

    $response->assertStatus(201)
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('data.payment_tier', 'pro')
        ->assertJsonPath('data.payment_method', 'stripe')
        ->assertJsonPath('data.status', 'pending');

    // Restaurar contexto de búsqueda post-terminación HTTP
    restoreTenantContext();

    $orderId = $response->json('data.order_id');
    
    /** @var Order|null $order */
    $order = Order::with('items')->find($orderId);

    expect($order)->not->toBeNull()
        ->and($order->status)->toBe('pending')
        ->and(bccomp($order->subtotal, '100.0000', 2))->toBe(0)
        ->and(bccomp($order->tax_amount, '16.0000', 2))->toBe(0) // 16% IVA
        ->and(bccomp($order->grand_total, '116.0000', 2))->toBe(0)
        ->and($order->items)->toHaveCount(1);

    // Validación de Snapshot Inmutable (RN-E08-01.2)
    /** @var OrderItem $orderItem */
    $orderItem = $order->items()->first();
    expect($orderItem->sku)->toBe($variant->sku)
        ->and(bccomp($orderItem->unit_price, '50.0000', 2))->toBe(0)
        ->and($orderItem->quantity)->toBe(2)
        ->and(bccomp($orderItem->line_subtotal, '100.0000', 2))->toBe(0);
});

test('comprador procesa orden single con pago movil y almacena capture bancario (US-E08-01)', function () {
    $variant = createTestProductVariant(price: '100.0000', stock: 10);
    // Subtotal: 100.00 | IVA (16%): 16.00 | Total exacto requerido: 116.00

    $fakeImage = UploadedFile::fake()->image('comprobante_banco.png', 800, 600);

    $payload = [
        'payment_tier'     => 'single',
        'payment_method'   => 'pago_movil',
        'customer_name'    => 'María Gómez',
        'customer_email'   => 'maria.gomez@example.com',
        'customer_phone'   => '+584149876543',
        'cart_items'       => [
            [
                'variant_id' => $variant->id,
                'quantity'   => 1,
            ],
        ],
        'pago_movil'       => [
            'bank_code'    => '0102',
            'id_number'    => 'V-19876543',
            'phone_number' => '04149876543',
            'reference'    => 'REF' . rand(10000, 99999),
            'amount'       => '116.00', // Coincidencia exacta con grand_total
            'payment_date' => now()->toDateString(),
            'receipt_image'=> $fakeImage,
        ],
    ];

    $response = $this->withHeaders([
        'Host'            => TEST_HOST,
        'X-Tenant-Domain' => TEST_HOST,
    ])->post('/api/v1/checkout/orders', $payload);

    $response->assertStatus(201)
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('data.payment_tier', 'single')
        ->assertJsonPath('data.payment_method', 'pago_movil')
        ->assertJsonPath('data.status', 'pending');

    // Restaurar contexto de búsqueda post-terminación HTTP
    restoreTenantContext();

    $orderId = $response->json('data.order_id');
    
    /** @var PaymentReceipt|null $receipt */
    $receipt = PaymentReceipt::where('order_id', $orderId)->first();

    expect($receipt)->not->toBeNull()
        ->and($receipt->bank_code)->toBe('0102')
        ->and($receipt->id_number)->toBe('V-19876543')
        ->and($receipt->status)->toBe('pending_verification')
        ->and(bccomp($receipt->amount, '116.0000', 2))->toBe(0)
        ->and($receipt->receipt_image_path)->not->toBeNull();

    // Comprobar que el archivo se optimizó y guardó en el disco local
    Storage::disk('local')->assertExists($receipt->receipt_image_path);
});

test('rechaza orden single cuando el monto del pago movil difiere del total del pedido', function () {
    $variant = createTestProductVariant(price: '100.0000', stock: 5);
    // Total con IVA = 116.00

    $fakeImage = UploadedFile::fake()->image('recibo.jpg', 600, 600);

    $payload = [
        'payment_tier'     => 'single',
        'payment_method'   => 'pago_movil',
        'customer_name'    => 'Pedro Infante',
        'customer_email'   => 'pedro@example.com',
        'customer_phone'   => '+584165554433',
        'cart_items'       => [
            [
                'variant_id' => $variant->id,
                'quantity'   => 1,
            ],
        ],
        'pago_movil'       => [
            'bank_code'    => '0105',
            'id_number'    => 'V-11223344',
            'phone_number' => '04165554433',
            'reference'    => 'REF' . rand(10000, 99999),
            'amount'       => '100.00', // Incorrecto: omite el IVA ($116.00)
            'payment_date' => now()->toDateString(),
            'receipt_image'=> $fakeImage,
        ],
    ];

    $response = $this->withHeaders([
        'Host'            => TEST_HOST,
        'X-Tenant-Domain' => TEST_HOST,
    ])->postJson('/api/v1/checkout/orders', $payload);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['pago_movil.amount']);
});

test('rechaza checkout con http 409 cuando el stock solicitado supera las existencias', function () {
    $variant = createTestProductVariant(price: '80.0000', stock: 2); // Solo 2 disponibles

    $payload = [
        'payment_tier'   => 'pro',
        'payment_method' => 'stripe',
        'customer_name'  => 'Cliente Sin Stock',
        'customer_email' => 'nostock@example.com',
        'customer_phone' => '+584120000000',
        'cart_items'     => [
            [
                'variant_id' => $variant->id,
                'quantity'   => 5, // Solicita 5 de 2
            ],
        ],
    ];

    $response = $this->withHeaders([
        'Host'            => TEST_HOST,
        'X-Tenant-Domain' => TEST_HOST,
    ])->postJson('/api/v1/checkout/orders', $payload);

    $response->assertStatus(409);
});

test('modificacion posterior del catalogo no altera el snapshot historico de la orden (RN-E08-01.2)', function () {
    $variant = createTestProductVariant(price: '150.0000', stock: 10);

    $payload = [
        'payment_tier'   => 'pro',
        'payment_method' => 'stripe',
        'customer_name'  => 'Carlos Audit',
        'customer_email' => 'carlos@audit.com',
        'customer_phone' => '+584121112233',
        'cart_items'     => [
            [
                'variant_id' => $variant->id,
                'quantity'   => 1,
            ],
        ],
    ];

    $response = $this->withHeaders([
        'Host'            => TEST_HOST,
        'X-Tenant-Domain' => TEST_HOST,
    ])->postJson('/api/v1/checkout/orders', $payload);

    $response->assertStatus(201);
    $orderId = $response->json('data.order_id');

    // Restaurar contexto de búsqueda post-terminación HTTP
    restoreTenantContext();

    // Mutación posterior del producto en catálogo: precio sube a 300 y stock baja a 0
    $variant->update(['price' => '300.0000', 'stock' => 0]);
    $variant->product->update(['name' => 'Nombre Alterado', 'base_price' => '300.0000']);

    // La orden y su snapshot deben permanecer intactos
    /** @var OrderItem $orderItem */
    $orderItem = OrderItem::where('order_id', $orderId)->first();
    expect(bccomp($orderItem->unit_price, '150.0000', 2))->toBe(0)
        ->and($orderItem->product_name)->toContain('Zapato Deportivo Runner Pro Test');
});