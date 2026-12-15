export interface ActivityLogEntry {
  date_formatted: string;
  type_code: string;
  type_label: string;
  reference: string;
  customer_name: string;
  detail: string;
  payment_method: string;
  amount_usd: string;
  amount_ves: string;
}

export interface TaxSalesLedgerEntry {
  order_number: string;
  date: string;
  customer: string;
  modality: string;
  bcv_rate: string;
  exempt_ves: string;
  taxable_ves: string;
  tax_ves: string;
  total_ves: string;
  total_usd: string;
  tax_usd: string;
}

export interface TaxPurchasesLedgerEntry {
  order_number: string;
  invoice_number: string;
  control_number: string;
  invoice_date: string;
  supplier_name: string;
  supplier_rif: string;
  bcv_rate: string;
  subtotal_ves: string;
  tax_ves: string;
  total_ves: string;
  tax_usd: string;
  total_usd: string;
}

export interface DashboardActivityItem {
  date_formatted: string;
  type_code: 'cash_sale' | 'credit_sale' | 'credit_payment' | 'rejected';
  type_label: string;
  reference: string;
  customer_name: string;
  detail: string;
  payment_method: string;
  status: string;
  amount_usd: string;
  amount_ves: string;
}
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
  margin_pct?: string;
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
  activity_log?: ActivityLogEntry[];
  total_sales: string;
  total_sales_ves: string;
  net_sales?: string;
  cash_sales_usd?: string;
  cash_orders_count?: number;
  credit_sales_usd?: string;
  credit_orders_count?: number;
  total_cost: string;
  net_profit: string;
  profit_margin_pct: string;
  paid_orders_count: number;
  pending_orders: number;
  average_ticket: string;
  inventory_cost_value: string;
  inventory_retail_value: string;
  accounts_receivable_usd: string;
  accounts_receivable_ves: string;
  debtors_count: number;
  exchange_rate: ExchangeRateInfo;
  category_breakdown: CategoryFinancialBreakdown[];
  period_range: PeriodRangeInfo;
  low_stock_alerts: LowStockAlert[];
  has_transactions: boolean;
  tax_summary?: PeriodTaxSummary;
}

export interface DashboardSummaryResponse {
  success: boolean;
  data: DashboardSummary;
}

export interface PeriodTaxRateItem {
  tax_rate: string;
  label: string;
  base_usd: string;
  tax_usd: string;
  tax_ves: string;
  items_count: number;
}

export interface PeriodTaxSummary {
  exempt_sales_usd: string;
  exempt_sales_ves: string;
  taxable_base_usd: string;
  taxable_base_ves: string;
  total_tax_usd: string;
  total_tax_ves: string;
  cash_tax_usd: string;
  credit_tax_usd: string;
  credit_fiscal_usd?: string;
  credit_fiscal_ves?: string;
  credit_fiscal_invoices_count?: number;
  net_vat_payable_ves?: string;
  net_vat_payable_usd?: string;
  is_credit_surplus?: boolean;
  sales_ledger?: TaxSalesLedgerEntry[];
  purchases_ledger?: TaxPurchasesLedgerEntry[];
  by_rate: PeriodTaxRateItem[];
}