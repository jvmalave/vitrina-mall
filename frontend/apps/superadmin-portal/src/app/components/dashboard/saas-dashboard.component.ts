import { Component, OnInit, inject, computed, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { SuperAdminApiService } from '../../services/superadmin-api.service';
import { NotificationService } from '../../core/services/notification.service';
import { MrrEvolutionPoint, SaasAnalyticsSummary } from '../../models/superadmin.models';

@Component({
  selector: 'vitrina-sa-dashboard',
  standalone: true,
  imports: [CommonModule],
  templateUrl: './saas-dashboard.component.html',
  styleUrl: './saas-dashboard.component.scss',
})
export class SaasDashboardComponent implements OnInit {
  private readonly apiService = inject(SuperAdminApiService);
  private readonly notificationService = inject(NotificationService);

  readonly summary = this.apiService.analyticsSignal;
  readonly isRefreshing = signal<boolean>(false);
  readonly errorMessage = signal<string | null>(null);

  readonly maxEvolutionValue = computed(() => {
    const data: SaasAnalyticsSummary | null = this.summary();
    if (!data || !data.mrr_evolution || data.mrr_evolution.length === 0) {
      return 1;
    }
    const numericValues = data.mrr_evolution.map((p) => parseFloat(p.value) || 0);
    return Math.max(...numericValues, 1);
  });

  ngOnInit(): void {
    this.onRefreshMetrics(false);
  }

  onRefreshMetrics(forceRefresh: boolean): void {
    this.isRefreshing.set(true);
    this.errorMessage.set(null);

    this.apiService.loadAnalyticsSummary(forceRefresh).subscribe({
      next: () => {
        this.isRefreshing.set(false);
        if (forceRefresh) {
          this.notificationService.toast('KPIs SaaS recalculados en vivo', 'success');
        }
      },
      error: (err) => {
        this.isRefreshing.set(false);
        const msg =
          err?.error?.message ||
          err?.error?.error ||
          err?.message ||
          'No se pudo cargar el resumen ejecutivo del SaaS.';
        this.errorMessage.set(msg);
      },
    });
  }

  toNumber(val: string | number | undefined): number {
    if (typeof val === 'number') {
      return val;
    }
    const parsed = parseFloat(val ?? '0');
    return isNaN(parsed) ? 0 : parsed;
  }

  formatMoney(value: string | number | undefined): string {
    const num = typeof value === 'string' ? parseFloat(value) : value ?? 0;
    if (isNaN(num)) {
      return '0.00';
    }
    return num.toLocaleString('en-US', {
      minimumFractionDigits: 2,
      maximumFractionDigits: 2,
    });
  }

  computeBarPercentage(point: MrrEvolutionPoint): number {
    const val = parseFloat(point.value) || 0;
    const max = this.maxEvolutionValue();
    return Math.min(100, Math.max(8, Math.round((val / max) * 100)));
  }
}
