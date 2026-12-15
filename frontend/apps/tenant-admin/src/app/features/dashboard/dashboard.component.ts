import { Component, computed, inject, OnInit, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';
import {
  CategoryFinancialBreakdown,
  DashboardSummary,
  LowStockAlert
} from '../../core/models/dashboard.model';
import {
  DashboardPeriodOption,
  TenantDashboardClientService
} from '../../core/services/tenant-dashboard-client.service';

@Component({
  selector: 'app-dashboard',
  standalone: true,
  imports: [CommonModule, FormsModule, RouterLink],
  templateUrl: './dashboard.component.html',
  styleUrls: ['./dashboard.component.scss']
})
export class DashboardComponent implements OnInit {
  private readonly dashboardService = inject(TenantDashboardClientService);

  // Estado Reactivo con Angular Signals
  readonly summarySignal = signal<DashboardSummary | null>(null);
  readonly isLoading = signal<boolean>(true);
  readonly errorMessage = signal<string | null>(null);

  // Modales bajo demanda para mantener el Dashboard compacto y ejecutivo
  readonly showActivityModal = signal<boolean>(false);
  readonly activitySearchQuery = signal<string>('');
  readonly activityTypeFilter = signal<'all' | 'cash_sale' | 'credit_sale' | 'credit_payment'>('all');
  readonly activityPage = signal<number>(1);
  readonly activityPageSize = 7;

  readonly filteredActivityLog = computed(() => {
    const rows = this.summarySignal()?.activity_log || [];
    const type = this.activityTypeFilter();
    const q = this.activitySearchQuery().trim().toLowerCase();

    return rows.filter((act) => {
      if (type !== 'all' && act.type_code !== type) {
        return false;
      }
      if (!q) {
        return true;
      }
      return (
        (act.reference || '').toLowerCase().includes(q) ||
        (act.customer_name || '').toLowerCase().includes(q) ||
        (act.detail || '').toLowerCase().includes(q) ||
        (act.payment_method || '').toLowerCase().includes(q) ||
        (act.date_formatted || '').toLowerCase().includes(q) ||
        (act.type_label || '').toLowerCase().includes(q)
      );
    });
  });

  readonly activityTotalPages = computed(() =>
    Math.max(1, Math.ceil(this.filteredActivityLog().length / this.activityPageSize))
  );

  readonly paginatedActivityLog = computed(() => {
    const start = (this.activityPage() - 1) * this.activityPageSize;
    return this.filteredActivityLog().slice(start, start + this.activityPageSize);
  });

  openActivityModal(): void {
    this.activitySearchQuery.set('');
    this.activityTypeFilter.set('all');
    this.activityPage.set(1);
    this.showActivityModal.set(true);
  }

  onActivitySearchChange(value: string): void {
    this.activitySearchQuery.set(value);
    this.activityPage.set(1);
  }

  setActivityTypeFilter(type: 'all' | 'cash_sale' | 'credit_sale' | 'credit_payment'): void {
    this.activityTypeFilter.set(type);
    this.activityPage.set(1);
  }
  readonly showFiscalLedgerModal = signal<boolean>(false);
  readonly fiscalLedgerTab = signal<'sales' | 'purchases'>('sales');
  readonly fiscalSearchQuery = signal<string>('');
  readonly fiscalPage = signal<number>(1);
  readonly fiscalPageSize = 8;

  readonly filteredSalesLedger = computed(() => {
    const rows = this.summarySignal()?.tax_summary?.sales_ledger || [];
    const q = this.fiscalSearchQuery().trim().toLowerCase();
    if (!q) return rows;
    return rows.filter((r) =>
      r.order_number.toLowerCase().includes(q) ||
      r.customer.toLowerCase().includes(q) ||
      r.modality.toLowerCase().includes(q) ||
      r.date.toLowerCase().includes(q)
    );
  });

  readonly filteredPurchasesLedger = computed(() => {
    const rows = this.summarySignal()?.tax_summary?.purchases_ledger || [];
    const q = this.fiscalSearchQuery().trim().toLowerCase();
    if (!q) return rows;
    return rows.filter((p) =>
      p.invoice_number.toLowerCase().includes(q) ||
      p.control_number.toLowerCase().includes(q) ||
      p.order_number.toLowerCase().includes(q) ||
      p.supplier_name.toLowerCase().includes(q) ||
      p.supplier_rif.toLowerCase().includes(q)
    );
  });

  readonly fiscalTotalPages = computed(() => {
    const total = this.fiscalLedgerTab() === 'sales'
      ? this.filteredSalesLedger().length
      : this.filteredPurchasesLedger().length;
    return Math.max(1, Math.ceil(total / this.fiscalPageSize));
  });

  readonly paginatedSalesLedger = computed(() => {
    const start = (this.fiscalPage() - 1) * this.fiscalPageSize;
    return this.filteredSalesLedger().slice(start, start + this.fiscalPageSize);
  });

  readonly paginatedPurchasesLedger = computed(() => {
    const start = (this.fiscalPage() - 1) * this.fiscalPageSize;
    return this.filteredPurchasesLedger().slice(start, start + this.fiscalPageSize);
  });

  openFiscalLedger(tab: 'sales' | 'purchases' = 'sales'): void {
    this.fiscalLedgerTab.set(tab);
    this.fiscalSearchQuery.set('');
    this.fiscalPage.set(1);
    this.showFiscalLedgerModal.set(true);
  }

  switchFiscalTab(tab: 'sales' | 'purchases'): void {
    this.fiscalLedgerTab.set(tab);
    this.fiscalPage.set(1);
  }

  onFiscalSearchChange(value: string): void {
    this.fiscalSearchQuery.set(value);
    this.fiscalPage.set(1);
  }
  readonly showStockAlertsModal = signal<boolean>(false);

  // Filtros Temporales
  readonly selectedPeriod = signal<DashboardPeriodOption>('all');
  readonly customFrom = signal<string>(this.getTodayIsoLocal());
  readonly customTo = signal<string>(this.getTodayIsoLocal());

  // Señales Computadas Puras
  readonly criticalStockAlerts = computed<LowStockAlert[]>(() => {
    return this.summarySignal()?.low_stock_alerts ?? [];
  });

  readonly categoryBreakdown = computed<CategoryFinancialBreakdown[]>(() => {
    return this.summarySignal()?.category_breakdown ?? [];
  });

  readonly isEmptyState = computed<boolean>(() => {
    const summary = this.summarySignal();
    if (!summary) {
      return false;
    }
    return !summary.has_transactions && summary.low_stock_alerts.length === 0;
  });

  readonly periodLabel = computed<string>(() => {
    switch (this.selectedPeriod()) {
      case 'today':
        return 'Hoy';
      case 'week':
        return 'Esta Semana';
      case 'month':
        return 'Este Mes';
      case 'custom':
        return `${this.customFrom()} → ${this.customTo()}`;
      default:
        return 'Histórico Completo';
    }
  });

  ngOnInit(): void {
    this.loadSummary();
  }

  private getTodayIsoLocal(): string {
    const now = new Date();
    const y = now.getFullYear();
    const m = String(now.getMonth() + 1).padStart(2, '0');
    const d = String(now.getDate()).padStart(2, '0');
    return `${y}-${m}-${d}`;
  }

  selectPeriod(period: DashboardPeriodOption): void {
    this.selectedPeriod.set(period);
    if (period !== 'custom') {
      this.loadSummary();
    }
  }

  applyCustomRange(): void {
    if (this.customFrom() && this.customTo()) {
      this.selectedPeriod.set('custom');
      this.loadSummary();
    }
  }

  loadSummary(): void {
    this.isLoading.set(true);
    this.errorMessage.set(null);

    this.dashboardService
      .getSummary(this.selectedPeriod(), this.customFrom(), this.customTo())
      .subscribe({
        next: (summary: DashboardSummary) => {
          this.summarySignal.set(summary);
          this.isLoading.set(false);
        },
        error: () => {
          this.errorMessage.set('No fue posible sincronizar las métricas operativas del comercio.');
          this.isLoading.set(false);
        }
      });
  }

  exportExcelReport(): void {
    const summary = this.summarySignal();
    if (!summary) {
      return;
    }

    const lines: string[] = [];
    lines.push('REPORTE FINANCIERO Y OPERATIVO - VITRINA MALL');
    lines.push(`Período,${this.periodLabel()}`);
    lines.push(`Tasa Oficial BCV (Bs./USD),${summary.exchange_rate?.rate_ves ?? 'N/A'},Fecha Valor,${summary.exchange_rate?.value_date ?? ''}`);
    lines.push('');
    lines.push('RESUMEN EJECUTIVO');
    lines.push('Indicador,Valor');
    lines.push(`Ventas Confirmadas (USD),${Number(summary.total_sales).toFixed(2)}`);
    lines.push(`Ventas Confirmadas (Bs.),${Number(summary.total_sales_ves).toFixed(2)}`);
    lines.push(`Inversión / Costo de Ventas (USD),${Number(summary.total_cost).toFixed(2)}`);
    lines.push(`Ganancia Neta (USD),${Number(summary.net_profit).toFixed(2)}`);
    lines.push(`Margen de Ganancia (%),${summary.profit_margin_pct}%`);
    lines.push(`Cartera en Crédito por Cobrar (USD),${Number(summary.accounts_receivable_usd || 0).toFixed(2)}`);
    lines.push(`Pedidos Confirmados,${summary.paid_orders_count}`);
    lines.push(`Pedidos Pendientes,${summary.pending_orders}`);
    lines.push(`Ticket Promedio (USD),${Number(summary.average_ticket).toFixed(2)}`);
    lines.push(`Inventario Valorizado al Costo (USD),${Number(summary.inventory_cost_value).toFixed(2)}`);
    lines.push(`Inventario Valorizado a Venta (USD),${Number(summary.inventory_retail_value).toFixed(2)}`);
    if (summary.tax_summary) {
      lines.push('');
      lines.push('RESUMEN TRIBUTARIO (LIBRO DE VENTAS DEL PERÍODO - LEY IVA VENEZUELA)');
      lines.push(`Ventas Exentas (0% E) (USD),${Number(summary.tax_summary.exempt_sales_usd).toFixed(2)},Bs.,${summary.tax_summary.exempt_sales_ves}`);
      lines.push(`Base Imponible Gravada (USD),${Number(summary.tax_summary.taxable_base_usd).toFixed(2)},Bs.,${summary.tax_summary.taxable_base_ves}`);
      lines.push(`Total Débito Fiscal IVA Causado (USD),${Number(summary.tax_summary.total_tax_usd).toFixed(2)},Bs.,${summary.tax_summary.total_tax_ves}`);
      lines.push(`IVA Causado en Ventas de Contado (USD),${Number(summary.tax_summary.cash_tax_usd).toFixed(2)}`);
      lines.push(`IVA Causado en Ventas a Crédito Facturadas (USD),${Number(summary.tax_summary.credit_tax_usd).toFixed(2)}`);
      for (const r of summary.tax_summary.by_rate || []) {
        lines.push(`Detalle ${r.label},Base USD: ${r.base_usd},IVA USD: ${r.tax_usd},IVA Bs.: ${r.tax_ves}`);
      }
    }
    lines.push('');
    lines.push('DESGLOSE POR CATEGORÍA');
    lines.push('Categoría,Unidades Vendidas,Ventas (USD),Inversión/Costo (USD),Ganancia (USD),Stock Restante,Valor Inv. Costo (USD)');

    for (const cat of summary.category_breakdown) {
      lines.push([
        `"${cat.category_name.replace(/"/g, '""')}"`,
        cat.units_sold,
        Number(cat.sales_usd).toFixed(2),
        Number(cat.cost_usd).toFixed(2),
        Number(cat.profit_usd).toFixed(2),
        cat.remaining_units,
        Number(cat.remaining_cost_value).toFixed(2),
      ].join(','));
    }

    const csvContent = '\uFEFF' + lines.join('\n');
    const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `reporte-financiero-${this.selectedPeriod()}-${this.getTodayIsoLocal()}.csv`;
    a.click();
    URL.revokeObjectURL(url);
  }
}
