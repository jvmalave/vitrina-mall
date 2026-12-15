<?php

declare(strict_types=1);

namespace App\DTOs;

final readonly class DashboardSummaryDTO
{
    public function __construct(
        public string $totalSales,
        public string $totalSalesVes,
        public string $totalCost,
        public string $netProfit,
        public string $profitMarginPct,
        public int $paidOrdersCount,
        public int $pendingOrders,
        public string $averageTicket,
        public string $inventoryCostValue,
        public string $inventoryRetailValue,
        public string $accountsReceivableUsd,
        public string $accountsReceivableVes,
        public int $debtorsCount,
        public array $exchangeRate,
        public array $categoryBreakdown,
        public array $activityLog,
        public array $periodRange,
        public array $lowStockAlerts,
        public bool $hasTransactions,
        public array $taxSummary = [],
        public string $netSales = '0.0000',
        public string $cashSalesUsd = '0.0000',
        public int $cashOrdersCount = 0,
        public string $creditSalesUsd = '0.0000',
        public int $creditOrdersCount = 0,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'total_sales'             => $this->totalSales,
            'total_sales_ves'         => $this->totalSalesVes,
            'total_cost'              => $this->totalCost,
            'net_profit'              => $this->netProfit,
            'profit_margin_pct'       => $this->profitMarginPct,
            'paid_orders_count'       => $this->paidOrdersCount,
            'pending_orders'          => $this->pendingOrders,
            'average_ticket'          => $this->averageTicket,
            'inventory_cost_value'    => $this->inventoryCostValue,
            'inventory_retail_value'  => $this->inventoryRetailValue,
            'accounts_receivable_usd' => $this->accountsReceivableUsd,
            'accounts_receivable_ves' => $this->accountsReceivableVes,
            'debtors_count'           => $this->debtorsCount,
            'exchange_rate'           => $this->exchangeRate,
            'category_breakdown'      => $this->categoryBreakdown,
            'activity_log'            => $this->activityLog,
            'period_range'            => $this->periodRange,
            'low_stock_alerts'        => array_map(
                static fn (LowStockAlertDTO $alert): array => $alert->toArray(),
                $this->lowStockAlerts
            ),
            'has_transactions'        => $this->hasTransactions,
            'tax_summary'             => $this->taxSummary,
            'net_sales'               => $this->netSales,
            'cash_sales_usd'          => $this->cashSalesUsd,
            'cash_orders_count'       => $this->cashOrdersCount,
            'credit_sales_usd'        => $this->creditSalesUsd,
            'credit_orders_count'     => $this->creditOrdersCount,
        ];
    }
}
