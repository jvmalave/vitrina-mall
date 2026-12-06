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

    public function __construct(
        private readonly BcvExchangeRateService $bcvRateService,
    ) {}

    /**
     * Consolida las métricas financieras (ventas, inversión, ganancia neta, desglose por categoría)
     * y alertas de stock del esquema activo del tenant acotadas al período solicitado.
     */
    public function aggregateMetrics(
        string $period = 'all',
        ?string $fromDate = null,
        ?string $toDate = null
    ): DashboardSummaryDTO {
        [$startUtc, $endUtc, $normalizedPeriod, $displayFrom, $displayTo] = $this->resolveDateWindow($period, $fromDate, $toDate);

        // 1. Ventas Confirmadas (status = paid) en el rango seleccionado
        $paidQuery = DB::table('orders')
            ->whereRaw('LOWER(status) = ?', ['paid']);

        if ($startUtc !== null && $endUtc !== null) {
            $paidQuery->whereBetween('created_at', [$startUtc, $endUtc]);
        }

        $paidStats = $paidQuery
            ->selectRaw('COUNT(*) as paid_count, COALESCE(SUM(grand_total), 0) as total_sales')
            ->first();

        $paidCount = (int) ($paidStats->paid_count ?? 0);
        $totalSales = bcadd((string) ($paidStats->total_sales ?? '0'), '0', 4);

        // 2. Pedidos Pendientes (activos en cola o en el rango)
        $pendingQuery = DB::table('orders')
            ->whereRaw('LOWER(status) = ?', ['pending']);
        if ($startUtc !== null && $endUtc !== null) {
            $pendingQuery->whereBetween('created_at', [$startUtc, $endUtc]);
        }
        $pendingOrders = (int) $pendingQuery->count();

        $averageTicket = $paidCount > 0
            ? bcdiv($totalSales, (string) $paidCount, 4)
            : '0.0000';

        // 3. Cálculo de Inversión (Costo de artículos vendidos) y Desglose por Categoría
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
            ->whereRaw('LOWER(o.status) = ?', ['paid']);

        if ($startUtc !== null && $endUtc !== null) {
            $itemsQuery->whereBetween('o.created_at', [$startUtc, $endUtc]);
        }

        $soldRows = $itemsQuery
            ->selectRaw("
                COALESCE(c.id, 0) as category_id,
                COALESCE(c.name, 'General') as category_name,
                COALESCE(SUM(oi.quantity), 0) as units_sold,
                COALESCE(SUM(oi.line_subtotal), 0) as gross_revenue,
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

            $categorySalesMap[$catKey] = [
                'category_name' => $catKey,
                'units_sold'    => (int) $row->units_sold,
                'sales_usd'     => $rowRev,
                'cost_usd'      => $rowCost,
                'profit_usd'    => bcsub($rowRev, $rowCost, 4),
            ];
        }

        $netProfit = bcsub($totalSales, $totalCost, 4);
        $profitMarginPct = bccomp($totalSales, '0.0000', 4) === 1
            ? bcmul(bcdiv($netProfit, $totalSales, 6), '100', 2)
            : '0.00';

        // 4. Valorización del Inventario Restante (al Costo y al Precio de Venta) por Categoría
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

        // Consolidar desglose por categoría combinando ventas + inventario restante
        $allCategoryNames = array_unique(array_merge(array_keys($categorySalesMap), array_keys($categoryInvMap)));
        $categoryBreakdown = [];
        foreach ($allCategoryNames as $catName) {
            $s = $categorySalesMap[$catName] ?? [
                'category_name' => $catName,
                'units_sold'    => 0,
                'sales_usd'     => '0.0000',
                'cost_usd'      => '0.0000',
                'profit_usd'    => '0.0000',
            ];
            $i = $categoryInvMap[$catName] ?? [
                'remaining_units'        => 0,
                'remaining_cost_value'   => '0.0000',
                'remaining_retail_value' => '0.0000',
            ];

            $categoryBreakdown[] = array_merge($s, $i);
        }

        // Ordenar categorías por ventas descendentes
        usort($categoryBreakdown, static fn (array $a, array $b): int => bccomp($b['sales_usd'], $a['sales_usd'], 4));

        // 5. Tasa Oficial BCV Vigente y conversión de ventas a Bolívares
        $bcvInfo = $this->bcvRateService->getCurrentRate();
        $totalSalesVes = $this->bcvRateService->convertUsdToVes($totalSales, $bcvInfo['rate_ves'], 2);

        // 6. Extracción de variantes con existencias críticas
        $lowStockVariants = $this->extractLowStockVariants();

        // Verificar si existen órdenes históricas en la tienda para evitar Empty State falso al filtrar "Hoy"
        $totalHistoricalOrders = (int) DB::table('orders')->count();
        $hasTransactions = ($totalHistoricalOrders > 0 || $paidCount > 0 || $pendingOrders > 0);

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
            exchangeRate: $bcvInfo,
            categoryBreakdown: $categoryBreakdown,
            periodRange: [
                'period' => $normalizedPeriod,
                'from'   => $displayFrom,
                'to'     => $displayTo,
            ],
            lowStockAlerts: $lowStockVariants,
            hasTransactions: $hasTransactions,
        );
    }

    /**
     * Resuelve el rango cronológico en UTC a partir de la zona operativa America/Caracas.
     *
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
}
