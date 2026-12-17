import { ChangeDetectionStrategy, Component, computed, inject, OnInit, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormBuilder, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';
import { HttpClient } from '@angular/common/http';
import { NotificationService } from '@vitrina-mall/ui-notifications';
import Swal from 'sweetalert2';
import { CouponAdminService } from '../../core/services/coupon-admin.service';
import { TenantSettingsClientService } from '../../core/services/tenant-settings-client.service';
import { CreateCouponPayload, CouponType, CouponScope } from '../../core/models/coupon.model';

interface SimpleCategoryOption {
  id: number;
  name: string;
}

interface SimpleProductOption {
  id: string;
  name: string;
  base_price?: number;
  basePrice?: number;
}

@Component({
  selector: 'app-coupon-form',
  standalone: true,
  imports: [CommonModule, ReactiveFormsModule],
  templateUrl: './coupon-form.component.html',
  styleUrls: ['./coupon-form.component.scss'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class CouponFormComponent implements OnInit {
  private readonly fb = inject(FormBuilder);
  private readonly http = inject(HttpClient);
  private readonly notificationService = inject(NotificationService);
  public readonly couponService = inject(CouponAdminService);
  private readonly settingsService = inject(TenantSettingsClientService);

  public readonly currentPlanName = computed<string>(() => {
    return this.settingsService.settingsState()?.plan?.name || "tu plan actual";
  });

  public readonly couponsMode = computed<string>(() => {
    const plan = this.settingsService.settingsState()?.plan;
    if (!plan) return "unlimited";
    const mode = plan.features?.marketing?.coupons_mode;
    if (mode) return mode;
    if (plan.level <= 1) return "basic";
    return "unlimited";
  });

  public readonly maxCoupons = computed<number | null>(() => {
    const plan = this.settingsService.settingsState()?.plan;
    if (!plan) return null;
    if (this.couponsMode() === "basic") {
      return plan.features?.marketing?.max_active_coupons ?? (plan.level === 0 ? 1 : 3);
    }
    return null;
  });

  public readonly activeCouponsCount = computed<number>(() => {
    return this.couponService.coupons().filter((c: any) => c.status === "active").length;
  });

  public readonly isCouponsBlocked = computed<boolean>(() => this.couponsMode() === "none");

  public readonly isCouponsLimitReached = computed<boolean>(() => {
    const max = this.maxCoupons();
    return max !== null && this.activeCouponsCount() >= max;
  });

  public couponForm!: FormGroup;

  // Signals reactivos para opciones de segmentación
  public readonly categories = signal<SimpleCategoryOption[]>([]);
  public readonly products = signal<SimpleProductOption[]>([]);

  // Selección múltiple para revocación masiva
  public readonly selectedCouponIds = signal<Set<number | string>>(new Set());
  public readonly showCreateForm = signal<boolean>(false);
  public readonly searchTerm = signal<string>('');
  public readonly statusFilter = signal<'all' | 'active' | 'expiring' | 'expired' | 'inactive'>('all');

  public isCouponExpired(coupon: any): boolean {
    if (!coupon?.expires_at) return false;
    const exp = new Date(coupon.expires_at).getTime();
    return !Number.isNaN(exp) && exp < Date.now();
  }

  public isCouponActive(coupon: any): boolean {
    return (coupon?.status === 'active' || !!coupon?.is_active) && !this.isCouponExpired(coupon);
  }

  public readonly filteredCoupons = computed(() => {
    const term = this.searchTerm().trim().toLowerCase();
    const filter = this.statusFilter();
    const now = Date.now();
    const in72h = now + 72 * 60 * 60 * 1000;

    return this.couponService.coupons().filter((c: any) => {
      const expired = this.isCouponExpired(c);
      const active = this.isCouponActive(c);
      const exp = c.expires_at ? new Date(c.expires_at).getTime() : 0;

      if (filter === 'active' && !active) return false;
      if (filter === 'expired' && !expired) return false;
      if (filter === 'inactive' && (active || expired)) return false;
      if (filter === 'expiring' && !(active && exp > now && exp <= in72h)) return false;

      if (!term) return true;
      return [c.code, c.scope, c.type]
        .some((v) => String(v ?? '').toLowerCase().includes(term));
    });
  });

  public toggleCreateForm(): void {
    this.showCreateForm.update((v) => !v);
  }

  public readonly isAllSelected = computed(() => {
    const list = this.couponService.coupons();
    if (list.length === 0) return false;
    return this.selectedCouponIds().size === list.length;
  });

  public readonly hasSelection = computed(() => {
    return this.selectedCouponIds().size > 0;
  });

  ngOnInit(): void {
    this.settingsService.ensureTaxRatesLoaded();
    this.initForm();
    this.loadCatalogDependencies();
    this.loadCoupons();
  }

  public loadCoupons(): void {
    this.couponService.fetchCoupons().subscribe({
      error: (err) => {
        const errorMsg = err?.error?.message || 'No fue posible cargar el catálogo de cupones de la tienda.';
        this.notificationService.error('Error al sincronizar cupones', errorMsg);
      },
    });
  }

  // --- Métodos de Selección Masiva ---
  public toggleSelectAll(event: Event): void {
    const isChecked = (event.target as HTMLInputElement).checked;
    if (isChecked) {
      const allIds = new Set(this.couponService.coupons().map((c) => c.id));
      this.selectedCouponIds.set(allIds);
    } else {
      this.selectedCouponIds.set(new Set());
    }
  }

  public toggleSelectCoupon(couponId: number | string, event: Event): void {
    const isChecked = (event.target as HTMLInputElement).checked;
    const current = new Set(this.selectedCouponIds());
    if (isChecked) {
      current.add(couponId);
    } else {
      current.delete(couponId);
    }
    this.selectedCouponIds.set(current);
  }

  public isCouponSelected(couponId: number | string): boolean {
    return this.selectedCouponIds().has(couponId);
  }

  // --- Revocación / Alternancia Individual ---
  public onToggleCoupon(coupon: { id: number | string; code: string; status?: string; is_active?: boolean }): void {
    const isCurrentlyActive = coupon.status === 'active' || coupon.is_active;
    const actionLabel = isCurrentlyActive ? 'revocar/pausar' : 'reactivar';

    Swal.fire({
      title: `¿Desea ${actionLabel} el cupón ${coupon.code}?`,
      text: isCurrentlyActive
        ? 'El cupón dejará de admitirse en el carrito y checkout de la tienda.'
        : 'El cupón volverá a estar disponible si sus fechas de vigencia lo permiten.',
      icon: isCurrentlyActive ? 'warning' : 'question',
      showCancelButton: true,
      confirmButtonText: isCurrentlyActive ? 'Sí, revocar' : 'Sí, reactivar',
      cancelButtonText: 'Cancelar',
      confirmButtonColor: isCurrentlyActive ? '#dc2626' : '#10b981',
    }).then((result) => {
      if (result.isConfirmed) {
        this.couponService.toggleStatus(String(coupon.id)).subscribe({
          next: () => {
            this.notificationService.success('Estado modificado', `El cupón ${coupon.code} ha sido actualizado.`);
            this.loadCoupons();
          },
          error: () => {
            this.notificationService.error('Error', 'No fue posible modificar el estado del cupón.');
          },
        });
      }
    });
  }

  // --- Revocación Masiva ---
  public onBulkRevoke(): void {
    const ids = Array.from(this.selectedCouponIds());
    if (ids.length === 0) return;

    Swal.fire({
      title: `¿Revocar ${ids.length} cupones seleccionados?`,
      text: 'Todos los cupones seleccionados pasarán a estado INACTIVO de forma inmediata.',
      icon: 'warning',
      showCancelButton: true,
      confirmButtonText: `Sí, revocar (${ids.length})`,
      cancelButtonText: 'Cancelar',
      confirmButtonColor: '#dc2626',
    }).then((result) => {
      if (result.isConfirmed) {
        this.couponService.bulkRevoke(ids).subscribe({
          next: (res) => {
            this.selectedCouponIds.set(new Set());
            Swal.fire({
              title: '¡Operación Exitosa!',
              text: res.message || 'Cupones revocados correctamente.',
              icon: 'success',
              timer: 2000,
              showConfirmButton: false,
            });
            this.loadCoupons();
          },
          error: () => {
            this.notificationService.error('Error', 'No fue posible revocar los cupones en lote.');
          },
        });
      }
    });
  }

  private loadCatalogDependencies(): void {
    this.http.get<{ data: SimpleCategoryOption[] }>('/api/v1/categories').subscribe({
      next: (res) => this.categories.set(Array.isArray(res.data) ? res.data : []),
      error: () => this.categories.set([]),
    });

    this.http.get<{ data: SimpleProductOption[] }>('/api/v1/products?per_page=100').subscribe({
      next: (res) => this.products.set(Array.isArray(res.data) ? res.data : []),
      error: () => this.products.set([]),
    });
  }

  private initForm(): void {
    const defaultExpiry = new Date();
    defaultExpiry.setDate(defaultExpiry.getDate() + 7);
    const formattedExpiry = defaultExpiry.toISOString().slice(0, 16);

    this.couponForm = this.fb.group({
      code: ['', [Validators.required, Validators.minLength(3), Validators.maxLength(50)]],
      type: ['percentage' as CouponType, [Validators.required]],
      scope: ['ALL' as CouponScope, [Validators.required]],
      exclude_flash_items: [true],
      value: [10, [Validators.required, Validators.min(0.01)]],
      min_purchase_amount: [0, [Validators.min(0)]],
      usage_limit_global: [null, [Validators.min(1)]],
      usage_limit_per_user: [1, [Validators.required, Validators.min(1)]],
      starts_at: [null],
      expires_at: [formattedExpiry, [Validators.required]],
      category_ids: [[]],
      product_ids: [[]],
    });

    this.couponForm.get('type')?.valueChanges.subscribe((type: CouponType) => {
      const valueControl = this.couponForm.get('value');
      if (type === 'percentage') {
        valueControl?.setValidators([Validators.required, Validators.min(1), Validators.max(100)]);
      } else {
        valueControl?.setValidators([Validators.required, Validators.min(0.01)]);
      }
      valueControl?.updateValueAndValidity();
    });

    this.couponForm.get('scope')?.valueChanges.subscribe((scope: CouponScope) => {
      const catControl = this.couponForm.get('category_ids');
      const prodControl = this.couponForm.get('product_ids');

      if (scope === 'CATEGORIES') {
        catControl?.setValidators([Validators.required]);
        prodControl?.clearValidators();
        prodControl?.setValue([]);
      } else if (scope === 'PRODUCTS') {
        prodControl?.setValidators([Validators.required]);
        catControl?.clearValidators();
        catControl?.setValue([]);
      } else {
        catControl?.clearValidators();
        catControl?.setValue([]);
        prodControl?.clearValidators();
        prodControl?.setValue([]);
      }

      catControl?.updateValueAndValidity();
      prodControl?.updateValueAndValidity();
    });
  }

  public onCategorySelectionChange(event: Event): void {
    const select = event.target as HTMLSelectElement;
    const selected = Array.from(select.selectedOptions).map((opt) => Number(opt.value));
    this.couponForm.get('category_ids')?.setValue(selected);
    this.couponForm.get('category_ids')?.markAsTouched();
  }

  public onProductSelectionChange(event: Event): void {
    const select = event.target as HTMLSelectElement;
    const selected = Array.from(select.selectedOptions).map((opt) => opt.value);
    this.couponForm.get('product_ids')?.setValue(selected);
    this.couponForm.get('product_ids')?.markAsTouched();
  }

  public onSubmit(): void {
    if (this.couponForm.invalid) {
      this.couponForm.markAllAsTouched();
      this.notificationService.error(
        'Formulario incompleto',
        'Por favor, revise los campos requeridos antes de guardar el cupón.'
      );
      return;
    }

    const formValues = this.couponForm.value;
    const expiryDate = new Date(formValues.expires_at);
    if (expiryDate <= new Date()) {
      this.notificationService.error(
        'Fecha inválida',
        'La fecha de expiración debe ser estrictamente posterior a la fecha y hora actual.'
      );
      return;
    }

    const payload: CreateCouponPayload = {
      code: formValues.code.trim().toUpperCase(),
      type: formValues.type,
      scope: formValues.scope,
      exclude_flash_items: Boolean(formValues.exclude_flash_items),
      value: Number(formValues.value),
      min_purchase_amount: formValues.min_purchase_amount ? Number(formValues.min_purchase_amount) : 0,
      usage_limit_global: formValues.usage_limit_global ? Number(formValues.usage_limit_global) : null,
      usage_limit_per_user: formValues.usage_limit_per_user ? Number(formValues.usage_limit_per_user) : 1,
      starts_at: formValues.starts_at ? formValues.starts_at : null,
      expires_at: formValues.expires_at,
      category_ids: formValues.scope === 'CATEGORIES' ? formValues.category_ids : undefined,
      product_ids: formValues.scope === 'PRODUCTS' ? formValues.product_ids : undefined,
    };

    this.couponService.createCoupon(payload).subscribe({
      next: (res) => {
        this.notificationService.success(
          '¡Cupón Creado!',
          `El cupón ${res.data.code} ha sido registrado exitosamente en la tienda.`
        );
        this.resetForm();
        this.loadCoupons();
      },
      error: (err) => {
        const errorMsg = err?.error?.message || 'No fue posible registrar el cupón de descuento.';
        this.notificationService.error('Error de Parametrización', errorMsg);
      },
    });
  }

  public resetForm(): void {
    this.couponForm.reset({
      type: 'percentage',
      scope: 'ALL',
      exclude_flash_items: true,
      value: 10,
      min_purchase_amount: 0,
      usage_limit_per_user: 1,
      category_ids: [],
      product_ids: [],
    });
    this.initForm();
  }
}