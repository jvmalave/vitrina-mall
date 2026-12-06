export interface LowStockAlert {
  variant_id: number;
  sku: string;
  product_name: string;
  current_stock: number;
  low_stock_threshold: number;
  is_depleted: boolean;
}

export interface CategoryFinancialBreakdown {
  category_name: string;
  units_sold: number;
  sales_usd: string;
  cost_usd: string;
  profit_usd: string;
  remaining_units: number;
  remaining_cost_value: string;
  remaining_retail_value: string;
}

export interface ExchangeRateInfo {
  rate_ves: string;
  value_date: string;
  source?: string;
}

export interface PeriodRangeInfo {
  period: string;
  from: string;
  to: string;
}

export interface DashboardSummary {
  total_sales: string;
  total_sales_ves: string;
  total_cost: string;
  net_profit: string;
  profit_margin_pct: string;
  paid_orders_count: number;
  pending_orders: number;
  average_ticket: string;
  inventory_cost_value: string;
  inventory_retail_value: string;
  exchange_rate: ExchangeRateInfo;
  category_breakdown: CategoryFinancialBreakdown[];
  period_range: PeriodRangeInfo;
  low_stock_alerts: LowStockAlert[];
  has_transactions: boolean;
}

export interface DashboardSummaryResponse {
  success: boolean;
  data: DashboardSummary;
}
