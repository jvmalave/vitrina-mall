<?php

declare(strict_types=1);

uses(Tests\TestCase::class);

use App\Services\Commerce\TaxResolutionService;
use App\Services\StoreMetricsAggregationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

test('motor tributario de 3 niveles calcula con precision BCMath en modo PVP con IVA incluido y modo Base + IVA', function () {
    $taxService = app(TaxResolutionService::class);

    $lines = [
        ['line_subtotal' => '174.0000', 'tax_rate' => '16.00'], // General 16% -> Base 150.00 + IVA 24.00
        ['line_subtotal' => '156.6000', 'tax_rate' => '8.00'],  // Reducida 8% -> Base 145.00 + IVA 11.60
        ['line_subtotal' => '95.0000',  'tax_rate' => '0.00'],  // Exento 0% E -> Base Exenta 95.00 + IVA 0.00
    ];

    // 1. Modo PVP con IVA Incluido (pricesIncludeTax = true)
    $pvpBreakdown = $taxService->calculateBreakdown($lines, '0.0000', true, true);

    expect(bccomp($pvpBreakdown['exempt_subtotal'], '95.0000', 2))->toBe(0)
        ->and(bccomp($pvpBreakdown['taxable_subtotal'], '295.0000', 2))->toBe(0)
        ->and(bccomp($pvpBreakdown['tax_amount'], '35.6000', 2))->toBe(0)
        ->and(bccomp($pvpBreakdown['grand_total'], '425.6000', 2))->toBe(0);

    // 2. Modo Base + IVA (pricesIncludeTax = false)
    $netLines = [
        ['line_subtotal' => '150.0000', 'tax_rate' => '16.00'],
        ['line_subtotal' => '145.0000', 'tax_rate' => '8.00'],
        ['line_subtotal' => '95.0000',  'tax_rate' => '0.00'],
    ];
    $baseBreakdown = $taxService->calculateBreakdown($netLines, '0.0000', true, false);

    expect(bccomp($baseBreakdown['exempt_subtotal'], '95.0000', 2))->toBe(0)
        ->and(bccomp($baseBreakdown['taxable_subtotal'], '295.0000', 2))->toBe(0)
        ->and(bccomp($baseBreakdown['tax_amount'], '35.6000', 2))->toBe(0)
        ->and(bccomp($baseBreakdown['grand_total'], '425.6000', 2))->toBe(0);
});

test('libro de ventas del dashboard consolida el 100% del IVA causado en ventas de contado y a credito del periodo', function () {
    $tenantUuid = (string) Str::uuid();
    $schemaName = 'tenant_' . str_replace('-', '_', $tenantUuid);

    DB::statement("CREATE SCHEMA IF NOT EXISTS \"{$schemaName}\"");
    DB::statement("SET search_path TO \"{$schemaName}\", public");

    try {
        DB::statement("
            CREATE TABLE orders (
                id BIGSERIAL PRIMARY KEY,
                order_number VARCHAR(50) NOT NULL,
                status VARCHAR(30) NOT NULL,
                payment_method VARCHAR(30) NOT NULL,
                customer_name VARCHAR(120) NULL,
                subtotal NUMERIC(12,4) NOT NULL DEFAULT 0,
                exempt_subtotal NUMERIC(12,4) NOT NULL DEFAULT 0,
                taxable_subtotal NUMERIC(12,4) NOT NULL DEFAULT 0,
                tax_amount NUMERIC(12,4) NOT NULL DEFAULT 0,
                grand_total NUMERIC(12,4) NOT NULL DEFAULT 0,
                bcv_rate_at_sale NUMERIC(16,4) NULL,
                exempt_subtotal_ves NUMERIC(16,2) NULL,
                taxable_subtotal_ves NUMERIC(16,2) NULL,
                tax_amount_ves NUMERIC(16,2) NULL,
                grand_total_ves NUMERIC(16,2) NULL,
                created_at TIMESTAMP NOT NULL DEFAULT NOW()
            )
        ");

        DB::statement("
            CREATE TABLE order_items (
                id BIGSERIAL PRIMARY KEY,
                order_id BIGINT NOT NULL,
                variant_id BIGINT NULL,
                product_name VARCHAR(150) NOT NULL,
                quantity INT NOT NULL DEFAULT 1,
                unit_price NUMERIC(12,4) NOT NULL DEFAULT 0,
                unit_cost NUMERIC(12,4) NOT NULL DEFAULT 0,
                line_subtotal NUMERIC(12,4) NOT NULL DEFAULT 0,
                tax_rate NUMERIC(5,2) NOT NULL DEFAULT 16.00,
                tax_amount NUMERIC(12,4) NOT NULL DEFAULT 0
            )
        ");

        DB::statement("
            CREATE TABLE product_variants (
                id BIGSERIAL PRIMARY KEY,
                product_id BIGINT NULL,
                sku VARCHAR(60) NOT NULL,
                price NUMERIC(12,4) NOT NULL DEFAULT 0,
                cost_price NUMERIC(12,4) NOT NULL DEFAULT 0,
                stock INT NOT NULL DEFAULT 10,
                low_stock_threshold INT NULL,
                is_active BOOLEAN NOT NULL DEFAULT TRUE
            )
        ");

        DB::statement("
            CREATE TABLE products (
                id BIGSERIAL PRIMARY KEY,
                category_id BIGINT NULL,
                name VARCHAR(150) NOT NULL
            )
        ");

        DB::statement("
            CREATE TABLE categories (
                id BIGSERIAL PRIMARY KEY,
                name VARCHAR(120) NOT NULL
            )
        ");

        // Venta 1: Contado ($150 base + $24 IVA 16% = $174)
        $cashOrderId = DB::table('orders')->insertGetId([
            'order_number'     => 'POS-2026-0001',
            'status'           => 'paid',
            'payment_method'   => 'pos_cash_usd',
            'customer_name'    => 'Cliente Contado',
            'subtotal'         => '174.0000',
            'exempt_subtotal'  => '0.0000',
            'taxable_subtotal' => '150.0000',
            'tax_amount'       => '24.0000',
            'grand_total'      => '174.0000',
            'created_at'       => now('UTC'),
        ]);

        DB::table('order_items')->insert([
            'order_id'      => $cashOrderId,
            'product_name'  => 'Calzado Runner Alpha',
            'quantity'      => 1,
            'unit_price'    => '174.0000',
            'unit_cost'     => '90.0000',
            'line_subtotal' => '174.0000',
            'tax_rate'      => '16.00',
            'tax_amount'    => '24.0000',
        ]);

        // Venta 2: Crédito ($145 base + $11.60 IVA 8% = $156.60, status credit_pending)
        $creditOrderId = DB::table('orders')->insertGetId([
            'order_number'     => 'POS-2026-0002',
            'status'           => 'credit_pending',
            'payment_method'   => 'pos_credit',
            'customer_name'    => 'Cliente Crédito',
            'subtotal'         => '156.6000',
            'exempt_subtotal'  => '0.0000',
            'taxable_subtotal' => '145.0000',
            'tax_amount'       => '11.6000',
            'grand_total'      => '156.6000',
            'created_at'       => now('UTC'),
        ]);

        DB::table('order_items')->insert([
            'order_id'      => $creditOrderId,
            'product_name'  => 'Zapato Deportivo Runner Pro',
            'quantity'      => 1,
            'unit_price'    => '156.6000',
            'unit_cost'     => '80.0000',
            'line_subtotal' => '156.6000',
            'tax_rate'      => '8.00',
            'tax_amount'    => '11.6000',
        ]);

        /** @var StoreMetricsAggregationService $aggService */
        $aggService = app(StoreMetricsAggregationService::class);
        $summary = $aggService->aggregateMetrics('today')->toArray();

        expect($summary['paid_orders_count'])->toBe(2)
            ->and($summary['tax_summary']['total_tax_usd'])->toBe('35.60')
            ->and($summary['tax_summary']['cash_tax_usd'])->toBe('24.00')
            ->and($summary['tax_summary']['credit_tax_usd'])->toBe('11.60')
            ->and($summary['tax_summary']['taxable_base_usd'])->toBe('295.00');
    } finally {
        DB::statement('SET search_path TO public');
        DB::statement("DROP SCHEMA IF EXISTS \"{$schemaName}\" CASCADE");
    }
});
