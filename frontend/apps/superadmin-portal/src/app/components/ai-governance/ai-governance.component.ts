import { Component, OnInit, computed, inject, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { SuperAdminApiService } from '../../services/superadmin-api.service';
import { NotificationService } from '../../core/services/notification.service';
import { AiPlanQuotaItem, AiTenantQuotaItem } from '../../models/superadmin.models';

@Component({
  selector: 'app-ai-governance',
  standalone: true,
  imports: [CommonModule, FormsModule],
  templateUrl: './ai-governance.component.html',
})
export class AiGovernanceComponent implements OnInit {
  private readonly api = inject(SuperAdminApiService);
  private readonly notify = inject(NotificationService);

  readonly isLoading = signal<boolean>(false);
  readonly period = signal<string>('');
  readonly activeDriver = signal<string>('');
  readonly activeModel = signal<string>('');
  readonly plans = signal<AiPlanQuotaItem[]>([]);
  readonly tenants = signal<AiTenantQuotaItem[]>([]);

  // Valores editables por plan y por comercio
  planDrafts: Record<number, number> = {};
  tenantDrafts: Record<number, number> = {};
  readonly searchTerm = signal<string>('');

  private normalizeText(value: string): string {
    return value
      .toLowerCase()
      .normalize('NFD')
      .replace(/[\u0300-\u036f]/g, '');
  }

  readonly filteredTenants = computed<AiTenantQuotaItem[]>(() => {
    const q = this.normalizeText(this.searchTerm().trim());
    const list = this.tenants();
    if (!q) return list;
    return list.filter(
      (t) =>
        this.normalizeText(t.name).includes(q) ||
        this.normalizeText(t.slug).includes(q) ||
        this.normalizeText(t.community_name).includes(q) ||
        this.normalizeText(t.plan_name).includes(q)
    );
  });

  readonly totalAssignedCredits = computed<number>(() =>
    this.tenants().reduce((acc, t) => acc + Number(t.monthly_quota || 0), 0)
  );

  readonly totalUsedCredits = computed<number>(() =>
    this.tenants().reduce((acc, t) => acc + Number(t.used_credits || 0), 0)
  );

  ngOnInit(): void {
    this.loadOverview();
  }

  loadOverview(): void {
    this.isLoading.set(true);
    this.api.loadAiGovernanceOverview().subscribe({
      next: (res) => {
        this.isLoading.set(false);
        this.period.set(res.data.period);
        this.activeDriver.set(res.data.active_driver);
        this.activeModel.set(res.data.active_model);
        this.plans.set(res.data.plans);
        this.tenants.set(res.data.tenants);

        for (const p of res.data.plans) {
          this.planDrafts[p.id] = p.ai_monthly_credits;
        }
        for (const t of res.data.tenants) {
          this.tenantDrafts[t.id] = t.monthly_quota;
        }
      },
      error: (err) => {
        this.isLoading.set(false);
        this.notify.error('Gobernanza IA', err?.error?.message || 'No se pudo cargar la configuración de Créditos IA.');
      },
    });
  }

  savePlanQuota(plan: AiPlanQuotaItem): void {
    const nextCredits = Math.max(0, Number(this.planDrafts[plan.id] ?? plan.ai_monthly_credits));
    this.api.updatePlanAiCredits(plan.id, nextCredits).subscribe({
      next: (res) => {
        this.notify.toast(res.message || 'Cuota de plan actualizada', 'success');
        this.loadOverview();
      },
      error: (err) => {
        this.notify.error('Error al guardar plan', err?.error?.message || 'No se pudo actualizar la cuota del plan.');
      },
    });
  }

  saveTenantCustomQuota(tenant: AiTenantQuotaItem): void {
    const nextCredits = Math.max(0, Number(this.tenantDrafts[tenant.id] ?? tenant.monthly_quota));
    this.api.updateTenantAiCredits(tenant.id, { monthly_quota: nextCredits }).subscribe({
      next: (res) => {
        this.notify.toast(res.message || 'Cuota personalizada aplicada', 'success');
        this.loadOverview();
      },
      error: (err) => {
        this.notify.error('Error al actualizar tienda', err?.error?.message || 'No se pudo actualizar la cuota.');
      },
    });
  }

  resetTenantToPlan(tenant: AiTenantQuotaItem): void {
    this.api.updateTenantAiCredits(tenant.id, { reset_to_plan: true }).subscribe({
      next: (res) => {
        this.notify.toast(res.message || 'Cuota restablecida al plan', 'success');
        this.loadOverview();
      },
      error: (err) => {
        this.notify.error('Error', err?.error?.message || 'No se pudo restablecer al plan.');
      },
    });
  }
}
