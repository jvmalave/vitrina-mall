<?php

declare(strict_types=1);

namespace Tests\Feature\Commerce;

use App\Events\Commerce\OrderPaidEvent;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

const TEST_TENANT_UUID = '00000000-0000-0000-0000-000000000099';
const TEST_SCHEMA      = 'tenant_' . TEST_TENANT_UUID;
const TEST_HOST        = 'sandbox.test.mall.local';

beforeEach(function () {
    // 1. Asegurar que el tenant y dominio existan en tenancy central
    $tenantId = DB::table('tenancy.tenants')->where('uuid', TEST_TENANT_UUID)->value('id');
    if (! $tenantId) {
        $tenantId = DB::table('tenancy.tenants')->insertGetId([
            'uuid'       => TEST_TENANT_UUID,
            'name'       => 'Tienda de Pruebas Sandbox',
            'status'     => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    $domainExists = DB::table('tenancy.domains')->where('domain', TEST_HOST)->exists();
    if (! $domainExists) {
        DB::table('tenancy.domains')->insert([
            'tenant_id'  => $tenantId,
            'domain'     => TEST_HOST,
            'is_primary' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    try {
        Redis::del('tenant_domain:' . TEST_HOST);
    } catch (\Throwable $e) {
        // En pruebas sin Redis vivo se omite
    }

    // 2. Conmutar el search_path al esquema del tenant de pruebas
    DB::statement("SET search_path TO \"" . TEST_SCHEMA . "\", public;");

    // Limpieza de órdenes e ítems residuales
    DB::statement("DELETE FROM order_items WHERE order_id IN (SELECT id FROM orders WHERE customer_email LIKE '%@example.com');");
    DB::statement("DELETE FROM orders WHERE customer_email LIKE '%@example.com';");
});

afterEach(function () {
    DB::statement("SET search_path TO \"" . TEST_SCHEMA . "\", public;");
    DB::statement("DELETE FROM order_items WHERE order_id IN (SELECT id FROM orders WHERE customer_email LIKE '%@example.com');");
    DB::statement("DELETE FROM orders WHERE customer_email LIKE '%@example.com';");
    DB::statement('SET search_path TO public;');
});

/**
 * Helper para re-conmutar el search_path tras la ejecución del ciclo terminate() del middleware.
 */
if (! function_exists(__NAMESPACE__ . '\restoreTenantContext')) {
    function restoreTenantContext(): void
    {
        DB::statement("SET search_path TO \"" . TEST_SCHEMA . "\", public;");
    }
}

/**
 * Helper para aprovisionar un producto y variante de prueba con stock conocido.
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

it('liquida exitosamente orden Pro vía webhook Stripe y descuenta inventario de forma atómica (US-E08-02)', function () {
    Event::fake([OrderPaidEvent::class]);

    $variant = createTestProductVariant('145.0000', 10);
    $externalId = 'pi_test_' . Str::random(12);

    $order = Order::create([
        'order_number'      => 'ORD-' . strtoupper(Str::random(10)),
        'customer_name'     => 'Juan Perez',
        'customer_email'    => 'juan.perez@example.com',
        'customer_phone'    => '+584121234567',
        'payment_tier'      => 'PRO',
        'payment_method'    => 'stripe',
        'payment_intent_id' => $externalId,
        'subtotal'          => 145.0000,
        'discount_total'    => 0.0000,
        'tax_amount'        => 23.2000,
        'grand_total'       => 168.2000,
        'status'            => 'pending',
    ]);

    OrderItem::create([
        'order_id'      => $order->id,
        'product_id'    => $variant->product_id,
        'variant_id'    => $variant->id,
        'product_name'  => 'Zapato Deportivo Runner Pro Test',
        'sku'           => $variant->sku,
        'unit_price'    => 145.0000,
        'quantity'      => 2,
        'line_subtotal' => 290.0000,
    ]);

    $payload = [
        'id'                  => 'evt_test_123',
        'type'                => 'payment_intent.succeeded',
        'external_payment_id' => $externalId,
    ];

    $response = $this->withHeaders([
        'Host'             => TEST_HOST,
        'X-Tenant-Domain'  => TEST_HOST,
        'Stripe-Signature' => 'test_sig_mock',
    ])->postJson("/api/v1/webhooks/stripe?tenant_id=" . TEST_TENANT_UUID, $payload);

    $response->assertStatus(200)
        ->assertJson([
            'status'   => 'paid',
            'order_id' => $order->id,
        ]);

    restoreTenantContext();

    // Validar transición a pagada
    $freshOrder = Order::find($order->id);
    expect($freshOrder->status)->toBe('paid')
        ->and($freshOrder->paid_at)->not->toBeNull();

    // Validar descuento atómico de inventario (10 - 2 = 8)
    $freshVariant = ProductVariant::find($variant->id);
    expect($freshVariant->stock)->toBe(8);

    Event::assertDispatched(OrderPaidEvent::class);

    $order->delete();
    $variant->delete();
});

it('garantiza idempotencia ante reintentos de webhook sin duplicar la deducción de inventario (RN-E08-02.1)', function () {
    Event::fake([OrderPaidEvent::class]);

    $variant = createTestProductVariant('145.0000', 10);
    $externalId = 'pi_duplicate_' . Str::random(12);

    // Orden previamente liquidada con order_number aleatorio
    $order = Order::create([
        'order_number'      => 'ORD-ALREADY-' . strtoupper(Str::random(8)),
        'customer_name'     => 'Maria Gomez',
        'customer_email'    => 'maria@example.com',
        'customer_phone'    => '+584149876543',
        'payment_tier'      => 'PRO',
        'payment_method'    => 'stripe',
        'payment_intent_id' => $externalId,
        'subtotal'          => 145.0000,
        'grand_total'       => 168.2000,
        'status'            => 'paid',
        'paid_at'           => now()->subMinutes(10),
    ]);

    OrderItem::create([
        'order_id'      => $order->id,
        'product_id'    => $variant->product_id,
        'variant_id'    => $variant->id,
        'product_name'  => 'Zapato Deportivo Runner Pro Test',
        'sku'           => $variant->sku,
        'unit_price'    => 145.0000,
        'quantity'      => 3,
        'line_subtotal' => 435.0000,
    ]);

    expect($variant->stock)->toBe(10);

    $payload = [
        'id'                  => 'evt_test_retry',
        'external_payment_id' => $externalId,
    ];

    $response = $this->withHeaders([
        'Host'             => TEST_HOST,
        'X-Tenant-Domain'  => TEST_HOST,
        'Stripe-Signature' => 'test_sig_mock',
    ])->postJson("/api/v1/webhooks/stripe?tenant_id=" . TEST_TENANT_UUID, $payload);

    $response->assertStatus(200)
        ->assertJson([
            'status'   => 'already_processed',
            'order_id' => $order->id,
        ]);

    restoreTenantContext();

    // El stock no debe alterarse (debe mantenerse en 10)
    $freshVariant = ProductVariant::find($variant->id);
    expect($freshVariant->stock)->toBe(10);

    Event::assertNotDispatched(OrderPaidEvent::class);

    $order->delete();
    $variant->delete();
});

it('aprueba manualmente orden Single con Pago Móvil e incrementa canje de cupón atómicamente en backoffice', function () {
    Event::fake([OrderPaidEvent::class]);

    $variant = createTestProductVariant('145.0000', 10);

    $coupon = Coupon::create([
        'code'                 => 'DEPORTE_TEST_' . strtoupper(Str::random(6)),
        'type'                 => 'percentage',
        'value'                => 15.0000,
        'min_purchase_amount'  => 0.0000,
        'usage_limit_global'   => 10,
        'usage_limit_per_user' => 1,
        'times_used'           => 0,
        'status'               => 'active',
        'expires_at'           => now()->addDays(5),
    ]);

    $order = Order::create([
        'order_number'   => 'ORD-MANUAL-' . strtoupper(Str::random(8)),
        'customer_name'  => 'Carlos Mendoza',
        'customer_email' => 'carlos@example.com',
        'customer_phone' => '+584241112233',
        'payment_tier'   => 'SINGLE',
        'payment_method' => 'pago_movil',
        'coupon_id'      => $coupon->id,
        'subtotal'       => 145.0000,
        'discount_total' => 21.7500,
        'tax_amount'     => 19.7200,
        'grand_total'    => 142.9700,
        'status'         => 'pending',
    ]);

    OrderItem::create([
        'order_id'      => $order->id,
        'product_id'    => $variant->product_id,
        'variant_id'    => $variant->id,
        'product_name'  => 'Zapato Deportivo Runner Pro Test',
        'sku'           => $variant->sku,
        'unit_price'    => 145.0000,
        'quantity'      => 1,
        'line_subtotal' => 145.0000,
    ]);

    $response = $this->withHeaders([
        'Host'            => TEST_HOST,
        'X-Tenant-Domain' => TEST_HOST,
    ])->patchJson("/api/v1/admin/orders/{$order->id}/verify-payment?tenant_id=" . TEST_TENANT_UUID, [
        'action' => 'approve',
    ]);

    $response->assertStatus(200)
        ->assertJson([
            'status' => 'success',
        ]);

    restoreTenantContext();

    // Verificar que la orden cambió a paid
    $freshOrder = Order::find($order->id);
    expect($freshOrder->status)->toBe('paid');

    // Verificar descuento de stock (10 - 1 = 9)
    $freshVariant = ProductVariant::find($variant->id);
    expect($freshVariant->stock)->toBe(9);

    // Verificar incremento atómico en el cupón (0 + 1 = 1)
    $freshCoupon = Coupon::find($coupon->id);
    expect($freshCoupon->times_used)->toBe(1);

    Event::assertDispatched(OrderPaidEvent::class);

    $order->delete();
    $coupon->delete();
    $variant->delete();
});

it('permite rechazar manualmente una orden pendiente con registro de motivo sin alterar existencias', function () {
    $variant = createTestProductVariant('145.0000', 10);

    $order = Order::create([
        'order_number'   => 'ORD-REJECT-' . strtoupper(Str::random(8)),
        'customer_name'  => 'Pedro Infante',
        'customer_email' => 'pedro@example.com',
        'customer_phone' => '+584125556677',
        'payment_tier'   => 'SINGLE',
        'payment_method' => 'pago_movil',
        'subtotal'       => 145.0000,
        'grand_total'    => 168.2000,
        'status'         => 'pending',
    ]);

    $response = $this->withHeaders([
        'Host'            => TEST_HOST,
        'X-Tenant-Domain' => TEST_HOST,
    ])->patchJson("/api/v1/admin/orders/{$order->id}/verify-payment?tenant_id=" . TEST_TENANT_UUID, [
        'action' => 'reject',
        'notes'  => 'Comprobante bancario borroso e ilegible',
    ]);

    $response->assertStatus(200)
        ->assertJson([
            'status' => 'success',
        ]);

    restoreTenantContext();

    $freshOrder = Order::find($order->id);
    expect($freshOrder->status)->toBe('rejected');

    // El stock debe permanecer intacto en 10
    $freshVariant = ProductVariant::find($variant->id);
    expect($freshVariant->stock)->toBe(10);

    $order->delete();
    $variant->delete();
});