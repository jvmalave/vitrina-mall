<?php

declare(strict_types=1);

namespace App\DTOs;

final readonly class DashboardSummaryDTO
{
    /**
     * @param string $totalSales Ventas brutas confirmadas en USD (numeric 12,4)
     * @param string $totalSalesVes Equivalente en Bolívares a tasa BCV vigente
     * @param string $totalCost Inversión / costo de mercancía vendida en USD (numeric 12,4)
     * @param string $netProfit Ganancia neta obtenida en USD (numeric 12,4)
     * @param string $profitMarginPct Margen porcentual de ganancia (numeric 6,2)
     * @param int $paidOrdersCount Cantidad de pedidos confirmados en el período
     * @param int $pendingOrders Cantidad de pedidos pendientes de verificación
     * @param string $averageTicket Ticket promedio por pedido confirmado en USD
     * @param string $inventoryCostValue Valorización del inventario actual al costo (USD)
     * @param string $inventoryRetailValue Valorización del inventario actual a precio de venta (USD)
     * @param array<string, mixed> $exchangeRate Información de tasa BCV vigente
     * @param array<int, array<string, mixed>> $categoryBreakdown Desglose financiero por categoría
     * @param array<string, string> $periodRange Rango temporal aplicado (period, from, to)
     * @param array<LowStockAlertDTO> $lowStockAlerts Colección de variantes en riesgo de quiebre
     * @param bool $hasTransactions Indica si existen transacciones registradas
     */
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
        public array $exchangeRate,
        public array $categoryBreakdown,
        public array $periodRange,
        public array $lowStockAlerts,
        public bool $hasTransactions,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'total_sales'           => $this->totalSales,
            'total_sales_ves'       => $this->totalSalesVes,
            'total_cost'            => $this->totalCost,
            'net_profit'            => $this->netProfit,
            'profit_margin_pct'     => $this->profitMarginPct,
            'paid_orders_count'     => $this->paidOrdersCount,
            'pending_orders'        => $this->pendingOrders,
            'average_ticket'        => $this->averageTicket,
            'inventory_cost_value'  => $this->inventoryCostValue,
            'inventory_retail_value'=> $this->inventoryRetailValue,
            'exchange_rate'         => $this->exchangeRate,
            'category_breakdown'    => $this->categoryBreakdown,
            'period_range'          => $this->periodRange,
            'low_stock_alerts'      => array_map(
                static fn (LowStockAlertDTO $alert): array => $alert->toArray(),
                $this->lowStockAlerts
            ),
            'has_transactions'      => $this->hasTransactions,
        ];
    }
}
