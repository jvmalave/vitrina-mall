import { ChangeDetectionStrategy, Component, OnInit, inject, signal, computed } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormBuilder, FormGroup, ReactiveFormsModule, Validators, AbstractControl, ValidationErrors } from '@angular/forms';
import { FlashSaleAdminService } from '../../core/services/flash-sale-admin.service';
import { NotificationService } from '../../core/services/notification.service';
import { TenantSettingsClientService } from '../../core/services/tenant-settings-client.service';
import { CreateBatchFlashSalePayload, SelectorProduct, SelectorVariant } from '../../core/models/flash-sale.model';

function futureDateUtcValidator(control: AbstractControl): ValidationErrors | null {
  if (!control.value) {
    return null;
  }
  const selectedDate = new Date(control.value).getTime();
  const now = new Date().getTime();
  return selectedDate <= now ? { pastDate: true } : null;
}

@Component({
  selector: 'vm-flash-sales',
  standalone: true,
  imports: [CommonModule, ReactiveFormsModule],
  templateUrl: './flash-sales.component.html',
  styleUrls: ['./flash-sales.component.scss'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class FlashSalesComponent implements OnInit {
  private readonly fb = inject(FormBuilder);
  private readonly flashSaleService = inject(FlashSaleAdminService);
  private readonly notifier = inject(NotificationService);
  private readonly settingsService = inject(TenantSettingsClientService);

  public readonly currentPlanName = computed<string>(() => {
    return this.settingsService.settingsState()?.plan?.name || "tu plan actual";
  });

  public readonly flashSalesMode = computed<string>(() => {
    const plan = this.settingsService.settingsState()?.plan;
    if (!plan) return "unlimited";
    const mode = plan.features?.marketing?.flash_sales_mode;
    if (mode) return mode;
    if (plan.level <= 1) return "basic";
    return "unlimited";
  });

  public readonly maxFlashSales = computed<number | null>(() => {
    const plan = this.settingsService.settingsState()?.plan;
    if (!plan) return null;
    if (this.flashSalesMode() === "basic") {
      return plan.features?.marketing?.max_active_flash_sales ?? (plan.level === 0 ? 1 : 3);
    }
    return null;
  });

  public readonly isFlashBlocked = computed<boolean>(() => this.flashSalesMode() === "none");

  public readonly isFlashLimitReached = computed<boolean>(() => {
    const max = this.maxFlashSales();
    return max !== null && this.flashSales().length >= max;
  });

  public readonly flashSales = this.flashSaleService.flashSales;
  public readonly selectorProducts = this.flashSaleService.selectorProducts;
  public readonly loading = this.flashSaleService.loading;

  // Señales reactivas para cascada y creación masiva
  public readonly selectedProductId = signal<string>('');
  public readonly applyToAll = signal<boolean>(false);
  public readonly selectedVariantIds = signal<number[]>([]);

  // Señales reactivas para revocación masiva en tabla inferior
  public readonly selectedActiveSaleIds = signal<number[]>([]);
  public readonly showCreateForm = signal<boolean>(false);
  public readonly searchTerm = signal<string>('');
  public readonly statusFilter = signal<'all' | 'active' | 'expiring' | 'scheduled'>('all');

  public readonly filteredFlashSales = computed(() => {
    const term = this.searchTerm().trim().toLowerCase();
    const filter = this.statusFilter();
    const now = Date.now();
    const in24h = now + 24 * 60 * 60 * 1000;

    return this.flashSales().filter((item: any) => {
      const startsAt = item.flash_starts_at ? new Date(item.flash_starts_at).getTime() : 0;
      const endsAt = item.flash_ends_at ? new Date(item.flash_ends_at).getTime() : 0;

      if (filter === 'scheduled' && !(startsAt > now)) return false;
      if (filter === 'active' && startsAt > now) return false;
      if (filter === 'expiring' && !(endsAt > now && endsAt <= in24h)) return false;

      if (!term) return true;
      return [item.sku, item.product?.name, item.id]
        .some((v) => String(v ?? '').toLowerCase().includes(term));
    });
  });

  public toggleCreateForm(): void {
    this.showCreateForm.update((v) => !v);
  }

  public readonly isAllActiveSalesSelected = computed<boolean>(() => {
    const active = this.flashSales();
    const selected = this.selectedActiveSaleIds();
    return active.length > 0 && selected.length === active.length;
  });

  public readonly currentProductVariants = computed<SelectorVariant[]>(() => {
    const prodId = this.selectedProductId();
    if (!prodId) return [];
    const prod = this.selectorProducts().find((p) => String(p.id) === String(prodId));
    return prod ? prod.variants : [];
  });

  public form: FormGroup = this.fb.group({
    product_id: ['', [Validators.required]],
    discount_mode: ['percentage', [Validators.required]],
    flash_price: [null, [Validators.required, Validators.min(0.01)]],
    flash_starts_at: [''],
    flash_ends_at: ['', [Validators.required, futureDateUtcValidator]],
  });

  public ngOnInit(): void {
    this.settingsService.ensureTaxRatesLoaded();
    this.flashSaleService.fetchFlashSales().subscribe({
      error: () => this.notifier.error('Error', 'No se pudieron recuperar las ofertas flash.'),
    });

    this.flashSaleService.fetchSelectorProducts().subscribe({
      error: () => this.notifier.error('Error', 'No se pudo cargar el listado de productos.'),
    });
  }

  public onProductChange(event: Event): void {
    const target = event.target as HTMLSelectElement;
    const prodId = target.value;
    this.selectedProductId.set(prodId);
    this.applyToAll.set(false);
    this.selectedVariantIds.set([]);
  }

  public toggleApplyToAll(event: Event): void {
    const isChecked = (event.target as HTMLInputElement).checked;
    this.applyToAll.set(isChecked);

    if (isChecked) {
      const allIds = this.currentProductVariants().map((v) => v.id);
      this.selectedVariantIds.set(allIds);
    } else {
      this.selectedVariantIds.set([]);
    }
  }

  public onVariantCheck(variantId: number, event: Event): void {
    const isChecked = (event.target as HTMLInputElement).checked;
    const current = this.selectedVariantIds();

    if (isChecked) {
      this.selectedVariantIds.set([...current, variantId]);
    } else {
      const updated = current.filter((id) => id !== variantId);
      this.selectedVariantIds.set(updated);
      this.applyToAll.set(false);
    }
  }

  public isVariantChecked(variantId: number): boolean {
    return this.selectedVariantIds().includes(variantId);
  }

  // --- MÉTODOS PARA GESTIÓN Y REVOCACIÓN EN TABLA INFERIOR ---

  public toggleSelectAllActiveSales(event: Event): void {
    const isChecked = (event.target as HTMLInputElement).checked;
    if (isChecked) {
      this.selectedActiveSaleIds.set(this.flashSales().map((sale) => sale.id));
    } else {
      this.selectedActiveSaleIds.set([]);
    }
  }

  public onActiveSaleCheck(variantId: number, event: Event): void {
    const isChecked = (event.target as HTMLInputElement).checked;
    const current = this.selectedActiveSaleIds();
    if (isChecked) {
      this.selectedActiveSaleIds.set([...current, variantId]);
    } else {
      this.selectedActiveSaleIds.set(current.filter((id) => id !== variantId));
    }
  }

  public isActiveSaleChecked(variantId: number): boolean {
    return this.selectedActiveSaleIds().includes(variantId);
  }

  /**
   * Valida colisiones de promociones activas y solicita confirmación
   * a través del servicio centralizado NotificationService antes de despachar.
   */

  public computeVariantPreview(regularPrice: number): { finalPrice: number | null; isInvalid: boolean; reason: string } {
    const rawVal = Number(this.form.get('flash_price')?.value);
    const mode = String(this.form.get('discount_mode')?.value || 'percentage');
    if (!Number.isFinite(rawVal) || rawVal <= 0) {
      return { finalPrice: null, isInvalid: false, reason: '' };
    }

    let finalPrice: number;
    if (mode === 'percentage') {
      if (rawVal >= 100) {
        return { finalPrice: 0, isInvalid: true, reason: 'El porcentaje debe ser menor a 100%' };
      }
      finalPrice = Math.round(regularPrice * (1 - rawVal / 100) * 100) / 100;
    } else if (mode === 'fixed_amount') {
      finalPrice = Math.round((regularPrice - rawVal) * 100) / 100;
    } else {
      finalPrice = Math.round(rawVal * 100) / 100;
    }

    if (finalPrice <= 0) {
      return { finalPrice, isInvalid: true, reason: 'Resulta en $0 o negativo' };
    }
    if (finalPrice >= regularPrice) {
      return { finalPrice, isInvalid: true, reason: 'Igual o mayor al precio base' };
    }

    return { finalPrice, isInvalid: false, reason: '' };
  }

  public getPriceInputLabel(): string {
    const mode = String(this.form.get('discount_mode')?.value || 'percentage');
    if (mode === 'percentage') return 'Porcentaje de Descuento (% OFF) *';
    if (mode === 'fixed_amount') return 'Monto a Descontar (-$) *';
    return 'Precio Promocional Fijo ($) *';
  }

  public getPriceInputPlaceholder(): string {
    const mode = String(this.form.get('discount_mode')?.value || 'percentage');
    if (mode === 'percentage') return 'Ej: 20 (para 20% OFF)';
    if (mode === 'fixed_amount') return 'Ej: 15.00 (resta $15 a cada variante)';
    return 'Ej: 25.00 (precio final fijo)';
  }

  public async onSubmit(): Promise<void> {
    if (this.form.invalid) {
      this.form.markAllAsTouched();
      this.notifier.warning('Precaución', 'Por favor complete todos los campos obligatorios.');
      return;
    }

    const targetIds = this.selectedVariantIds();
    if (targetIds.length === 0) {
      this.notifier.warning('Selección requerida', 'Debe seleccionar al menos una variante para aplicar la oferta.');
      return;
    }


    // Guardrail de integridad: flash_price calculado siempre debe ser > 0 y < regular_price
    const invalidPriceVariants = this.currentProductVariants().filter((v) => {
      if (!targetIds.includes(v.id)) return false;
      return this.computeVariantPreview(v.regular_price).isInvalid;
    });

    if (invalidPriceVariants.length > 0) {
      const detail = invalidPriceVariants
        .map((v) => {
          const p = this.computeVariantPreview(v.regular_price);
          return `${v.sku} (Base: ${v.regular_price.toFixed(2)} → Flash: ${(p.finalPrice ?? 0).toFixed(2)})`;
        })
        .join(', ');
      this.notifier.warning(
        'Precio promocional inválido',
        `La oferta no puede igualar o superar el precio base ni ser $0. Revise: ${detail}`
      );
      return;
    }

    // Detectar si existen variantes que ya poseen promoción activa
    const conflictingVariants = this.currentProductVariants().filter(
      (v) => targetIds.includes(v.id) && v.flash_price !== null && v.flash_price > 0
    );

    if (conflictingVariants.length > 0) {
      const conflictingListHtml = conflictingVariants
        .map((v) => `<li><strong>${v.sku}</strong> (Oferta actual: $${Number(v.flash_price).toFixed(2)})</li>`)
        .join('');

      const customHtml = `
        <p style="font-size: 0.9rem; color: #475569; margin-bottom: 0.75rem;">
          Se detectaron <strong>${conflictingVariants.length}</strong> variante(s) seleccionada(s) que ya poseen una oferta flash vigente:
        </p>
        <ul style="text-align: left; font-size: 0.85rem; max-height: 140px; overflow-y: auto; margin-bottom: 1rem;">
          ${conflictingListHtml}
        </ul>
        <p style="font-size: 0.85rem; color: #dc2626; font-weight: 600;">
          ¿Desea sustituir sus precios y fechas por los nuevos valores configurados?
        </p>
      `;

      const confirmResult = await this.notifier.confirm(
        '¿Actualizar promociones activas?',
        '',
        'Sí, actualizar',
        false,
        customHtml
      );

      if (!confirmResult.isConfirmed) {
        return;
      }
    }

    this.dispatchBatchFlashSale(targetIds);
  }

  private dispatchBatchFlashSale(targetIds: number[]): void {
    const val = this.form.value;
    const payload: CreateBatchFlashSalePayload = {
      variant_ids: targetIds,
      discount_mode: val.discount_mode || 'percentage',
      discount_value: Number(val.flash_price),
      flash_price: Number(val.flash_price),
      flash_starts_at: val.flash_starts_at ? new Date(val.flash_starts_at).toISOString() : null,
      flash_ends_at: new Date(val.flash_ends_at).toISOString(),
    };

    this.flashSaleService.createBatchFlashSale(payload).subscribe({
      next: (res) => {
        this.notifier.toast(res.message || 'Oferta flash parametrizada con éxito.', 'success');
        this.form.reset({ product_id: '', discount_mode: 'percentage' });
        this.selectedProductId.set('');
        this.applyToAll.set(false);
        this.selectedVariantIds.set([]);
      },
      error: (err) => {
        this.notifier.error('Error', err.error?.message || 'Error al registrar la oferta flash.');
      },
    });
  }

  public async onRevoke(variantId: number): Promise<void> {
    const confirmResult = await this.notifier.confirm(
      '¿Revocar oferta flash?',
      'La variante seleccionada retornará a su precio regular de forma inmediata.',
      'Sí, revocar',
      true
    );

    if (confirmResult.isConfirmed) {
      this.flashSaleService.removeFlashSale(variantId).subscribe({
        next: () => this.notifier.toast('Oferta flash revocada con éxito.', 'info'),
        error: () => this.notifier.error('Error', 'No se pudo revocar la oferta flash.'),
      });
    }
  }

  /**
   * Despacha la revocación masiva delegando el diálogo al servicio centralizado.
   */
  public async onBatchRevokeSelected(): Promise<void> {
    const selectedIds = this.selectedActiveSaleIds();
    if (selectedIds.length === 0) {
      return;
    }

    const confirmResult = await this.notifier.confirm(
      '¿Revocar ofertas seleccionadas?',
      `Se revocarán ${selectedIds.length} oferta(s) flash simultáneamente, restaurando sus precios regulares.`,
      `Sí, revocar (${selectedIds.length})`,
      true
    );

    if (confirmResult.isConfirmed) {
      this.flashSaleService.revokeBatchFlashSales(selectedIds).subscribe({
        next: (res) => {
          this.notifier.toast(res.message || 'Ofertas flash revocadas exitosamente.', 'success');
          this.selectedActiveSaleIds.set([]);
        },
        error: (err) => {
          this.notifier.error('Error', err.error?.message || 'Error al revocar las ofertas flash en lote.');
        },
      });
    }
  }
}