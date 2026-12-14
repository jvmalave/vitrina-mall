import { Component, DestroyRef, OnInit, computed, inject, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { HttpClient } from '@angular/common/http';
import Swal from 'sweetalert2';
import { InventoryClientService } from '../../core/services/inventory-client.service';
import { InventoryVariantItem } from '../../core/models/inventory.model';
import { TenantDashboardClientService } from '../../core/services/tenant-dashboard-client.service';
import { TenantSettingsClientService } from '../../core/services/tenant-settings-client.service';

export interface PosSessionItem {
  id: string;
  user_id: string;
  user_name: string;
  register_label: string;
  status: "open" | "closed";
  opening_cash_usd: number;
  opening_cash_ves: number;
  closing_cash_usd: number | null;
  closing_cash_ves: number | null;
  sales_count: number;
  total_sales_usd: number;
  payment_breakdown: Record<string, number>;
  closing_notes: string | null;
  opened_at: string;
  closed_at: string | null;
}

export interface PosSessionPolicy {
  mode: "single_register" | "multi_session";
  max_open_sessions: number;
  plan_name: string;
  plan_level: number;
}

export interface PosSessionState {
  policy: PosSessionPolicy;
  can_view_history?: boolean;
  can_operate_pos?: boolean;
  my_session: PosSessionItem | null;
  open_sessions: PosSessionItem[];
  recent_closed: PosSessionItem[];
}

export interface PosProductGroup {
  product_id: string;
  product_name: string;
  category_name: string;
  variants: InventoryVariantItem[];
  total_stock: number;
  min_price: number;
  max_price: number;
  has_flash: boolean;
  in_ticket_qty: number;
}

export interface PosTicketLine {
  variant: InventoryVariantItem;
  quantity: number;
}

export type PosPaymentMethod = 'pos_cash_usd' | 'pos_cash_ves' | 'pos_pago_movil' | 'pos_debit_card' | 'pos_zelle' | 'pos_binance' | 'pos_credit';

export interface PosCustomerOption {
  id: string;
  full_name: string;
  id_number: string | null;
  current_balance: string;
  credit_limit: string;
  credit_blocked?: boolean;
  credit_blocked_reason?: string | null;
}

@Component({
  selector: 'app-pos',
  standalone: true,
  imports: [CommonModule, FormsModule],
  templateUrl: './pos.component.html',
  styleUrls: ['./pos.component.scss']
})
export class PosComponent implements OnInit {
  private readonly inventoryService = inject(InventoryClientService);
  private readonly dashboardService = inject(TenantDashboardClientService);
  private readonly settingsService = inject(TenantSettingsClientService);
  private readonly http = inject(HttpClient);
  private readonly destroyRef = inject(DestroyRef);

  readonly catalogVariants = signal<InventoryVariantItem[]>([]);
  readonly searchTerm = signal<string>('');
  readonly flashOnly = signal<boolean>(false);
  readonly selectedCategory = signal<string>('all');
  readonly catalogPage = signal<number>(1);
  readonly catalogPageSize = 12;
  readonly activeVariantModalProduct = signal<PosProductGroup | null>(null);
  readonly isCheckoutModalOpen = signal<boolean>(false);
  readonly isLoadingCatalog = signal<boolean>(true);
  readonly isSubmitting = signal<boolean>(false);

  // Control de sesiones de caja POS (1 Caja vs Multi-sesión)
  readonly posSessionState = signal<PosSessionState | null>(null);
  readonly isSessionLoading = signal<boolean>(false);
  readonly myPosSession = computed<PosSessionItem | null>(() => this.posSessionState()?.my_session ?? null);
  readonly openPosSessions = computed<PosSessionItem[]>(() => this.posSessionState()?.open_sessions ?? []);
  readonly posPolicy = computed<PosSessionPolicy>(() => this.posSessionState()?.policy ?? {
    mode: "single_register",
    max_open_sessions: 1,
    plan_name: "tu plan",
    plan_level: 1,
  });
  readonly canViewHistory = computed<boolean>(() => !!this.posSessionState()?.can_view_history);
  readonly canOperatePos = computed<boolean>(() => this.posSessionState()?.can_operate_pos !== false);
  readonly showClosureHistory = signal<boolean>(false);
  readonly closureHistory = signal<PosSessionItem[]>([]);
  readonly isLoadingHistory = signal<boolean>(false);

  readonly isSingleRegisterConflict = computed<boolean>(() => {
    return !this.myPosSession() && this.posPolicy().mode === "single_register" && this.openPosSessions().length >= 1;
  });

  // Tasa BCV vigente y directorio de clientes para ventas a crédito
  readonly bcvRate = signal<number>(0);
  readonly customersList = signal<PosCustomerOption[]>([]);
  readonly selectedCustomerId = signal<string>('');
  readonly creditInstallments = signal<number>(1);
  readonly creditDueDate = signal<string>(this.computeFutureDateIso(7));
  readonly initialPaymentAmount = signal<number>(0);
  readonly initialPaymentMethod = signal<string>('pos_cash_usd');

  readonly effectiveInitialUsd = computed<number>(() => {
    if (this.paymentMethod() !== 'pos_credit') return 0;
    const raw = Math.max(0, Number(this.initialPaymentAmount() || 0));
    const maxAllowed = Math.max(0, Number((this.totalUsd() - 0.01).toFixed(2)));
    return Math.min(raw, maxAllowed);
  });

  readonly financedCreditUsd = computed<number>(() => {
    return Math.max(0, Number((this.totalUsd() - this.effectiveInitialUsd()).toFixed(2)));
  });

  readonly allowsCustomerCredit = computed<boolean>(() => {
    const plan = this.settingsService.settingsState()?.plan;
    if (!plan) return true;
    if (plan.features?.customer_credit !== undefined) {
      return !!plan.features.customer_credit.enabled;
    }
    return (plan.level ?? 1) >= 2;
  });

  readonly currentPlanName = computed<string>(() => {
    return this.settingsService.settingsState()?.plan?.name || "tu plan actual";
  });

  selectCreditMethod(): void {
    if (!this.allowsCustomerCredit()) {
      Swal.fire({
        icon: "info",
        title: "Módulo disponible desde Plan Crecimiento",
        text: `La venta a crédito (fiado / libreta digital) no está incluida en ${this.currentPlanName()}. Actualiza al Plan Crecimiento o Consolidado para habilitarla.`,
        confirmButtonText: "Entendido",
        confirmButtonColor: "#0f172a",
      });
      return;
    }
    this.paymentMethod.set("pos_credit");
  }

  readonly finalMaturityDateIso = computed<string>(() => {
    const baseStr = this.creditDueDate();
    if (!baseStr) return '';
    const parts = baseStr.split('-').map(Number);
    const d = new Date(parts[0], parts[1] - 1, parts[2]);
    d.setDate(d.getDate() + 7 * (Math.max(1, this.creditInstallments()) - 1));
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  });

  readonly selectedCustomerObj = computed<PosCustomerOption | null>(() => {
    const id = this.selectedCustomerId();
    if (!id) return null;
    return this.customersList().find((c) => c.id === id) ?? null;
  });

  // Ticket de venta rápida
  readonly ticketLines = signal<PosTicketLine[]>([]);
  readonly paymentMethod = signal<PosPaymentMethod>('pos_cash_usd');
  readonly paymentReference = signal<string>('');
  readonly discountAmount = signal<number>(0);
  readonly applyTax = signal<boolean>(true);
  readonly pricesIncludeTax = signal<boolean>(true);
  readonly cashReceived = signal<number | null>(null);

  // Datos opcionales del cliente
  readonly customerName = signal<string>('');
  readonly customerPhone = signal<string>('');
  readonly customerEmail = signal<string>('');


  readonly availableCategories = computed<string[]>(() => {
    const set = new Set<string>();
    for (const v of this.catalogVariants()) {
      const cat = (v.category_name || 'Sin categoría').trim();
      if (cat) set.add(cat);
    }
    return Array.from(set).sort((a, b) => a.localeCompare(b));
  });

  readonly groupedProducts = computed<PosProductGroup[]>(() => {
    const selectedCat = this.selectedCategory();
    const ticketQtyByVariant = new Map<number, number>();
    for (const line of this.ticketLines()) {
      ticketQtyByVariant.set(line.variant.id, line.quantity);
    }

    const map = new Map<string, PosProductGroup>();
    for (const v of this.filteredVariants()) {
      const cat = (v.category_name || 'Sin categoría').trim();
      if (selectedCat !== 'all' && cat !== selectedCat) {
        continue;
      }

      const key = String(v.product_id || v.product_name);
      const unitPrice = this.getUnitEffectivePrice(v);
      const inTicket = ticketQtyByVariant.get(v.id) ?? 0;

      const existing = map.get(key);
      if (!existing) {
        map.set(key, {
          product_id: key,
          product_name: v.product_name,
          category_name: cat,
          variants: [v],
          total_stock: Math.max(0, Number(v.stock || 0)),
          min_price: unitPrice,
          max_price: unitPrice,
          has_flash: Boolean(v.is_flash_active && v.stock > 0),
          in_ticket_qty: inTicket,
        });
      } else {
        existing.variants.push(v);
        existing.total_stock += Math.max(0, Number(v.stock || 0));
        existing.min_price = Math.min(existing.min_price, unitPrice);
        existing.max_price = Math.max(existing.max_price, unitPrice);
        if (v.is_flash_active && v.stock > 0) existing.has_flash = true;
        existing.in_ticket_qty += inTicket;
      }
    }

    return Array.from(map.values()).sort((a, b) => {
      if (a.total_stock > 0 && b.total_stock <= 0) return -1;
      if (a.total_stock <= 0 && b.total_stock > 0) return 1;
      return a.product_name.localeCompare(b.product_name);
    });
  });

  readonly totalCatalogPages = computed<number>(() => {
    return Math.max(1, Math.ceil(this.groupedProducts().length / this.catalogPageSize));
  });

  readonly paginatedProducts = computed<PosProductGroup[]>(() => {
    const safePage = Math.min(this.catalogPage(), this.totalCatalogPages());
    const start = (safePage - 1) * this.catalogPageSize;
    return this.groupedProducts().slice(start, start + this.catalogPageSize);
  });

  readonly totalTicketUnits = computed<number>(() => {
    return this.ticketLines().reduce((acc, line) => acc + line.quantity, 0);
  });

  readonly activeFlashCount = computed<number>(() => {
    return this.catalogVariants().filter((v) => Boolean(v.is_flash_active)).length;
  });

  readonly filteredVariants = computed<InventoryVariantItem[]>(() => {
    const term = this.searchTerm().trim().toLowerCase();
    const onlyFlash = this.flashOnly();
    let list = this.catalogVariants();

    if (onlyFlash) {
      list = list.filter((v) => Boolean(v.is_flash_active));
    }

    if (!term) {
      return list;
    }

    return list.filter(
      (v) =>
        v.sku.toLowerCase().includes(term) ||
        v.product_name.toLowerCase().includes(term) ||
        (v.combination || '').toLowerCase().includes(term) ||
        (v.category_name || '').toLowerCase().includes(term)
    );
  });

  readonly subtotalUsd = computed<number>(() => {
    return this.ticketLines().reduce(
      (acc, line) => acc + this.getUnitEffectivePrice(line.variant) * line.quantity,
      0
    );
  });

  readonly effectiveDiscountUsd = computed<number>(() => {
    const d = Math.max(0, Number(this.discountAmount() || 0));
    return Math.min(d, this.subtotalUsd());
  });

  readonly taxBreakdown = computed(() => {
    const grossSub = this.subtotalUsd();
    const disc = this.effectiveDiscountUsd();
    const apply = this.applyTax();
    const includeTax = this.pricesIncludeTax();

    let exempt = 0;
    let taxable = 0;
    let taxTotal = 0;
    const byRate = new Map<number, { rate: number; base: number; tax: number }>();

    for (const line of this.ticketLines()) {
      const lineGross = this.getUnitEffectivePrice(line.variant) * line.quantity;
      const lineDisc = grossSub > 0 ? disc * (lineGross / grossSub) : 0;
      const netAmount = Math.max(0, lineGross - lineDisc);
      const rate = apply ? Number(line.variant.effective_tax_rate ?? 16) : 0;

      if (rate <= 0) {
        exempt += netAmount;
      } else if (includeTax) {
        const netBase = netAmount / (1 + rate / 100);
        const lineTax = netAmount - netBase;
        taxable += netBase;
        taxTotal += lineTax;
        const prev = byRate.get(rate) ?? { rate, base: 0, tax: 0 };
        prev.base += netBase;
        prev.tax += lineTax;
        byRate.set(rate, prev);
      } else {
        const lineTax = netAmount * (rate / 100);
        taxable += netAmount;
        taxTotal += lineTax;
        const prev = byRate.get(rate) ?? { rate, base: 0, tax: 0 };
        prev.base += netAmount;
        prev.tax += lineTax;
        byRate.set(rate, prev);
      }
    }

    const rateGroups = Array.from(byRate.values()).map((g) => ({
      rate: g.rate,
      base: Number(g.base.toFixed(2)),
      tax: Number(g.tax.toFixed(2)),
    }));

    return {
      exempt: Number(exempt.toFixed(2)),
      taxable: Number(taxable.toFixed(2)),
      tax: Number(taxTotal.toFixed(2)),
      rateGroups,
    };
  });

  readonly exemptSubtotal = computed<number>(() => this.taxBreakdown().exempt);
  readonly taxableBase = computed<number>(() => this.taxBreakdown().taxable);
  readonly taxRateGroups = computed(() => this.taxBreakdown().rateGroups);
  readonly taxUsd = computed<number>(() => this.taxBreakdown().tax);

  readonly totalUsd = computed<number>(() => {
    const raw = Math.max(0, this.exemptSubtotal() + this.taxableBase() + this.taxUsd());
    return Number(raw.toFixed(2));
  });

  readonly totalVes = computed<number>(() => {
    const rate = this.bcvRate();
    if (rate <= 0) {
      return 0;
    }
    return Number((this.totalUsd() * rate).toFixed(2));
  });

  readonly changeAmount = computed<number>(() => {
    const received = Number(this.cashReceived() ?? 0);
    if (received <= 0) {
      return 0;
    }
    if (this.paymentMethod() === 'pos_cash_usd') {
      return Math.max(0, Number((received - this.totalUsd()).toFixed(2)));
    }
    if (this.paymentMethod() === 'pos_cash_ves') {
      return Math.max(0, Number((received - this.totalVes()).toFixed(2)));
    }
    return 0;
  });

  ngOnInit(): void {
    this.loadPosSessions();
    this.loadCatalog();
        this.loadCustomersDirectory();
    if (typeof window !== 'undefined') {
      const onFocus = () => this.loadPosSessions();
      window.addEventListener('focus', onFocus);
      this.destroyRef.onDestroy(() => window.removeEventListener('focus', onFocus));
    }
    this.loadBcvRate();
    this.settingsService.getAdminSettings().subscribe({ next: (res) => { if (res?.data?.financial) { this.pricesIncludeTax.set(res.data.financial.prices_include_tax ?? true); } } });
    this.loadCustomersDirectory();
  }


  onSearchTermChange(value: string): void {
    this.searchTerm.set(value);
    this.catalogPage.set(1);
  }

  selectCategory(cat: string): void {
    this.selectedCategory.set(cat);
    this.catalogPage.set(1);
  }

  toggleFlashOnly(): void {
    this.flashOnly.set(!this.flashOnly());
    this.catalogPage.set(1);
  }

  setCatalogPage(page: number): void {
    const clamped = Math.max(1, Math.min(page, this.totalCatalogPages()));
    this.catalogPage.set(clamped);
  }

  onSearchEnter(): void {
    const term = this.searchTerm().trim().toLowerCase();
    if (!term) return;
    const exactMatch = this.catalogVariants().find(
      (v) => v.sku.toLowerCase() === term && v.stock > 0
    );
    if (exactMatch) {
      this.addVariantToTicket(exactMatch);
      this.searchTerm.set('');
      this.catalogPage.set(1);
    }
  }

  handleProductTileClick(group: PosProductGroup): void {
    if (group.total_stock <= 0) return;
    if (group.variants.length === 1) {
      this.addVariantToTicket(group.variants[0]);
      return;
    }
    this.activeVariantModalProduct.set(group);
  }

  closeVariantModal(): void {
    this.activeVariantModalProduct.set(null);
  }

  getVariantQtyInTicket(variantId: number): number {
    return this.ticketLines().find((l) => l.variant.id === variantId)?.quantity ?? 0;
  }

  openCheckoutModal(): void {
    this.isCheckoutModalOpen.set(true);
  }

  closeCheckoutModal(): void {
    this.isCheckoutModalOpen.set(false);
  }

  getUnitEffectivePrice(variant: InventoryVariantItem): number {
    if (variant.is_flash_active && variant.flash_price !== null && variant.flash_price !== undefined) {
      return Number(variant.flash_price);
    }
    if (variant.effective_price !== null && variant.effective_price !== undefined) {
      return Number(variant.effective_price);
    }
    return Number(variant.price ?? 0);
  }

  loadCatalog(): void {
    this.loadPosSessions();
    this.isLoadingCatalog.set(true);
    this.inventoryService.getInventory('', false).subscribe({
      next: (res) => {
        this.catalogVariants.set(res.data || []);
        this.isLoadingCatalog.set(false);
      },
      error: () => {
        this.isLoadingCatalog.set(false);
      }
    });
  }

  private computeFutureDateIso(days: number): string {
    const d = new Date();
    d.setDate(d.getDate() + days);
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${y}-${m}-${day}`;
  }

  onCreditInstallmentsChange(weeks: number): void {
    const w = Math.max(1, Number(weeks || 1));
    this.creditInstallments.set(w);
    if (!this.creditDueDate()) {
      this.creditDueDate.set(this.computeFutureDateIso(7));
    }
  }

  private loadCustomersDirectory(): void {
    this.http.get<any>('/api/v1/admin/customers').subscribe({
      next: (res) => {
        this.customersList.set(res.data || []);
      }
    });
  }

  private loadBcvRate(): void {
    this.dashboardService.getSummary('today').subscribe({
      next: (summary) => {
        const parsed = parseFloat(summary.exchange_rate?.rate_ves ?? '0');
        if (!Number.isNaN(parsed) && parsed > 0) {
          this.bcvRate.set(parsed);
        }
      }
    });
  }

  addVariantToTicket(variant: InventoryVariantItem): void {
    if (variant.stock <= 0) {
      return;
    }

    const current = this.ticketLines();
    const existingIdx = current.findIndex((l) => l.variant.id === variant.id);

    if (existingIdx >= 0) {
      const existing = current[existingIdx];
      if (existing.quantity >= variant.stock) {
        Swal.fire({
          icon: 'warning',
          title: 'Stock máximo alcanzado',
          text: `Solo quedan ${variant.stock} unidades disponibles de ${variant.sku}.`,
          timer: 1800,
          showConfirmButton: false,
          toast: true,
          position: 'top-end'
        });
        return;
      }
      const updated = [...current];
      updated[existingIdx] = { ...existing, quantity: existing.quantity + 1 };
      this.ticketLines.set(updated);
    } else {
      this.ticketLines.set([...current, { variant, quantity: 1 }]);
    }
  }

  updateLineQuantity(variantId: number, delta: number): void {
    const updated: PosTicketLine[] = [];
    for (const line of this.ticketLines()) {
      if (line.variant.id !== variantId) {
        updated.push(line);
        continue;
      }
      const nextQty = line.quantity + delta;
      if (nextQty <= 0) {
        continue;
      }
      if (nextQty > line.variant.stock) {
        updated.push(line);
        continue;
      }
      updated.push({ ...line, quantity: nextQty });
    }
    this.ticketLines.set(updated);
  }

  clearTicket(): void {
    this.ticketLines.set([]);
        this.isCheckoutModalOpen.set(false);
    this.discountAmount.set(0);
    this.paymentReference.set('');
    this.cashReceived.set(null);
    this.selectedCustomerId.set('');
    this.initialPaymentAmount.set(0);
    this.creditInstallments.set(1);
    this.creditDueDate.set(this.computeFutureDateIso(7));
    this.customerName.set('');
    this.customerPhone.set('');
    this.customerEmail.set('');
  }

  submitPosSale(): void {
    if (this.ticketLines().length === 0 || this.isSubmitting()) {
      return;
    }

    this.isSubmitting.set(true);

    const payload = {
      items: this.ticketLines().map((l) => ({
        variant_id: l.variant.id,
        quantity: l.quantity
      })),
      payment_method: this.paymentMethod(),
      customer_id: this.paymentMethod() === 'pos_credit' ? (this.selectedCustomerId() || null) : null,
      installments_count: this.paymentMethod() === 'pos_credit' ? this.creditInstallments() : 1,
      installment_frequency: 'weekly',
      due_date: this.paymentMethod() === 'pos_credit' ? this.creditDueDate() : null,
      initial_payment_amount: this.paymentMethod() === 'pos_credit' ? this.effectiveInitialUsd() : 0,
      initial_payment_method: this.paymentMethod() === 'pos_credit' ? this.initialPaymentMethod() : null,
      payment_reference: this.paymentReference().trim() || null,
      discount_amount: this.effectiveDiscountUsd(),
      apply_tax: this.applyTax(),
      customer_name: this.customerName().trim() || null,
      customer_phone: this.customerPhone().trim() || null,
      customer_email: this.customerEmail().trim() || null
    };

    this.http.post<any>('/api/v1/admin/pos/orders', payload).subscribe({
      next: (res) => {
        this.isSubmitting.set(false);
        const data = res.data;
        Swal.fire({
          icon: 'success',
          title: '¡Venta Registrada!',
          html: data.payment_method === 'pos_credit'
            ? `Orden a crédito <strong>${data.order_number}</strong> por <strong>$${Number(data.grand_total).toFixed(2)} USD</strong>.<br>Inicial cobrada hoy: <strong>$${Number(data.initial_payment_amount || 0).toFixed(2)}</strong> · Saldo financiado: <strong>$${Number(data.financed_amount || data.grand_total).toFixed(2)}</strong>.`
            : `Orden <strong>${data.order_number}</strong> liquidada por <strong>$${Number(data.grand_total).toFixed(2)} USD</strong> (Bs. ${data.grand_total_ves}).<br><small>El inventario y las métricas del Dashboard se han actualizado.</small>`,
          confirmButtonColor: '#4BB543'
        });
        this.clearTicket();
        this.loadCatalog();
        this.loadCustomersDirectory();
      },
      error: (err) => {
        this.isSubmitting.set(false);
        const msg = err?.error?.message || 'No fue posible registrar la venta presencial.';
        Swal.fire({
          icon: 'error',
          title: 'Error en Venta Rápida',
          text: msg,
          confirmButtonColor: '#EF4444'
        });
      }
    });
  }

  loadPosSessions(): void {
    this.isSessionLoading.set(true);
    this.http.get<{ data: PosSessionState }>("/api/v1/admin/pos/sessions/current", { withCredentials: true }).subscribe({
      next: (res) => {
        this.posSessionState.set(res.data);
        if (Array.isArray(res.data?.recent_closed)) {
          this.closureHistory.set(res.data.recent_closed);
        }
        this.isSessionLoading.set(false);
      },
      error: () => {
        this.isSessionLoading.set(false);
      }
    });
  }

  async openPosSession(forceTakeover = false): Promise<void> {
    const outgoing = forceTakeover ? (this.openPosSessions()[0] ?? null) : null;
    const outgoingRecon = outgoing ? this.computeSessionCashReconciliation(outgoing) : null;
    const defaultTakeoverUsd = outgoingRecon ? outgoingRecon.expectedCashUsd : 0;
    const defaultTakeoverVes = outgoingRecon ? outgoingRecon.expectedCashVes : 0;

    const title = forceTakeover ? "Relevar Caja POS Activa" : "Abrir Caja POS";
    const takeoverSection = forceTakeover && outgoing && outgoingRecon
      ? `
        <div class="p-2 rounded bg-warning-subtle border border-warning-subtle mb-3 text-start small">
          <div class="fw-bold text-warning-emphasis mb-1">🔄 Arqueo de Entrega (Turno Saliente)</div>
          <div><strong>Operador saliente:</strong> ${outgoing.user_name} (${outgoing.register_label})</div>
          <div><strong>Ventas del turno:</strong> ${outgoing.sales_count} · <strong>Total Facturado:</strong> $${Number(outgoing.total_sales_usd).toFixed(2)}</div>
          <div><strong>Efectivo esperado al cierre:</strong> <strong class="text-primary">$${outgoingRecon.expectedCashUsd.toFixed(2)}</strong> · Bs. ${defaultTakeoverVes.toFixed(2)}</div>
          <div class="row g-2 mt-2">
            <div class="col-6">
              <label class="form-label small fw-semibold mb-1">Contado entrega (USD) *</label>
              <input id="swal-takeover-usd" type="number" min="0" step="0.01" class="form-control form-control-sm" value="${defaultTakeoverUsd.toFixed(2)}">
            </div>
            <div class="col-6">
              <label class="form-label small fw-semibold mb-1">Contado entrega (Bs.) *</label>
              <input id="swal-takeover-ves" type="number" min="0" step="0.01" class="form-control form-control-sm" value="${defaultTakeoverVes.toFixed(2)}">
            </div>
          </div>
          <div class="mt-2">
            <label class="form-label small fw-semibold mb-1">Observaciones del relevo</label>
            <input id="swal-takeover-notes" type="text" class="form-control form-control-sm" placeholder="Ej: Cambio de turno, caja cuadrada...">
          </div>
        </div>
      `
      : (forceTakeover
        ? '<p class="small text-warning-emphasis mb-2">Se cerrará la sesión abierta por el operador anterior y se iniciará tu turno.</p>'
        : "");

    const { value: formValues } = await Swal.fire({
      title,
      html: `
        ${takeoverSection}
        <div class="text-start">
          <div class="fw-bold small text-dark mb-1">${forceTakeover ? "🟢 Apertura de Tu Nuevo Turno" : "Datos de Apertura"}</div>
          <label class="form-label small fw-semibold mb-1">Nombre / Etiqueta de Caja</label>
          <input id="swal-pos-label" class="form-control form-control-sm mb-2" value="${outgoing?.register_label || "Caja Principal"}" placeholder="Ej: Caja Principal, Feria...">
          <div class="row g-2">
            <div class="col-6">
              <label class="form-label small fw-semibold mb-1">Fondo Inicial (USD)</label>
              <input id="swal-pos-usd" type="number" min="0" step="0.01" class="form-control form-control-sm" value="${defaultTakeoverUsd.toFixed(2)}">
            </div>
            <div class="col-6">
              <label class="form-label small fw-semibold mb-1">Fondo Inicial (Bs.)</label>
              <input id="swal-pos-ves" type="number" min="0" step="0.01" class="form-control form-control-sm" value="${defaultTakeoverVes.toFixed(2)}">
            </div>
          </div>
          <div class="mt-2 pt-2 border-top">
            <label class="form-label small fw-semibold mb-1">🔐 Confirma tu contraseña de usuario *</label>
            <input id="swal-pos-password" type="password" class="form-control form-control-sm" placeholder="Ingresa tu contraseña actual" autocomplete="current-password">
          </div>
        </div>
      `,
      showCancelButton: true,
      confirmButtonText: forceTakeover ? "Confirmar Relevo y Arqueo" : "Abrir Caja",
      cancelButtonText: "Cancelar",
      confirmButtonColor: "#111827",
      preConfirm: () => {
        const label = (document.getElementById("swal-pos-label") as HTMLInputElement)?.value?.trim() || "Caja Principal";
        const usd = parseFloat((document.getElementById("swal-pos-usd") as HTMLInputElement)?.value || "0") || 0;
        const ves = parseFloat((document.getElementById("swal-pos-ves") as HTMLInputElement)?.value || "0") || 0;
        const password = (document.getElementById("swal-pos-password") as HTMLInputElement)?.value || "";
        if (!password.trim()) {
          Swal.showValidationMessage("Debes ingresar tu contraseña para autorizar la apertura de caja.");
          return false;
        }
        const payload: Record<string, unknown> = {
          register_label: label,
          opening_cash_usd: usd,
          opening_cash_ves: ves,
          force_takeover: forceTakeover,
          operator_password: password,
        };
        if (forceTakeover && outgoing) {
          payload["takeover_closing_cash_usd"] = parseFloat((document.getElementById("swal-takeover-usd") as HTMLInputElement)?.value || "0") || 0;
          payload["takeover_closing_cash_ves"] = parseFloat((document.getElementById("swal-takeover-ves") as HTMLInputElement)?.value || "0") || 0;
          payload["takeover_closing_notes"] = (document.getElementById("swal-takeover-notes") as HTMLInputElement)?.value?.trim() || "";
        }
        return payload;
      }
    });

    if (!formValues) return;

    this.http.post<{ message: string; data: PosSessionItem }>("/api/v1/admin/pos/sessions/open", formValues, { withCredentials: true }).subscribe({
      next: (res) => {
        this.loadPosSessions();
        Swal.fire({ icon: "success", title: "Caja Abierta", text: res.message, timer: 1800, showConfirmButton: false });
      },
      error: (err) => {
        const msg = err?.error?.errors?.pos_session_conflict?.[0]
          || err?.error?.errors?.plan_limit?.[0]
          || err?.error?.message
          || "No se pudo abrir la caja POS.";
        Swal.fire({ icon: "warning", title: "No se pudo abrir la caja", text: msg });
      }
    });
  }

  computeSessionCashReconciliation(session: PosSessionItem): {
    cashSalesUsd: number;
    expectedCashUsd: number;
    countedCashUsd: number;
    diffUsd: number;
    status: "balanced" | "shortage" | "overage";
    cashSalesVes: number;
    expectedCashVes: number;
    countedCashVes: number;
    diffVes: number;
    statusVes: "balanced" | "shortage" | "overage";
  } {
    const breakdown = session.payment_breakdown || {};
    const openingUsd = Number(session.opening_cash_usd || 0);
    const cashSalesUsd = Number(breakdown["pos_cash_usd"] || 0);
    const expectedCashUsd = Number((openingUsd + cashSalesUsd).toFixed(2));
    const countedCashUsd = Number(session.closing_cash_usd ?? 0);
    const diffUsd = Number((countedCashUsd - expectedCashUsd).toFixed(2));
    const status = Math.abs(diffUsd) < 0.01 ? "balanced" : (diffUsd < 0 ? "shortage" : "overage");

    const openingVes = Number(session.opening_cash_ves || 0);
    const cashSalesVesExact = Number(breakdown["pos_cash_ves_amount"] || 0);
    const cashSalesVesUsd = Number(breakdown["pos_cash_ves"] || 0);
    const cashSalesVes = cashSalesVesExact > 0
      ? cashSalesVesExact
      : (cashSalesVesUsd > 0 && this.bcvRate() > 0 ? Number((cashSalesVesUsd * this.bcvRate()).toFixed(2)) : 0);
    const expectedCashVes = Number((openingVes + cashSalesVes).toFixed(2));
    const countedCashVes = Number(session.closing_cash_ves ?? 0);
    const diffVes = Number((countedCashVes - expectedCashVes).toFixed(2));
    const statusVes = Math.abs(diffVes) < 0.01 ? "balanced" : (diffVes < 0 ? "shortage" : "overage");

    return {
      cashSalesUsd,
      expectedCashUsd,
      countedCashUsd,
      diffUsd,
      status,
      cashSalesVes,
      expectedCashVes,
      countedCashVes,
      diffVes,
      statusVes,
    };
  }

  async closePosSession(session: PosSessionItem): Promise<void> {
    const labels: Record<string, string> = {
      pos_cash_usd: "Efectivo ($)",
      pos_cash_ves: "Efectivo (Bs.)",
      pos_pago_movil: "Pago Móvil",
      pos_debit_card: "Punto / Biopago",
      pos_zelle: "Zelle",
      pos_binance: "Binance Pay",
      pos_credit: "Crédito / Fiado",
    };
    const recon = this.computeSessionCashReconciliation(session);
    const breakdownEntries = Object.entries(session.payment_breakdown || {}).filter(([k]) => k !== "pos_cash_ves_amount");
    const breakdownHtml = breakdownEntries.length > 0
      ? breakdownEntries.map(([k, v]) => {
          if (k === "pos_cash_ves") {
            return `<li><strong>${labels[k] || k}:</strong> Bs. ${recon.cashSalesVes.toFixed(2)} <span class="text-muted">(${Number(v).toFixed(2)})</span></li>`;
          }
          return `<li><strong>${labels[k] || k}:</strong> ${Number(v).toFixed(2)}</li>`;
        }).join("")
      : '<li class="text-muted">Sin ventas registradas en este turno</li>';

    const { value: formValues } = await Swal.fire({
      title: `Cerrar ${session.register_label}`,
      html: `
        <div class="text-start small">
          <div class="p-2 rounded bg-light border mb-2">
            <div><strong>Operador:</strong> ${session.user_name}</div>
            <div><strong>Ventas del turno:</strong> ${session.sales_count} · <strong>Total:</strong> $${Number(session.total_sales_usd).toFixed(2)}</div>
            <div><strong>Fondo inicial:</strong> $${Number(session.opening_cash_usd).toFixed(2)} / Bs. ${Number(session.opening_cash_ves).toFixed(2)}</div>
            <div class="text-primary"><strong>Efectivo esperado al cierre:</strong> ${recon.expectedCashUsd.toFixed(2)} · Bs. ${recon.expectedCashVes.toFixed(2)} <span class="text-muted">(Inicial + Ventas en Efectivo)</span></div>
            <ul class="mb-0 mt-1 ps-3">${breakdownHtml}</ul>
          </div>
          <div class="row g-2 mb-2">
            <div class="col-6">
              <label class="form-label small fw-semibold mb-1">Efectivo contado (USD)</label>
              <input id="swal-close-usd" type="number" min="0" step="0.01" class="form-control form-control-sm" value="${recon.expectedCashUsd.toFixed(2)}">
            </div>
            <div class="col-6">
              <label class="form-label small fw-semibold mb-1">Efectivo contado (Bs.)</label>
              <input id="swal-close-ves" type="number" min="0" step="0.01" class="form-control form-control-sm" value="${recon.expectedCashVes.toFixed(2)}">
            </div>
          </div>
          <label class="form-label small fw-semibold mb-1">Observaciones de arqueo (Opcional)</label>
          <textarea id="swal-close-notes" rows="2" class="form-control form-control-sm" placeholder="Ej: Cuadre exacto sin novedades"></textarea>
        </div>
      `,
      showCancelButton: true,
      confirmButtonText: "Cerrar Caja y Guardar Arqueo",
      cancelButtonText: "Cancelar",
      confirmButtonColor: "#dc2626",
      preConfirm: () => {
        const usd = parseFloat((document.getElementById("swal-close-usd") as HTMLInputElement)?.value || "0") || 0;
        const ves = parseFloat((document.getElementById("swal-close-ves") as HTMLInputElement)?.value || "0") || 0;
        const notes = (document.getElementById("swal-close-notes") as HTMLTextAreaElement)?.value?.trim() || null;
        return { closing_cash_usd: usd, closing_cash_ves: ves, closing_notes: notes };
      }
    });

    if (!formValues) return;

    this.http.post<{ message: string }>(`/api/v1/admin/pos/sessions/${session.id}/close`, formValues, { withCredentials: true }).subscribe({
      next: (res) => {
        this.loadPosSessions();
        Swal.fire({ icon: "success", title: "Arqueo Registrado", text: res.message, timer: 2000, showConfirmButton: false });
      },
      error: (err) => {
        Swal.fire({ icon: "error", title: "Error al cerrar caja", text: err?.error?.message || "No se pudo cerrar la caja." });
      }
    });
  }

  toggleClosureHistory(): void {
    const next = !this.showClosureHistory();
    this.showClosureHistory.set(next);
    if (next) {
      this.loadClosureHistory();
    }
  }

  loadClosureHistory(): void {
    this.isLoadingHistory.set(true);
    this.http.get<{ data: PosSessionItem[] }>("/api/v1/admin/pos/sessions/history", { withCredentials: true }).subscribe({
      next: (res) => {
        this.closureHistory.set(res.data || []);
        this.isLoadingHistory.set(false);
      },
      error: () => {
        this.isLoadingHistory.set(false);
      }
    });
  }

  viewClosureDetail(session: PosSessionItem): void {
    const labels: Record<string, string> = {
      pos_cash_usd: "Efectivo ($)",
      pos_cash_ves: "Efectivo (Bs.)",
      pos_pago_movil: "Pago Móvil",
      pos_debit_card: "Punto / Biopago",
      pos_zelle: "Zelle",
      pos_binance: "Binance Pay",
      pos_credit: "Crédito / Fiado",
    };

    const recon = this.computeSessionCashReconciliation(session);
    const reconBadgeHtml = recon.status === "balanced"
      ? '<span class="badge bg-success">Cuadrado ($0.00)</span>'
      : recon.status === "shortage"
        ? `<span class="badge bg-danger">Faltante ($${recon.diffUsd.toFixed(2)})</span>`
        : `<span class="badge bg-warning text-dark">Sobrante (+$${recon.diffUsd.toFixed(2)})</span>`;
    const reconBadgeVesHtml = recon.statusVes === "balanced"
      ? '<span class="badge bg-success">Cuadrado (Bs. 0.00)</span>'
      : recon.statusVes === "shortage"
        ? `<span class="badge bg-danger">Faltante (Bs. ${recon.diffVes.toFixed(2)})</span>`
        : `<span class="badge bg-warning text-dark">Sobrante (+Bs. ${recon.diffVes.toFixed(2)})</span>`;
    const entries = Object.entries(session.payment_breakdown || {}).filter(([k]) => k !== "pos_cash_ves_amount");
    const breakdownHtml = entries.length > 0
      ? entries.map(([k, v]) => {
          if (k === "pos_cash_ves") {
            return `<li><strong>${labels[k] || k}:</strong> Bs. ${recon.cashSalesVes.toFixed(2)} <span class="text-muted">(${Number(v).toFixed(2)})</span></li>`;
          }
          return `<li><strong>${labels[k] || k}:</strong> ${Number(v).toFixed(2)}</li>`;
        }).join("")
      : '<li class="text-muted">Sin ventas registradas en este turno</li>';

    Swal.fire({
      title: `Arqueo · ${session.register_label}`,
      html: `
        <div class="text-start small">
          <div class="p-3 rounded bg-light border mb-2">
            <div><strong>Operador:</strong> ${session.user_name}</div>
            <div><strong>Apertura:</strong> ${new Date(session.opened_at).toLocaleString()}</div>
            <div><strong>Cierre:</strong> ${session.closed_at ? new Date(session.closed_at).toLocaleString() : "—"}</div>
            <hr class="my-2">
            <div><strong>Fondo Inicial:</strong> $${Number(session.opening_cash_usd).toFixed(2)} · Bs. ${Number(session.opening_cash_ves).toFixed(2)}</div>
            <div><strong>Ventas Realizadas:</strong> ${session.sales_count} · <strong>Total Facturado:</strong> $${Number(session.total_sales_usd).toFixed(2)}</div>
            <div><strong>Efectivo Esperado al Cierre:</strong> ${recon.expectedCashUsd.toFixed(2)} · Bs. ${recon.expectedCashVes.toFixed(2)}</div>
            <div><strong>Efectivo Contado al Cierre:</strong> ${Number(session.closing_cash_usd ?? 0).toFixed(2)} · Bs. ${Number(session.closing_cash_ves ?? 0).toFixed(2)}</div>
            <div class="mt-1"><strong>Resultado del Arqueo (USD):</strong> ${reconBadgeHtml}</div>
            <div class="mt-1"><strong>Resultado del Arqueo (Bs.):</strong> ${reconBadgeVesHtml}</div>
          </div>
          <div class="mb-2">
            <strong>Desglose por Método de Pago:</strong>
            <ul class="mt-1 mb-0 ps-3">${breakdownHtml}</ul>
          </div>
          ${session.closing_notes ? `<div class="p-2 rounded bg-warning-subtle border border-warning-subtle"><strong>Notas:</strong> ${session.closing_notes}</div>` : ""}
        </div>
      `,
      confirmButtonText: "Cerrar",
      confirmButtonColor: "#111827",
    });
  }
}
