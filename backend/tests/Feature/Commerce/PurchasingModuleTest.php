<?php

declare(strict_types=1);

use App\Services\Purchasing\PurchasingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    DB::statement('SET search_path TO public;');

    $slug = 'compras-test-' . Str::lower(Str::random(6));
    $this->communityId = DB::table('tenancy.communities')->insertGetId([
        'uuid' => (string) Str::uuid(),
        'name' => 'Comunidad Compras Test',
        'slug' => $slug,
        'domain' => $slug . '.mall.local',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $tenantSlug = 'dist-encantado-' . Str::lower(Str::random(6));
    $res = $this->postJson('/api/v1/saas/tenants', [
        'community_id' => $this->communityId,
        'name' => 'Distribuidora El Encantado',
        'subdomain' => $tenantSlug,
        'owner_name' => 'Admin Compras',
        'email' => 'compras-' . Str::lower(Str::random(6)) . '@test.local',
        'owner_password' => 'Secret123!',
    ]);

    $res->assertStatus(201);
    $this->tenant = DB::table('tenancy.tenants')->where('slug', $tenantSlug)->first();
    $this->schemaName = "tenant_{$this->tenant->uuid}";

    DB::statement("SET search_path TO \"{$this->schemaName}\", public;");

    $catId = DB::table('categories')->insertGetId([
        'name' => 'Calzado',
        'slug' => 'calzado',
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $prodId = (string) Str::uuid();
    DB::table('products')->insert([
        'id' => $prodId,
        'category_id' => $catId,
        'name' => 'Zapato Urbano',
        'slug' => 'zapato-urbano',
        'base_price' => '50.0000',
        'base_cost_price' => '20.0000',
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->variantId = DB::table('product_variants')->insertGetId([
        'product_id' => $prodId,
        'sku' => 'ZAP-URB-42',
        'price' => '50.0000',
        'cost_price' => '20.0000',
        'stock' => 10,
        'low_stock_threshold' => 3,
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
});

afterEach(function (): void {
    DB::statement('SET search_path TO public;');
    if (isset($this->schemaName)) {
        DB::statement("DROP SCHEMA IF EXISTS \"{$this->schemaName}\" CASCADE;");
        DB::table('tenancy.tenants')->where('id', $this->tenant->id)->delete();
    }
    if (isset($this->communityId)) {
        DB::table('tenancy.communities')->where('id', $this->communityId)->delete();
    }
});

test('registra proveedor, emite orden de compra, recepciona recalculando costo promedio ponderado y actualiza cuentas por pagar', function (): void {
    $service = app(PurchasingService::class);

    // 1. Crear proveedor a crédito 15 días
    $supplier = $service->createSupplier([
        'tax_id' => 'J-30123456-7',
        'business_name' => 'Mayorista de Calzados Caracas C.A.',
        'contact_name' => 'Carlos Méndez',
        'phone' => '0414-1234567',
        'payment_terms' => 'credit',
        'credit_days' => 15,
    ]);

    expect($supplier->tax_id)->toBe('J-30123456-7');

    // 2. Emitir orden de compra por 10 unidades a $30.0000 + 16% IVA
    // Stock inicial: 10 uds @ $20.0000 ($200.0000)
    $order = $service->createPurchaseOrder([
        'supplier_id' => $supplier->id,
        'supplier_invoice_number' => 'FAC-00981',
        'items' => [
            [
                'variant_id' => $this->variantId,
                'quantity_ordered' => 10,
                'unit_cost' => 30.00,
                'tax_rate' => 16.00,
            ],
        ],
    ]);

    expect($order->order_number)->toBe('OC-0001')
        ->and((float) $order->subtotal)->toBe(300.0)
        ->and((float) $order->tax_amount)->toBe(48.0)
        ->and((float) $order->total_amount)->toBe(348.0);

    // 3. Recepción total de las 10 unidades:
    // Nuevo stock = 20 uds. Costo Promedio Ponderado = ((10*20) + (10*30)) / 20 = $25.0000
    $receivedOrder = $service->receivePurchaseOrder($order->id, [
        'supplier_invoice_number' => 'FAC-00981',
    ]);

    expect($receivedOrder->status)->toBe('received');

    $variant = DB::table('product_variants')->where('id', $this->variantId)->first();
    expect((int) $variant->stock)->toBe(20)
        ->and((float) $variant->cost_price)->toBe(25.0);

    // Verificar Kardex (inventory_logs)
    $log = DB::table('inventory_logs')->where('variant_id', $this->variantId)->first();
    expect($log)->not->toBeNull()
        ->and((int) $log->delta)->toBe(10)
        ->and($log->reason)->toBe('PURCHASE_RECEIPT:OC-0001');

    // Verificar Cuentas por Pagar ($348.00 pendiente)
    $overview = $service->getOverviewMetrics();
    expect($overview['accounts_payable_balance_usd'])->toBe('348.00')
        ->and($overview['monthly_input_vat_usd'])->toBe('48.00');

    // 4. Registrar abono parcial de $200.00
    $payment = $service->recordSupplierPayment($supplier->id, [
        'purchase_order_id' => $order->id,
        'amount' => 200.00,
        'payment_method' => 'pago_movil',
        'reference_number' => '998877',
    ]);

    expect((float) $payment->balance_after)->toBe(148.0);
});
