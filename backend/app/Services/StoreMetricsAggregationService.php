<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\DashboardSummaryDTO;
use App\DTOs\LowStockAlertDTO;
use App\Services\Tenant\BcvExchangeRateService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class StoreMetricsAggregationService
{
    private const DEFAULT_LOW_STOCK_THRESHOLD = 5;

    /**
     * Estados que representan ventas cerradas (de contado o a crédito otorgado).
     */
    private const RECOGNIZED_SALE_STATUSES = ['paid', 'processing', 'completed', 'credit_pending'];

    public function __construct(
        private readonly BcvExchangeRateService $bcvRateService,
    ) {}

    public function aggregateMetrics(
        string $period = 'all',
        ?string $fromDate = null,
        ?string $toDate = null
    ): DashboardSummaryDTO {
        [$startUtc, $endUtc, $normalizedPeriod, $displayFrom, $displayTo] = $this->resolveDateWindow($period, $fromDate, $toDate);

        // 1. Ventas Cerradas (Contado + Crédito) en el rango seleccionado
        $salesQuery = DB::table('orders')
            ->whereIn(DB::raw('LOWER(status)'), self::RECOGNIZED_SALE_STATUSES);

        if ($startUtc !== null && $endUtc !== null) {
            $salesQuery->whereBetween('created_at', [$startUtc, $endUtc]);
        }

        $salesStats = $salesQuery
            ->selectRaw("
                COUNT(*) as sales_count,
                COALESCE(SUM(grand_total), 0) as total_sales,
                COALESCE(SUM(COALESCE(tax_amount, 0)), 0) as total_tax,
                COUNT(*) FILTER (WHERE LOWER(status) = 'credit_pending' OR LOWER(payment_method) = 'pos_credit') as credit_count,
                COALESCE(SUM(grand_total) FILTER (WHERE LOWER(status) = 'credit_pending' OR LOWER(payment_method) = 'pos_credit'), 0) as credit_sales,
                COALESCE(SUM(grand_total_ves), 0) as total_sales_ves_frozen,
                COUNT(*) FILTER (WHERE grand_total_ves IS NOT NULL) as frozen_ves_count
            ")
            ->first();

        $paidCount = (int) ($salesStats->sales_count ?? 0);
        $totalSales = bcadd((string) ($salesStats->total_sales ?? '0'), '0', 4);
        $totalTaxPeriod = bcadd((string) ($salesStats->total_tax ?? '0'), '0', 4);
        $netSales = bcsub($totalSales, $totalTaxPeriod, 4);
        $creditOrdersCount = (int) ($salesStats->credit_count ?? 0);
        $creditSalesUsd = bcadd((string) ($salesStats->credit_sales ?? '0'), '0', 4);
        $cashOrdersCount = max(0, $paidCount - $creditOrdersCount);
        $cashSalesUsd = bcsub($totalSales, $creditSalesUsd, 4);

        // 2. Pedidos Pendientes de Verificación Bancaria (Pago Móvil)
        $pendingQuery = DB::table('orders')
            ->whereRaw('LOWER(status) = ?', ['pending']);
        if ($startUtc !== null && $endUtc !== null) {
            $pendingQuery->whereBetween('created_at', [$startUtc, $endUtc]);
        }
        $pendingOrders = (int) $pendingQuery->count();

        $averageTicket = $paidCount > 0
            ? bcdiv($totalSales, (string) $paidCount, 4)
            : '0.0000';

        // 3. Inversión (Costo de artículos vendidos) y Desglose por Categoría
        $hasUnitCostCol = Schema::hasColumn('order_items', 'unit_cost');
        $hasCostPriceCol = Schema::hasColumn('product_variants', 'cost_price');

        $costExpr = $hasUnitCostCol && $hasCostPriceCol
            ? 'COALESCE(NULLIF(oi.unit_cost, 0), pv.cost_price, 0)'
            : ($hasCostPriceCol ? 'COALESCE(pv.cost_price, 0)' : '0');

        $itemsQuery = DB::table('order_items as oi')
            ->join('orders as o', 'o.id', '=', 'oi.order_id')
            ->leftJoin('product_variants as pv', 'pv.id', '=', 'oi.variant_id')
            ->leftJoin('products as p', 'p.id', '=', 'pv.product_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->whereIn(DB::raw('LOWER(o.status)'), self::RECOGNIZED_SALE_STATUSES);

        if ($startUtc !== null && $endUtc !== null) {
            $itemsQuery->whereBetween('o.created_at', [$startUtc, $endUtc]);
        }

        $soldRows = $itemsQuery
            ->selectRaw("
                COALESCE(c.id, 0) as category_id,
                COALESCE(c.name, 'General') as category_name,
                COALESCE(SUM(oi.quantity), 0) as units_sold,
                COALESCE(SUM(
                    CASE
                        WHEN COALESCE(o.subtotal, 0) > 0
                        THEN (oi.line_subtotal / o.subtotal) * (o.grand_total - COALESCE(o.tax_amount, 0))
                        ELSE (oi.line_subtotal - COALESCE(oi.tax_amount, 0))
                    END
                ), 0) as gross_revenue,
                COALESCE(SUM(oi.quantity * ({$costExpr})), 0) as total_cost
            ")
            ->groupBy('c.id', 'c.name')
            ->get();

        $totalCost = '0.0000';
        $categorySalesMap = [];

        foreach ($soldRows as $row) {
            $catKey = (string) $row->category_name;
            $rowRev = bcadd((string) $row->gross_revenue, '0', 4);
            $rowCost = bcadd((string) $row->total_cost, '0', 4);
            $totalCost = bcadd($totalCost, $rowCost, 4);

            $rowProfit = bcsub($rowRev, $rowCost, 4);
            $rowMargin = bccomp($rowRev, '0.0000', 4) === 1
                ? bcmul(bcdiv($rowProfit, $rowRev, 6), '100', 2)
                : '0.00';

            $categorySalesMap[$catKey] = [
                'category_name' => $catKey,
                'units_sold'    => (int) $row->units_sold,
                'sales_usd'     => $rowRev,
                'cost_usd'      => $rowCost,
                'profit_usd'    => $rowProfit,
                'margin_pct'    => $rowMargin,
            ];
        }

        $netProfit = bcsub($netSales, $totalCost, 4);
        $profitMarginPct = bccomp($netSales, '0.0000', 4) === 1
            ? bcmul(bcdiv($netProfit, $netSales, 6), '100', 2)
            : '0.00';

        // 4. Valorización del Inventario Restante por Categoría
        $invCostExpr = $hasCostPriceCol ? 'COALESCE(pv.cost_price, 0)' : '0';
        $invRows = DB::table('product_variants as pv')
            ->leftJoin('products as p', 'p.id', '=', 'pv.product_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->where('pv.is_active', true)
            ->selectRaw("
                COALESCE(c.name, 'General') as category_name,
                COALESCE(SUM(pv.stock), 0) as remaining_units,
                COALESCE(SUM(pv.stock * ({$invCostExpr})), 0) as inv_cost_value,
                COALESCE(SUM(pv.stock * pv.price), 0) as inv_retail_value
            ")
            ->groupBy('c.name')
            ->get();

        $inventoryCostValue = '0.0000';
        $inventoryRetailValue = '0.0000';
        $categoryInvMap = [];

        foreach ($invRows as $inv) {
            $catKey = (string) $inv->category_name;
            $cVal = bcadd((string) $inv->inv_cost_value, '0', 4);
            $rVal = bcadd((string) $inv->inv_retail_value, '0', 4);

            $inventoryCostValue = bcadd($inventoryCostValue, $cVal, 4);
            $inventoryRetailValue = bcadd($inventoryRetailValue, $rVal, 4);

            $categoryInvMap[$catKey] = [
                'remaining_units'        => (int) $inv->remaining_units,
                'remaining_cost_value'   => $cVal,
                'remaining_retail_value' => $rVal,
            ];
        }

        $allCategoryNames = array_unique(array_merge(array_keys($categorySalesMap), array_keys($categoryInvMap)));
        $categoryBreakdown = [];
        foreach ($allCategoryNames as $catName) {
            $s = $categorySalesMap[$catName] ?? [
                'category_name' => $catName,
                'units_sold'    => 0,
                'sales_usd'     => '0.0000',
                'cost_usd'      => '0.0000',
                'profit_usd'    => '0.0000',
                'margin_pct'    => '0.00',
            ];
            $i = $categoryInvMap[$catName] ?? [
                'remaining_units'        => 0,
                'remaining_cost_value'   => '0.0000',
                'remaining_retail_value' => '0.0000',
            ];

            $categoryBreakdown[] = array_merge($s, $i);
        }

        usort($categoryBreakdown, static fn (array $a, array $b): int => bccomp($b['sales_usd'], $a['sales_usd'], 4));

        // 5. Tasa Oficial BCV y Cartera en Crédito
        $bcvInfo = $this->bcvRateService->getCurrentRate();
        $totalSalesVes = ((int) ($salesStats->frozen_ves_count ?? 0) > 0 && (int) ($salesStats->frozen_ves_count ?? 0) === $paidCount)
            ? bcadd((string) ($salesStats->total_sales_ves_frozen ?? '0'), '0', 2)
            : $this->bcvRateService->convertUsdToVes($totalSales, $bcvInfo['rate_ves'], 2);

        $accountsReceivableUsd = '0.0000';
        $debtorsCount = 0;
        if (Schema::hasTable('customers')) {
            $recStats = DB::table('customers')
                ->where('is_active', true)
                ->selectRaw('COUNT(*) FILTER (WHERE current_balance > 0) as debtors_count, COALESCE(SUM(current_balance), 0) as total_rec')
                ->first();
            $accountsReceivableUsd = bcadd((string) ($recStats->total_rec ?? '0'), '0', 4);
            $debtorsCount = (int) ($recStats->debtors_count ?? 0);
        }
        $accountsReceivableVes = $this->bcvRateService->convertUsdToVes($accountsReceivableUsd, $bcvInfo['rate_ves'], 2);

        // 6. Bitácora Cronológica de Operaciones del Período (Ventas Contado, Crédito y Abonos)
        $activityLog = $this->buildPeriodActivityLog($startUtc, $endUtc, $bcvInfo['rate_ves']);

        // 7. Alertas de stock bajo y Resumen Tributario (Libro de Ventas del Período)
        $lowStockVariants = $this->extractLowStockVariants();
        $taxSummary = $this->buildPeriodTaxSummary($startUtc, $endUtc, $bcvInfo['rate_ves']);

        $totalHistoricalOrders = (int) DB::table('orders')->count();
        $hasTransactions = ($totalHistoricalOrders > 0 || $paidCount > 0 || $pendingOrders > 0 || count($activityLog) > 0);

        return new DashboardSummaryDTO(
            totalSales: $totalSales,
            totalSalesVes: $totalSalesVes,
            totalCost: $totalCost,
            netProfit: $netProfit,
            profitMarginPct: $profitMarginPct,
            paidOrdersCount: $paidCount,
            pendingOrders: $pendingOrders,
            averageTicket: $averageTicket,
            inventoryCostValue: $inventoryCostValue,
            inventoryRetailValue: $inventoryRetailValue,
            accountsReceivableUsd: $accountsReceivableUsd,
            accountsReceivableVes: $accountsReceivableVes,
            debtorsCount: $debtorsCount,
            exchangeRate: $bcvInfo,
            categoryBreakdown: $categoryBreakdown,
            activityLog: $activityLog,
            periodRange: [
                'period' => $normalizedPeriod,
                'from'   => $displayFrom,
                'to'     => $displayTo,
            ],
            lowStockAlerts: $lowStockVariants,
            hasTransactions: $hasTransactions,
            taxSummary: $taxSummary,
            netSales: $netSales,
            cashSalesUsd: $cashSalesUsd,
            cashOrdersCount: $cashOrdersCount,
            creditSalesUsd: $creditSalesUsd,
            creditOrdersCount: $creditOrdersCount,
        );
    }

    /**
     * Construye el libro diario de operaciones del comercio dentro del rango seleccionado,
     * unificando ventas de contado, ventas a crédito y abonos a cuentas por cobrar.
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildPeriodActivityLog(?Carbon $startUtc, ?Carbon $endUtc, string $bcvRateVes): array
    {
        $entries = [];
        $tz = 'America/Caracas';

        // A) Órdenes registradas en el período
        $ordersQ = DB::table('orders')
            ->orderByDesc('created_at')
            ->limit(100);

        if ($startUtc !== null && $endUtc !== null) {
            $ordersQ->whereBetween('created_at', [$startUtc, $endUtc]);
        }

        $orders = $ordersQ->get();
        $orderIds = $orders->pluck('id')->all();

        $itemsByOrder = [];
        if (! empty($orderIds)) {
            $allItems = DB::table('order_items')
                ->whereIn('order_id', $orderIds)
                ->get();
            foreach ($allItems as $it) {
                $itemsByOrder[$it->order_id][] = "{$it->quantity}x {$it->product_name}";
            }
        }

        foreach ($orders as $o) {
            $status = strtolower((string) $o->status);
            $method = strtolower((string) $o->payment_method);
            $isCredit = ($status === 'credit_pending' || $method === 'pos_credit');

            $typeLabel = $isCredit
                ? 'Venta a Crédito'
                : ($status === 'rejected' ? 'Pedido Rechazado' : ($status === 'pending' ? 'Pedido por Verificar' : 'Venta Contado'));

            $typeCode = $isCredit ? 'credit_sale' : ($status === 'rejected' ? 'rejected' : 'cash_sale');

            $methodLabel = match ($method) {
                'pos_credit'     => 'Crédito / Fiado',
                'pos_cash_usd'   => 'Efectivo ($)',
                'pos_cash_ves'   => 'Efectivo (Bs.)',
                'pos_pago_movil' => 'Pago Móvil POS',
                'pos_debit_card' => 'Punto / Biopago',
                'pos_zelle'      => 'Zelle',
                'pos_binance'    => 'Binance Pay',
                'pos_mixed'      => 'Pago Mixto',
                'pago_movil'     => 'Pago Móvil Web',
                'stripe'         => 'Tarjeta (Stripe)',
                default          => strtoupper($method),
            };

            $itemsSummary = isset($itemsByOrder[$o->id])
                ? implode(', ', $itemsByOrder[$o->id])
                : 'Orden comercial';

            $amtUsd = bcadd((string) $o->grand_total, '0', 2);
            $amtVes = $this->bcvRateService->convertUsdToVes($amtUsd, $bcvRateVes, 2);
            $createdCaracas = Carbon::parse((string) $o->created_at)->setTimezone($tz);

            $entries[] = [
                'timestamp_sort' => $createdCaracas->timestamp,
                'date_formatted' => $createdCaracas->format('d/m/Y h:i A'),
                'type_code'      => $typeCode,
                'type_label'     => $typeLabel,
                'reference'      => (string) $o->order_number,
                'customer_name'  => (string) ($o->customer_name ?: 'Cliente Mostrador'),
                'detail'         => $itemsSummary,
                'payment_method' => $methodLabel,
                'status'         => strtoupper($status),
                'amount_usd'     => $amtUsd,
                'amount_ves'     => $amtVes,
            ];
        }

        // B) Abonos a Cuentas por Cobrar recibidos en el período
        if (Schema::hasTable('customer_ledger_entries') && Schema::hasTable('customers')) {
            $abonosQ = DB::table('customer_ledger_entries as cle')
                ->join('customers as c', 'c.id', '=', 'cle.customer_id')
                ->where('cle.type', 'payment')
                ->orderByDesc('cle.created_at')
                ->limit(100)
                ->select([
                    'cle.id',
                    'cle.amount',
                    'cle.payment_method',
                    'cle.reference',
                    'cle.notes',
                    'cle.created_at',
                    'c.full_name as customer_name',
                ]);

            if ($startUtc !== null && $endUtc !== null) {
                $abonosQ->whereBetween('cle.created_at', [$startUtc, $endUtc]);
            }

            foreach ($abonosQ->get() as $ab) {
                $m = strtolower((string) ($ab->payment_method ?? 'cash_usd'));
                $mLabel = match ($m) {
                    'cash_usd', 'pos_cash_usd'     => 'Efectivo ($)',
                    'cash_ves', 'pos_cash_ves'     => 'Efectivo (Bs.)',
                    'pago_movil', 'pos_pago_movil' => 'Pago Móvil',
                    'debit_card', 'pos_debit_card' => 'Punto / Biopago',
                    'transfer'                     => 'Transferencia',
                    default                        => strtoupper($m),
                };

                $amtUsd = bcadd((string) $ab->amount, '0', 2);
                $amtVes = $this->bcvRateService->convertUsdToVes($amtUsd, $bcvRateVes, 2);
                $createdCaracas = Carbon::parse((string) $ab->created_at)->setTimezone($tz);
                $noteTxt = (string) ($ab->notes ?: 'Abono a cuenta por cobrar');
                if (! empty($ab->reference)) {
                    $noteTxt .= " · Ref: {$ab->reference}";
                }

                $entries[] = [
                    'timestamp_sort' => $createdCaracas->timestamp,
                    'date_formatted' => $createdCaracas->format('d/m/Y h:i A'),
                    'type_code'      => 'credit_payment',
                    'type_label'     => 'Abono Crédito',
                    'reference'      => 'ABONO-' . str_pad((string) $ab->id, 4, '0', STR_PAD_LEFT),
                    'customer_name'  => (string) $ab->customer_name,
                    'detail'         => $noteTxt,
                    'payment_method' => $mLabel,
                    'status'         => 'ABONO_RECIBIDO',
                    'amount_usd'     => $amtUsd,
                    'amount_ves'     => $amtVes,
                ];
            }
        }

        usort($entries, static fn (array $a, array $b): int => $b['timestamp_sort'] <=> $a['timestamp_sort']);

        return array_slice($entries, 0, 80);
    }

    /**
     * @return array{0: ?Carbon, 1: ?Carbon, 2: string, 3: string, 4: string}
     */
    private function resolveDateWindow(string $period, ?string $fromDate, ?string $toDate): array
    {
        $tz = 'America/Caracas';
        $nowLocal = Carbon::now($tz);
        $normalized = strtolower(trim($period));

        if ($normalized === 'custom' && $fromDate && $toDate) {
            try {
                $startLocal = Carbon::parse($fromDate, $tz)->startOfDay();
                $endLocal = Carbon::parse($toDate, $tz)->endOfDay();
                if ($endLocal->lt($startLocal)) {
                    [$startLocal, $endLocal] = [$endLocal->copy()->startOfDay(), $startLocal->copy()->endOfDay()];
                }
                return [
                    $startLocal->copy()->utc(),
                    $endLocal->copy()->utc(),
                    'custom',
                    $startLocal->toDateString(),
                    $endLocal->toDateString(),
                ];
            } catch (\Throwable) {
                $normalized = 'all';
            }
        }

        return match ($normalized) {
            'today' => [
                $nowLocal->copy()->startOfDay()->utc(),
                $nowLocal->copy()->endOfDay()->utc(),
                'today',
                $nowLocal->toDateString(),
                $nowLocal->toDateString(),
            ],
            'week' => [
                $nowLocal->copy()->startOfWeek(Carbon::MONDAY)->startOfDay()->utc(),
                $nowLocal->copy()->endOfDay()->utc(),
                'week',
                $nowLocal->copy()->startOfWeek(Carbon::MONDAY)->toDateString(),
                $nowLocal->toDateString(),
            ],
            'month' => [
                $nowLocal->copy()->startOfMonth()->startOfDay()->utc(),
                $nowLocal->copy()->endOfDay()->utc(),
                'month',
                $nowLocal->copy()->startOfMonth()->toDateString(),
                $nowLocal->toDateString(),
            ],
            default => [
                null,
                null,
                'all',
                '',
                $nowLocal->toDateString(),
            ],
        };
    }

    /**
     * @return array<LowStockAlertDTO>
     */
    private function extractLowStockVariants(): array
    {
        $records = DB::table('product_variants as pv')
            ->leftJoin('products as p', 'p.id', '=', 'pv.product_id')
            ->whereRaw('pv.stock <= COALESCE(pv.low_stock_threshold, ?)', [self::DEFAULT_LOW_STOCK_THRESHOLD])
            ->where('pv.is_active', true)
            ->orderBy('pv.stock', 'asc')
            ->select([
                'pv.id as variant_id',
                'pv.sku',
                'pv.stock',
                'pv.low_stock_threshold',
                'p.name as product_name',
            ])
            ->get();

        $alerts = [];

        foreach ($records as $variant) {
            $productName = $variant->product_name ?? 'Producto General';
            $threshold = (int) ($variant->low_stock_threshold ?? self::DEFAULT_LOW_STOCK_THRESHOLD);

            $alerts[] = new LowStockAlertDTO(
                variantId: (int) $variant->variant_id,
                sku: (string) $variant->sku,
                productName: (string) $productName,
                currentStock: (int) $variant->stock,
                lowStockThreshold: $threshold,
                isDepleted: (int) $variant->stock === 0,
            );
        }

        return $alerts;
    }

    /**
     * Construye el Resumen Tributario (Libro de Ventas) del período seleccionado.
     * Incluye el 100% del Débito Fiscal (IVA) causado en ventas de contado y ventas a crédito
     * facturadas dentro del rango, conforme a la Ley de IVA venezolana.
     *
     * @return array<string, mixed>
     */
    private function buildPeriodTaxSummary(?Carbon $startUtc, ?Carbon $endUtc, string $bcvRateVes): array
    {
        $ordersQ = DB::table('orders')
            ->whereIn(DB::raw('LOWER(status)'), self::RECOGNIZED_SALE_STATUSES);

        if ($startUtc !== null && $endUtc !== null) {
            $ordersQ->whereBetween('created_at', [$startUtc, $endUtc]);
        }

        $orders = $ordersQ->get();
        $orderIds = $orders->pluck('id')->all();

        $exemptTotal = '0.0000';
        $taxableTotal = '0.0000';
        $taxTotal = '0.0000';
        $exemptTotalVes = '0.00';
        $taxableTotalVes = '0.00';
        $taxTotalVes = '0.00';
        $cashTaxTotal = '0.0000';
        $creditTaxTotal = '0.0000';
        $salesLedger = [];

        foreach ($orders as $o) {
            $oTax = bcadd((string) ($o->tax_amount ?? '0'), '0', 4);
            $oExempt = bcadd((string) ($o->exempt_subtotal ?? '0'), '0', 4);
            $oTaxable = bcadd((string) ($o->taxable_subtotal ?? '0'), '0', 4);

            // Compatibilidad con órdenes previas que no tenían exempt/taxable poblados
            if (bccomp($oExempt, '0.0000', 4) === 0 && bccomp($oTaxable, '0.0000', 4) === 0) {
                $netOrder = bcsub((string) $o->grand_total, $oTax, 4);
                if (bccomp($oTax, '0.0000', 4) === 1) {
                    $oTaxable = $netOrder;
                } else {
                    $oExempt = $netOrder;
                }
            }

            $exemptTotal = bcadd($exemptTotal, $oExempt, 4);
            $taxableTotal = bcadd($taxableTotal, $oTaxable, 4);
            $taxTotal = bcadd($taxTotal, $oTax, 4);

            // Inmutabilidad en Bs.: usar montos congelados al facturar; fallback a tasa actual solo para órdenes legacy
            $oExemptVes = isset($o->exempt_subtotal_ves) && $o->exempt_subtotal_ves !== null
                ? bcadd((string) $o->exempt_subtotal_ves, '0', 2)
                : $this->bcvRateService->convertUsdToVes($oExempt, $bcvRateVes, 2);
            $oTaxableVes = isset($o->taxable_subtotal_ves) && $o->taxable_subtotal_ves !== null
                ? bcadd((string) $o->taxable_subtotal_ves, '0', 2)
                : $this->bcvRateService->convertUsdToVes($oTaxable, $bcvRateVes, 2);
            $oTaxVes = isset($o->tax_amount_ves) && $o->tax_amount_ves !== null
                ? bcadd((string) $o->tax_amount_ves, '0', 2)
                : $this->bcvRateService->convertUsdToVes($oTax, $bcvRateVes, 2);

            $exemptTotalVes = bcadd($exemptTotalVes, $oExemptVes, 2);
            $taxableTotalVes = bcadd($taxableTotalVes, $oTaxableVes, 2);
            $taxTotalVes = bcadd($taxTotalVes, $oTaxVes, 2);

            $isCredit = (strtolower((string) $o->status) === 'credit_pending' || strtolower((string) $o->payment_method) === 'pos_credit');
            if ($isCredit) {
                $creditTaxTotal = bcadd($creditTaxTotal, $oTax, 4);
            } else {
                $cashTaxTotal = bcadd($cashTaxTotal, $oTax, 4);
            }

            $oGrandVes = isset($o->grand_total_ves) && $o->grand_total_ves !== null
                ? bcadd((string) $o->grand_total_ves, '0', 2)
                : $this->bcvRateService->convertUsdToVes((string) $o->grand_total, $bcvRateVes, 2);

            $salesLedger[] = [
                'order_number' => (string) ($o->order_number ?? $o->id),
                'date'         => Carbon::parse($o->created_at)->setTimezone('America/Caracas')->format('Y-m-d H:i'),
                'customer'     => (string) ($o->customer_name ?? 'Cliente Contado'),
                'modality'     => $isCredit ? 'Crédito' : 'Contado',
                'bcv_rate'     => isset($o->bcv_rate_at_sale) && (float) $o->bcv_rate_at_sale > 0
                    ? number_format((float) $o->bcv_rate_at_sale, 4, '.', '')
                    : $bcvRateVes,
                'exempt_ves'   => $oExemptVes,
                'taxable_ves'  => $oTaxableVes,
                'tax_ves'      => $oTaxVes,
                'total_ves'    => $oGrandVes,
                'total_usd'    => bcadd((string) $o->grand_total, '0', 2),
                'tax_usd'      => bcadd($oTax, '0', 2),
            ];
        }

        // Desglose por alícuota desde order_items
        $rateBreakdown = [];
        if (! empty($orderIds) && Schema::hasColumn('order_items', 'tax_rate')) {
            $rateRows = DB::table('order_items')
                ->whereIn('order_id', $orderIds)
                ->selectRaw('COALESCE(tax_rate, 0) as tax_rate, COALESCE(SUM(line_subtotal - COALESCE(tax_amount, 0)), 0) as net_base, COALESCE(SUM(tax_amount), 0) as total_tax, COUNT(*) as items_count')
                ->groupBy('tax_rate')
                ->orderBy('tax_rate', 'asc')
                ->get();

            foreach ($rateRows as $r) {
                $rateVal = (float) $r->tax_rate;
                $taxUsd = bcadd((string) $r->total_tax, '0', 2);
                if ($rateVal <= 0) {
                    $baseUsd = bcadd($exemptTotal, '0', 2);
                } else {
                    $rateFrac = bcdiv((string) $rateVal, '100', 6);
                    $baseUsd = bccomp($rateFrac, '0.000000', 6) === 1
                        ? bcdiv((string) $r->total_tax, $rateFrac, 2)
                        : bcadd((string) $r->net_base, '0', 2);
                }
                $rateBreakdown[] = [
                    'tax_rate'    => number_format($rateVal, 2, '.', ''),
                    'label'       => $rateVal <= 0 ? 'Exento / Exonerado (0% E)' : "Alícuota {$rateVal}%",
                    'base_usd'    => $baseUsd,
                    'tax_usd'     => $taxUsd,
                    'tax_ves'     => $rateVal <= 0 ? '0.00' : (count($rateRows) <= 2 ? $taxTotalVes : $this->bcvRateService->convertUsdToVes($taxUsd, $bcvRateVes, 2)),
                    'items_count' => (int) $r->items_count,
                ];
            }
        }

        $taxTotalFmt = bcadd($taxTotal, '0', 2);

        // Crédito Fiscal (IVA pagado a proveedores en Abastecimiento en el período)
        $creditFiscalUsd = '0.00';
        $creditFiscalVes = '0.00';
        $creditFiscalCount = 0;
        $purchasesLedger = [];

        if (Schema::hasTable('purchase_orders')) {
            $poQ = DB::table('purchase_orders as po')
                ->leftJoin('suppliers as s', 's.id', '=', 'po.supplier_id')
                ->whereIn('po.status', ['received', 'partially_received'])
                ->select([
                    'po.*',
                    's.business_name as supplier_name',
                    's.tax_id as supplier_tax_id',
                ])
                ->orderByDesc('po.received_at');

            if ($startUtc !== null && $endUtc !== null) {
                $poQ->whereBetween('po.received_at', [$startUtc, $endUtc]);
            }

            $poRows = $poQ->get();
            foreach ($poRows as $po) {
                $poTaxUsd = bcadd((string) ($po->tax_amount ?? '0'), '0', 2);
                if (bccomp($poTaxUsd, '0.00', 2) <= 0 && (! isset($po->tax_amount_ves) || (float) $po->tax_amount_ves <= 0)) {
                    continue;
                }
                $creditFiscalCount++;
                $creditFiscalUsd = bcadd($creditFiscalUsd, $poTaxUsd, 2);

                $poRate = (float) ($po->bcv_rate ?? 0) > 1
                    ? number_format((float) $po->bcv_rate, 4, '.', '')
                    : $bcvRateVes;

                $poSubtotalUsd = bcadd((string) ($po->subtotal ?? '0'), '0', 2);
                $poTotalUsd = bcadd((string) ($po->total_amount ?? '0'), '0', 2);

                $poSubtotalVes = isset($po->subtotal_ves) && (float) $po->subtotal_ves > 0
                    ? bcadd((string) $po->subtotal_ves, '0', 2)
                    : $this->bcvRateService->convertUsdToVes($poSubtotalUsd, $poRate, 2);

                $poTaxVes = isset($po->tax_amount_ves) && (float) $po->tax_amount_ves > 0
                    ? bcadd((string) $po->tax_amount_ves, '0', 2)
                    : $this->bcvRateService->convertUsdToVes($poTaxUsd, $poRate, 2);

                $poTotalVes = isset($po->total_amount_ves) && (float) $po->total_amount_ves > 0
                    ? bcadd((string) $po->total_amount_ves, '0', 2)
                    : bcadd($poSubtotalVes, $poTaxVes, 2);

                $creditFiscalVes = bcadd($creditFiscalVes, $poTaxVes, 2);

                $purchasesLedger[] = [
                    'order_number'   => (string) $po->order_number,
                    'invoice_number' => (string) ($po->supplier_invoice_number ?? 'S/N'),
                    'control_number' => (string) ($po->supplier_control_number ?? '—'),
                    'invoice_date'   => (string) ($po->invoice_date ?? ($po->received_at ? Carbon::parse($po->received_at)->setTimezone('America/Caracas')->toDateString() : '—')),
                    'supplier_name'  => (string) ($po->supplier_name ?? 'Proveedor'),
                    'supplier_rif'   => (string) ($po->supplier_tax_id ?? '—'),
                    'bcv_rate'       => $poRate,
                    'subtotal_ves'   => $poSubtotalVes,
                    'tax_ves'        => $poTaxVes,
                    'total_ves'      => $poTotalVes,
                    'tax_usd'        => $poTaxUsd,
                    'total_usd'      => $poTotalUsd,
                ];
            }
        }

        // Balance SENIAT: Débito Fiscal (Bs. congelados) - Crédito Fiscal (Bs. compras)
        $netVatPayableVes = bcsub($taxTotalVes, $creditFiscalVes, 2);
        $netVatPayableUsd = bcsub($taxTotalFmt, $creditFiscalUsd, 2);
        $isCreditSurplus = bccomp($netVatPayableVes, '0.00', 2) === -1;

        return [
            'exempt_sales_usd'             => bcadd($exemptTotal, '0', 2),
            'exempt_sales_ves'             => $exemptTotalVes,
            'taxable_base_usd'             => bcadd($taxableTotal, '0', 2),
            'taxable_base_ves'             => $taxableTotalVes,
            'total_tax_usd'                => $taxTotalFmt,
            'total_tax_ves'                => $taxTotalVes,
            'cash_tax_usd'                 => bcadd($cashTaxTotal, '0', 2),
            'credit_tax_usd'               => bcadd($creditTaxTotal, '0', 2),
            'credit_fiscal_usd'            => $creditFiscalUsd,
            'credit_fiscal_ves'            => $creditFiscalVes,
            'credit_fiscal_invoices_count' => $creditFiscalCount,
            'net_vat_payable_ves'          => $netVatPayableVes,
            'net_vat_payable_usd'          => $netVatPayableUsd,
            'is_credit_surplus'            => $isCreditSurplus,
            'by_rate'                      => $rateBreakdown,
            'sales_ledger'                 => array_reverse($salesLedger),
            'purchases_ledger'             => $purchasesLedger,
        ];
    }
}
