import { Component, OnInit, inject, signal, computed } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { SuperAdminApiService } from '../../services/superadmin-api.service';
import { NotificationService } from '../../core/services/notification.service';
import { SaasPlan, TenantItem } from '../../models/superadmin.models';

@Component({
  selector: 'vitrina-sa-tenant-lifecycle',
  standalone: true,
  imports: [CommonModule, FormsModule],
  templateUrl: './tenant-lifecycle.component.html',
  styleUrl: './tenant-lifecycle.component.scss',
})
export class TenantLifecycleComponent implements OnInit {
  private readonly apiService = inject(SuperAdminApiService);
  private readonly notificationService = inject(NotificationService);

  readonly tenants = this.apiService.tenantsSignal;
  readonly communities = this.apiService.communitiesSignal;
  readonly plans = this.apiService.plansSignal;
  readonly activeCount = this.apiService.activeTenantsCount;
  readonly suspendedCount = this.apiService.suspendedTenantsCount;

  readonly searchTermSignal = signal<string>('');
  readonly selectedCommunityFilterSignal = signal<number | null>(null);
  readonly selectedStatusFilterSignal = signal<string>('');
  readonly isLoading = signal<boolean>(false);
  readonly processingTenantId = signal<number | null>(null);
  readonly copiedUuid = signal<string | null>(null);

  copySchemaToClipboard(uuid: string): void {
    const schemaName = `tenant_`;
    if (typeof navigator !== 'undefined' && navigator.clipboard) {
      navigator.clipboard.writeText(schemaName).then(() => {
        this.copiedUuid.set(uuid);
        setTimeout(() => {
          if (this.copiedUuid() === uuid) {
            this.copiedUuid.set(null);
          }
        }, 2000);
      });
    }
  }

  // Modal de Actualización Formal de Suscripción con Soporte de Pago
  readonly isSubscriptionModalOpen = signal<boolean>(false);
  readonly isSubmittingSubscription = signal<boolean>(false);
  readonly subscriptionTargetTenant = signal<TenantItem | null>(null);
  readonly selectedPlanLevel = signal<number>(1);
  readonly selectedMonths = signal<number>(1);
  readonly paymentMethod = signal<string>('Transferencia Bancaria / Pago Móvil');
  readonly paymentReference = signal<string>('');
  readonly paymentNotes = signal<string>('');

  readonly selectedPlanDetails = computed<SaasPlan | undefined>(() =>
    this.plans().find((p) => p.level === this.selectedPlanLevel())
  );

  readonly appliedDiscountPct = computed<number>(() => {
    const m = this.selectedMonths();
    if (m >= 12) return 20;
    if (m >= 6) return 10;
    return 0;
  });

  readonly estimatedTotalUsd = computed<string>(() => {
    const plan = this.selectedPlanDetails();
    const unit = plan ? Number(plan.monthly_price) : 6;
    const months = Math.max(1, this.selectedMonths());
    const subtotal = unit * months;
    const discount = subtotal * (this.appliedDiscountPct() / 100);
    return (subtotal - discount).toFixed(2);
  });

  readonly filteredTenants = computed(() => {
    const allTenants = this.tenants();
    const term = this.searchTermSignal().toLowerCase().trim();
    const commId = this.selectedCommunityFilterSignal();
    const statusFilter = this.selectedStatusFilterSignal();

    return allTenants.filter((t) => {
      const host = t.primary_domain ?? t.domain ?? '';
      const matchesComm = !commId || t.community_id === commId;
      const matchesStatus = !statusFilter || t.status === statusFilter;
      const matchesTerm =
        !term ||
        t.name.toLowerCase().includes(term) ||
        host.toLowerCase().includes(term) ||
        (t.tax_id ?? '').toLowerCase().includes(term) ||
        (t.owner_email ?? '').toLowerCase().includes(term);

      return matchesComm && matchesStatus && matchesTerm;
    });
  });

  ngOnInit(): void {
    this.reloadLifecycleData();
  }

  reloadLifecycleData(): void {
    this.isLoading.set(true);
    this.apiService.loadCommunities().subscribe();
    this.apiService.loadPlans().subscribe();
    this.apiService.loadTenants().subscribe({
      next: () => this.isLoading.set(false),
      error: () => this.isLoading.set(false),
    });
  }

  onSearchChange(value: string): void {
    this.searchTermSignal.set(value);
  }

  onCommunityFilterChange(communityId: number | null): void {
    this.selectedCommunityFilterSignal.set(communityId);
  }

  onStatusFilterChange(status: string): void {
    this.selectedStatusFilterSignal.set(status);
  }

  clearFilters(): void {
    this.searchTermSignal.set('');
    this.selectedCommunityFilterSignal.set(null);
    this.selectedStatusFilterSignal.set('');
  }

  openSubscriptionModal(tenant: TenantItem): void {
    this.subscriptionTargetTenant.set(tenant);
    this.selectedPlanLevel.set(tenant.plan_level ?? 1);
    this.selectedMonths.set(1);
    this.paymentMethod.set('Pago Móvil');
    this.paymentReference.set('');
    this.paymentNotes.set('');
    this.isSubscriptionModalOpen.set(true);
  }

  closeSubscriptionModal(): void {
    this.isSubscriptionModalOpen.set(false);
    this.subscriptionTargetTenant.set(null);
  }

  onSubmitSubscriptionUpdate(): void {
    const tenant = this.subscriptionTargetTenant();
    const ref = this.paymentReference().trim();

    if (!tenant || ref.length < 4) {
      this.notificationService.warning(
        'Comprobante Requerido',
        'Ingresa el número de referencia o comprobante de pago formal (mínimo 4 caracteres).'
      );
      return;
    }

    this.isSubmittingSubscription.set(true);
    this.apiService
      .updateTenantSubscription(tenant.id, {
        plan_level: this.selectedPlanLevel(),
        months: this.selectedMonths(),
        payment_reference: ref,
        payment_method: this.paymentMethod(),
        notes: this.paymentNotes().trim() || undefined,
      })
      .subscribe({
        next: (res) => {
          this.isSubmittingSubscription.set(false);
          this.closeSubscriptionModal();
          this.reloadLifecycleData();
          this.notificationService.success(
            'Suscripción Actualizada',
            res.message || 'El plan de suscripción y su vigencia UTC fueron actualizados y auditados.'
          );
        },
        error: (err) => {
          this.isSubmittingSubscription.set(false);
          this.notificationService.error(
            'Error al Actualizar Plan',
            err?.error?.message || 'No fue posible procesar el cambio de plan de suscripción.'
          );
        },
      });
  }

  async onConfirmSuspendTenant(tenant: TenantItem): Promise<void> {
    const domain = tenant.primary_domain || tenant.domain || tenant.slug;
    const result = await this.notificationService.prompt(
      `¿Suspender a ${tenant.name}?`,
      `El middleware bloqueará inmediatamente el tráfico hacia ${domain} con HTTP 403 Forbidden (RN-E02-02.1), preservando intacto el esquema tenant_${tenant.uuid} (RN-E02-02.2).`,
      'Facturación vencida / Morosidad en suscripción SaaS',
      'Confirmar Suspensión',
      'Cancelar'
    );

    if (result.isConfirmed && result.value) {
      this.executeSuspendTenant(tenant.id, result.value.trim());
    }
  }

  executeSuspendTenant(tenantId: number, reason: string): void {
    this.processingTenantId.set(tenantId);
    this.apiService.suspendTenant(tenantId, reason).subscribe({
      next: (res) => {
        this.processingTenantId.set(null);
        this.notificationService.warning(
          'Acceso Perimetral Suspendido',
          res.message ||
            'La caché en Redis fue actualizada a estado suspended (HTTP 403 activo).'
        );
      },
      error: (err) => {
        this.processingTenantId.set(null);
        this.notificationService.error(
          'Error al Suspender Tienda',
          err?.error?.message || 'No se pudo procesar la suspensión del inquilino.'
        );
      },
    });
  }

  async onConfirmReactivateTenant(tenant: TenantItem): Promise<void> {
    this.openSubscriptionModal(tenant);
  }
}
