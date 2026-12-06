import { Component, OnInit, inject, signal, computed } from '@angular/core';
import { CommonModule } from '@angular/common';
import {
  AbstractControl,
  FormBuilder,
  ReactiveFormsModule,
  ValidationErrors,
  ValidatorFn,
  Validators,
} from '@angular/forms';
import { SuperAdminApiService } from '../../services/superadmin-api.service';
import { NotificationService } from '../../core/services/notification.service';
import { CommunityItem, CreateCommunityPayload, ProvisionTenantPayload, TenantItem } from '../../models/superadmin.models';

/**
 * Lista negra inviolable de subdominios reservados de infraestructura (RN-E02-01.2)
 */
export const RESERVED_SUBDOMAINS: readonly string[] = [
  'api',
  'www',
  'mall',
  'academy',
  'superadmin',
  'app',
  'mail',
  'admin',
];

/**
 * Validador síncrono para formato RFC 1123 de subdominio (alfanumérico y guiones internos)
 */
export function rfcSubdomainValidator(): ValidatorFn {
  const rfcRegex = /^[a-z0-9](?:[a-z0-9-]{1,61}[a-z0-9])?$/;
  return (control: AbstractControl): ValidationErrors | null => {
    const raw = (control.value ?? '').toString().trim().toLowerCase();
    if (!raw) {
      return null;
    }
    return rfcRegex.test(raw) ? null : { invalidRfc: true };
  };
}

/**
 * Validador síncrono contra subdominios reservados del ecosistema (RN-E02-01.2)
 */
export function reservedSubdomainValidator(): ValidatorFn {
  return (control: AbstractControl): ValidationErrors | null => {
    const raw = (control.value ?? '').toString().trim().toLowerCase();
    if (!raw) {
      return null;
    }
    return RESERVED_SUBDOMAINS.includes(raw) ? { reservedSubdomain: true } : null;
  };
}

/**
 * Componente Standalone: Gobernanza Bi-Nivel de Comunidades y Aprovisionamiento de Tiendas (US-E02-01)
 * Presenta las dos tablas maestras (Comunidades y Tiendas) y gestiona los formularios de alta
 * mediante modales reactivos accionados por el usuario.
 */
@Component({
  selector: 'vitrina-sa-communities-provisioning',
  standalone: true,
  imports: [CommonModule, ReactiveFormsModule],
  templateUrl: './communities-provisioning.component.html',
  styleUrl: './communities-provisioning.component.scss',
})
export class CommunitiesProvisioningComponent implements OnInit {
  private readonly fb = inject(FormBuilder);
  private readonly apiService = inject(SuperAdminApiService);
  private readonly notificationService = inject(NotificationService);

  readonly reservedSubdomains = RESERVED_SUBDOMAINS;

  // Signals expuestos desde el servicio central
  readonly communities = this.apiService.communitiesSignal;
  readonly plans = this.apiService.plansSignal;
  readonly tenants = this.apiService.tenantsSignal;

  // Signals de control de Modales bajo demanda
  readonly isCommunityModalOpen = signal<boolean>(false);
  readonly isProvisionModalOpen = signal<boolean>(false);
  readonly isEditCommunityModalOpen = signal<boolean>(false);
  readonly isSubmittingEditCommunity = signal<boolean>(false);
  readonly editingCommunity = signal<CommunityItem | null>(null);
  readonly editCommunityForm = this.fb.nonNullable.group({
    name: ['', [Validators.required, Validators.minLength(3)]],
    status: ['active' as 'active' | 'inactive', [Validators.required]],
    state: ['Miranda', [Validators.required]],
    city: ['Caracas', [Validators.required]],
    domain: [''],
  });

  readonly isEditTenantModalOpen = signal<boolean>(false);
  readonly isSubmittingEditTenant = signal<boolean>(false);
  readonly editingTenant = signal<TenantItem | null>(null);
  readonly reassignSubdomainEnabled = signal<boolean>(false);
  readonly editTenantForm = this.fb.nonNullable.group({
    name: ['', [Validators.required, Validators.minLength(3)]],
    tax_id: ['', [Validators.required, Validators.minLength(5)]],
    subdomain: ['', [rfcSubdomainValidator(), reservedSubdomainValidator()]],
  });

  // Signals locales de estado de carga, filtro de tabla y previsualización
  readonly isSubmittingCommunity = signal<boolean>(false);
  readonly isProvisioningTenant = signal<boolean>(false);
  readonly showOwnerPassword = signal<boolean>(false);

  toggleOwnerPasswordVisibility(): void {
    this.showOwnerPassword.update((v) => !v);
  }
  readonly provisionErrorMessage = signal<string | null>(null);
  readonly currentSubdomainDraft = signal<string>('mitienda');
  readonly selectedCommunityIdSignal = signal<number | null>(null);
  readonly selectedCommunityFilter = signal<number | null>(null);
  readonly activeTab = signal<'communities' | 'tenants'>('tenants');
  readonly copiedUuid = signal<string | null>(null);

  // Computed Signal para filtrar la tabla de tiendas por comunidad seleccionada
  readonly filteredTenantsForTable = computed(() => {
    const list = this.tenants();
    const filterCommId = this.selectedCommunityFilter();
    if (!filterCommId) {
      return list;
    }
    return list.filter((t) => t.community_id === filterCommId);
  });

  // Computed Signal que resuelve el slug de la comunidad seleccionada en el modal
  readonly selectedCommunitySlug = computed(() => {
    const commId = this.selectedCommunityIdSignal();
    const list = this.communities();
    const found = list.find((c) => c.id === commId) ?? list[0];
    return found ? found.slug.replace(/-/g, '') : 'elencantado';
  });

  // Computed Signal para previsualizar el FQDN bi-nivel ({tienda}.{comunidad}.mall.local)
  readonly previewFullDomain = computed(() => {
    const sub = this.currentSubdomainDraft() || 'mitienda';
    const commId = this.selectedCommunityIdSignal();
    const list = this.communities();
    const found = list.find((c) => c.id === commId) ?? list[0];
    const baseDomain = found?.domain || 'elencantado.mall.local';
    return `${sub}.${baseDomain}`;
  });

  // Formulario Reactivo Nivel 1: Alta de Comunidad Territorial
  readonly communityForm = this.fb.nonNullable.group({
    name: ['', [Validators.required, Validators.minLength(3)]],
    slug: ['', [Validators.required, Validators.pattern(/^[a-z0-9-]+$/)]],
    domain: ['', [Validators.required]],
    state: ['Miranda', [Validators.required]],
    city: ['Caracas', [Validators.required]],
  });

  // Formulario Reactivo Nivel 2: Aprovisionamiento Atómico de Tienda (CU-E02-01)
  readonly provisionForm = this.fb.group({
    community_id: [null as number | null, [Validators.required]],
    plan_id: [null as number | null, [Validators.required]],
    name: ['', [Validators.required, Validators.minLength(3)]],
    tax_id: ['', [Validators.required, Validators.minLength(6)]],
    subdomain: [
      '',
      [Validators.required, rfcSubdomainValidator(), reservedSubdomainValidator()],
    ],
    owner_name: ['', [Validators.required, Validators.minLength(3)]],
    owner_email: ['', [Validators.required, Validators.email]],
    owner_password: ['Secret123!', [Validators.required, Validators.minLength(6)]],
    months: [1, [Validators.required, Validators.min(1)]],
    payment_method: ['Transferencia Bancaria / Pago Móvil', [Validators.required]],
    payment_reference: ['', [Validators.required, Validators.minLength(4)]],
    payment_notes: [''],
  });

  ngOnInit(): void {
    this.reloadInitialData();
  }

  /**
   * Carga en paralelo el listado de comunidades, planes SaaS y tiendas aprovisionadas
   */
  reloadInitialData(): void {
    this.apiService.loadCommunities().subscribe({
      next: (res) => {
        if (res.data.length > 0 && !this.provisionForm.value.community_id) {
          const firstId = res.data[0].id;
          this.provisionForm.patchValue({ community_id: firstId });
          this.selectedCommunityIdSignal.set(firstId);
        }
      },
    });

    this.apiService.loadPlans().subscribe({
      next: (res) => {
        if (res.data.length > 0 && !this.provisionForm.value.plan_id) {
          this.provisionForm.patchValue({ plan_id: res.data[0].id });
        }
      },
    });

    this.apiService.loadTenants().subscribe();
  }


  setActiveTab(tab: 'communities' | 'tenants'): void {
    this.activeTab.set(tab);
  }

  copySchemaToClipboard(uuid: string): void {
    const schemaName = `tenant_${uuid}`;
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

  resolveEditingTenantBaseDomain(tenant: TenantItem): string {
    if (tenant.community_domain) {
      return tenant.community_domain;
    }
    const found = this.communities().find((c) => c.id === tenant.community_id);
    if (found?.domain) {
      return found.domain;
    }
    const domain = tenant.primary_domain || tenant.domain || '';
    const dotIdx = domain.indexOf('.');
    if (dotIdx > 0) {
      return domain.slice(dotIdx + 1);
    }
    return 'elencantado.mall.local';
  }


  selectedCommunityDomain(): string {
    const commId = Number(this.provisionForm.controls.community_id.value ?? this.selectedCommunityIdSignal() ?? 0);
    const found = this.communities().find((c) => c.id === commId);
    return found?.domain || 'elencantado.mall.local';
  }
  getEstimatedProvisionTotalUsd(): string {
    const planId = Number(this.provisionForm.controls.plan_id.value ?? 1);
    const months = Math.max(1, Number(this.provisionForm.controls.months.value ?? 1));
    const plan = this.plans().find((p) => p.id === planId);
    const unit = plan ? Number(plan.monthly_price) : 29;
    return (unit * months).toFixed(2);
  }
  openCommunityModal(): void {
    this.isCommunityModalOpen.set(true);
  }

  closeCommunityModal(): void {
    this.isCommunityModalOpen.set(false);
  }

  openProvisionModal(): void {
    this.provisionErrorMessage.set(null);
    this.isProvisionModalOpen.set(true);
  }

  openProvisionModalForCommunity(communityId: number): void {
    this.provisionForm.patchValue({ community_id: communityId });
    this.selectedCommunityIdSignal.set(communityId);
    this.provisionErrorMessage.set(null);
    this.isProvisionModalOpen.set(true);
  }


  openEditCommunityModal(comm: CommunityItem): void {
    this.editingCommunity.set(comm);
    this.editCommunityForm.reset({
      name: comm.name,
      status: comm.status || 'active',
      state: comm.state || 'Miranda',
      city: comm.city || 'Caracas',
      domain: comm.domain || '',
    });
    this.isEditCommunityModalOpen.set(true);
  }

  closeEditCommunityModal(): void {
    this.isEditCommunityModalOpen.set(false);
    this.editingCommunity.set(null);
  }

  onSubmitEditCommunity(): void {
    const target = this.editingCommunity();
    if (!target || this.editCommunityForm.invalid) {
      this.editCommunityForm.markAllAsTouched();
      return;
    }

    this.isSubmittingEditCommunity.set(true);
    const raw = this.editCommunityForm.getRawValue();
    const hasTenants = this.countTenantsForCommunity(target.id) > 0;

    this.apiService
      .updateCommunity(target.id, {
        name: raw.name.trim(),
        status: raw.status,
        state: raw.state.trim(),
        city: raw.city.trim(),
        domain: hasTenants ? undefined : raw.domain.trim().toLowerCase(),
      })
      .subscribe({
        next: (res) => {
          this.isSubmittingEditCommunity.set(false);
          this.closeEditCommunityModal();
          this.notificationService.success(
            'Comunidad Actualizada',
            res.message || `Los datos territoriales de ${raw.name} fueron guardados.`
          );
        },
        error: (err) => {
          this.isSubmittingEditCommunity.set(false);
          this.notificationService.error(
            'Error al Actualizar Comunidad',
            err?.error?.message || 'No fue posible guardar los cambios de la comunidad.'
          );
        },
      });
  }

  openEditTenantModal(tenant: TenantItem): void {
    this.editingTenant.set(tenant);
    this.reassignSubdomainEnabled.set(false);
    this.editTenantForm.reset({
      name: tenant.name,
      tax_id: tenant.tax_id || '',
      subdomain: tenant.slug || '',
    });
    this.isEditTenantModalOpen.set(true);
  }

  closeEditTenantModal(): void {
    this.isEditTenantModalOpen.set(false);
    this.editingTenant.set(null);
    this.reassignSubdomainEnabled.set(false);
  }

  toggleReassignSubdomain(checked: boolean): void {
    this.reassignSubdomainEnabled.set(checked);
  }

  onSubmitEditTenant(): void {
    const target = this.editingTenant();
    if (!target || this.editTenantForm.invalid) {
      this.editTenantForm.markAllAsTouched();
      return;
    }

    const raw = this.editTenantForm.getRawValue();
    const reassign = this.reassignSubdomainEnabled();

    this.isSubmittingEditTenant.set(true);
    this.apiService
      .updateTenant(target.id, {
        name: raw.name.trim(),
        tax_id: raw.tax_id.trim().toUpperCase(),
        reassign_subdomain: reassign,
        subdomain: reassign ? raw.subdomain.trim().toLowerCase() : undefined,
      })
      .subscribe({
        next: (res) => {
          this.isSubmittingEditTenant.set(false);
          this.closeEditTenantModal();
          this.notificationService.success(
            'Tienda Actualizada',
            res.message || 'Los datos generales y fiscales fueron sincronizados exitosamente.'
          );
        },
        error: (err) => {
          this.isSubmittingEditTenant.set(false);
          this.notificationService.error(
            'Error al Actualizar Tienda',
            err?.error?.message || 'No fue posible actualizar los datos de la tienda.'
          );
        },
      });
  }
  closeProvisionModal(): void {
    this.isProvisionModalOpen.set(false);
  }

  onFilterTableByCommunity(event: Event): void {
    const val = (event.target as HTMLSelectElement).value;
    this.selectedCommunityFilter.set(val ? Number(val) : null);
  }

  countTenantsForCommunity(communityId: number): number {
    return this.tenants().filter((t) => t.community_id === communityId).length;
  }

  onCommunityNameInput(): void {
    const rawName = this.communityForm.controls.name.value;
    const slug = this.slugify(rawName);
    const compactHost = slug.replace(/-/g, '');
    this.communityForm.patchValue({
      slug,
      domain: compactHost ? `${compactHost}.mall.local` : '',
    });
  }

  onStoreNameInput(): void {
    const storeName = this.provisionForm.controls.name.value ?? '';
    const subCtrl = this.provisionForm.controls.subdomain;
    if (!subCtrl.dirty) {
      const suggested = this.slugify(storeName).replace(/-/g, '');
      subCtrl.setValue(suggested);
      this.currentSubdomainDraft.set(suggested || 'mitienda');
    }
  }

  onSubdomainInput(): void {
    const val = (this.provisionForm.controls.subdomain.value ?? '')
      .toLowerCase()
      .trim();
    this.currentSubdomainDraft.set(val || 'mitienda');
  }

  onFormSelectionChange(): void {
    const commId = this.provisionForm.controls.community_id.value ?? null;
    this.selectedCommunityIdSignal.set(commId);
  }

  onSubmitCommunity(): void {
    if (this.communityForm.invalid) {
      this.communityForm.markAllAsTouched();
      return;
    }

    this.isSubmittingCommunity.set(true);
    const payload: CreateCommunityPayload = this.communityForm.getRawValue();

    this.apiService.createCommunity(payload).subscribe({
      next: (res) => {
        this.isSubmittingCommunity.set(false);
        this.communityForm.reset({
          name: '',
          slug: '',
          domain: '',
          state: 'Miranda',
          city: 'Caracas',
        });
        this.provisionForm.patchValue({ community_id: res.data.id });
        this.selectedCommunityIdSignal.set(res.data.id);
        this.closeCommunityModal();

        this.notificationService.success(
          'Comunidad Creada',
          `La comunidad ${res.data.name} (${res.data.domain}) fue registrada exitosamente.`
        );
      },
      error: (err) => {
        this.isSubmittingCommunity.set(false);
        const msg =
          err?.error?.message ||
          err?.error?.error ||
          'No se pudo registrar la comunidad territorial.';
        this.notificationService.error('Error de Validación', msg);
      },
    });
  }

  onSubmitProvisionTenant(): void {
    if (this.provisionForm.invalid) {
      this.provisionForm.markAllAsTouched();
      return;
    }

    this.isProvisioningTenant.set(true);
    this.provisionErrorMessage.set(null);

    const raw = this.provisionForm.getRawValue();
    const payload: ProvisionTenantPayload = {
      community_id: Number(raw.community_id),
      plan_id: Number(raw.plan_id),
      name: (raw.name ?? '').trim(),
      tax_id: (raw.tax_id ?? '').trim().toUpperCase(),
      subdomain: (raw.subdomain ?? '').trim().toLowerCase(),
      owner_name: (raw.owner_name ?? '').trim(),
      email: (raw.owner_email ?? '').trim().toLowerCase(),
      owner_email: (raw.owner_email ?? '').trim().toLowerCase(),
      password: raw.owner_password ?? 'Secret123!',
      owner_password: raw.owner_password ?? 'Secret123!',
      plan_level: this.plans().find((p) => p.id === Number(raw.plan_id))?.level ?? 1,
      months: Math.max(1, Number(raw.months ?? 1)),
      payment_method: raw.payment_method ?? 'Transferencia Bancaria / Pago Móvil',
      payment_reference: (raw.payment_reference ?? '').trim(),
      payment_notes: (raw.payment_notes ?? '').trim() || undefined,
    };

    this.apiService.provisionTenant(payload).subscribe({
      next: (res) => {
        this.isProvisioningTenant.set(false);
        this.provisionForm.patchValue({
          name: '',
          tax_id: '',
          subdomain: '',
          owner_name: '',
          owner_email: '',
        });
        this.provisionForm.controls.subdomain.markAsPristine();
        this.provisionForm.controls.subdomain.markAsUntouched();
        this.currentSubdomainDraft.set('mitienda');
        this.closeProvisionModal();
        this.apiService.loadTenants().subscribe();
        this.apiService.loadCommunities().subscribe();

        const domain = res.data.primary_domain || res.data.domain || '';
        this.notificationService.successHtml(
          'Tienda y Esquema Aprovisionados',
          `
            <div class="text-start small">
              <p class="mb-1"><strong>Comercio:</strong> ${res.data.name}</p>
              <p class="mb-1"><strong>Esquema PostgreSQL:</strong> <code>tenant_${res.data.uuid || res.data.tenant_uuid}</code></p>
              <p class="mb-0"><strong>Dominio Activo:</strong> <code>${domain}</code></p>
            </div>
          `
        );
      },
      error: (err) => {
        this.isProvisioningTenant.set(false);
        const msg =
          err?.error?.message ||
          err?.error?.error ||
          'Error al aprovisionar la tienda. Se ejecutó rollback de emergencia.';
        this.provisionErrorMessage.set(msg);
      },
    });
  }

  private slugify(text: string): string {
    return text
      .toString()
      .normalize('NFD')
      .replace(/[\u0300-\u036f]/g, '')
      .toLowerCase()
      .trim()
      .replace(/[^a-z0-9]+/g, '-')
      .replace(/^-+|-+$/g, '');
  }
}
