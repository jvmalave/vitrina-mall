import { Component, OnInit, computed, inject, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import {
  PurchasingClientService,
  PurchasingOverview,
  PurchaseOrderRecord,
  SupplierItem,
  SupplierLedgerEntry,
} from '../../core/services/purchasing-client.service';
import { InventoryClientService } from '../../core/services/inventory-client.service';
import { InventoryVariantItem } from '../../core/models/inventory.model';
import { TenantSettingsClientService } from '../../core/services/tenant-settings-client.service';
import { NotificationService } from '../../core/services/notification.service';

interface DraftOrderLine {
  variant_id: number;
  quantity_ordered: number;
  unit_cost: number;
  tax_rate: number;
}

@Component({
  selector: 'app-purchasing',
  standalone: true,
  imports: [CommonModule, FormsModule],
  templateUrl: './purchasing.component.html',
  styleUrls: ['./purchasing.component.scss'],
})
export class PurchasingComponent implements OnInit {
  private readonly purchasingService = inject(PurchasingClientService);
  private readonly inventoryService = inject(InventoryClientService);
  private readonly notify = inject(NotificationService);
  readonly settingsClient = inject(TenantSettingsClientService);

  readonly activeTab = signal<'orders' | 'suppliers' | 'ledger'>('orders');
  readonly purchasingPolicy = computed(() => this.overview().policy ?? null);
  readonly isPurchasingEnabled = computed(() => this.purchasingPolicy()?.enabled !== false);
  readonly canUseLedger = computed(() => this.purchasingPolicy()?.can_use_ledger !== false);
  readonly canNotifyEmail = computed(() => this.purchasingPolicy()?.can_notify_email !== false);
  readonly isLoading = signal<boolean>(false);
  readonly isSubmitting = signal<boolean>(false);

  readonly overview = signal<PurchasingOverview>({
    active_suppliers: 0,
    open_orders: 0,
    monthly_purchases_usd: '0.00',
    monthly_input_vat_usd: '0.00',
    accounts_payable_balance_usd: '0.00',
  });

  readonly suppliers = signal<SupplierItem[]>([]);
  readonly supplierSearchTerm = signal<string>('');
  readonly supplierTermsFilter = signal<'all' | 'cash' | 'credit'>('all');

  readonly filteredSuppliers = computed(() => {
    const term = this.supplierSearchTerm().trim().toLowerCase();
    const terms = this.supplierTermsFilter();
    return this.suppliers().filter((s) => {
      if (terms !== 'all' && s.payment_terms !== terms) return false;
      if (!term) return true;
      return [s.business_name, s.tax_id, s.contact_name, s.phone, s.email]
        .some((v) => String(v ?? '').toLowerCase().includes(term));
    });
  });
  readonly orders = signal<PurchaseOrderRecord[]>([]);

  // Filtros y paginación de Órdenes de Compra
  readonly orderSearchTerm = signal<string>('');
  readonly orderPeriod = signal<'all' | 'today' | 'week' | 'month' | 'custom'>('all');
  readonly orderDateFrom = signal<string>('');
  readonly orderDateTo = signal<string>('');
  readonly orderPage = signal<number>(1);
  readonly orderPageSize = 10;

  readonly filteredOrders = computed(() => {
    const term = this.orderSearchTerm().trim().toLowerCase();
    const period = this.orderPeriod();
    const fromStr = this.orderDateFrom();
    const toStr = this.orderDateTo();
    const now = new Date();
    const startOfToday = new Date(now.getFullYear(), now.getMonth(), now.getDate());
    const startOfWeek = new Date(startOfToday);
    startOfWeek.setDate(startOfToday.getDate() - ((startOfToday.getDay() + 6) % 7));
    const startOfMonth = new Date(now.getFullYear(), now.getMonth(), 1);

    return this.orders().filter((po) => {
      if (period !== 'all') {
        const rawDate = po.ordered_at || (po as unknown as { created_at?: string }).created_at;
        if (!rawDate) return false;
        const d = new Date(rawDate);
        if (Number.isNaN(d.getTime())) return false;
        if (period === 'today' && d < startOfToday) return false;
        if (period === 'week' && d < startOfWeek) return false;
        if (period === 'month' && d < startOfMonth) return false;
        if (period === 'custom') {
          if (fromStr && d < new Date(fromStr + 'T00:00:00')) return false;
          if (toStr && d > new Date(toStr + 'T23:59:59')) return false;
        }
      }
      if (!term) return true;
      return [po.order_number, po.supplier_name, po.supplier_tax_id, po.supplier_invoice_number, po.status]
        .some((v) => String(v ?? '').toLowerCase().includes(term));
    });
  });

  readonly orderTotalPages = computed(() => Math.max(1, Math.ceil(this.filteredOrders().length / this.orderPageSize)));

  readonly paginatedOrders = computed(() => {
    const page = Math.min(this.orderPage(), this.orderTotalPages());
    const start = (page - 1) * this.orderPageSize;
    return this.filteredOrders().slice(start, start + this.orderPageSize);
  });
  readonly ledger = signal<SupplierLedgerEntry[]>([]);
  readonly variants = signal<InventoryVariantItem[]>([]);

  // Detalles seleccionados para inspección
  readonly selectedOrderDetail = signal<PurchaseOrderRecord | null>(null);
  readonly selectedLedgerDetail = signal<SupplierLedgerEntry | null>(null);

  // Formulario de Proveedor
  readonly showSupplierForm = signal<boolean>(false);
  readonly editingSupplierId = signal<number | null>(null);
  supplierForm = {
    tax_id: '',
    business_name: '',
    contact_name: '',
    email: '',
    phone: '',
    address: '',
    payment_terms: 'cash' as 'cash' | 'credit',
    credit_days: 0,
    is_active: true,
  };

  // Formulario de Nueva Orden de Compra (factura se registra al recepcionar)
  readonly showOrderForm = signal<boolean>(false);
  orderForm = {
    supplier_id: 0,
    notes: '',
    items: [] as DraftOrderLine[],
  };

  // Panel de Recepción de Orden de Compra
  readonly receivingOrder = signal<PurchaseOrderRecord | null>(null);
  receiveInvoiceNumber = '';
  receiveControlNumber = '';
  receiveInvoiceDate = '';
  receiveSubtotalVes: number | null = null;
  receiveTaxAmountVes: number | null = null;
  receivePaymentMethod = 'pago_movil';
  receivePaymentReference = '';
  receiveQuantities: Record<number, number> = {};

  // Formulario rápido de abono a proveedor
  paymentForm = {
    supplier_id: 0,
    amount: 0,
    payment_method: 'pago_movil',
    reference_number: '',
    notes: '',
  };

  getOrderTotals(): { subtotal: number; tax: number; total: number } {
    let sub = 0;
    let tax = 0;
    for (const line of this.orderForm.items) {
      const lineSub = (Number(line.quantity_ordered) || 0) * (Number(line.unit_cost) || 0);
      const lineTax = lineSub * ((Number(line.tax_rate) || 0) / 100);
      sub += lineSub;
      tax += lineTax;
    }
    return {
      subtotal: sub,
      tax,
      total: sub + tax,
    };
  }

  getOrderPayments(orderId: number): SupplierLedgerEntry[] {
    return this.ledger().filter((e) => e.purchase_order_id === orderId);
  }

  ngOnInit(): void {
    this.settingsClient?.ensureTaxRatesLoaded?.();
    this.loadAll();
  }

  loadAll(): void {
    this.isLoading.set(true);
    this.purchasingService.getOverview().subscribe({
      next: (res) => this.overview.set(res.data),
    });
    this.purchasingService.getSuppliers().subscribe({
      next: (res) => this.suppliers.set(res.data),
    });
    this.purchasingService.getOrders('all').subscribe({
      next: (res) => {
        this.orders.set(res.data);
        this.isLoading.set(false);
      },
      error: () => this.isLoading.set(false),
    });
    this.purchasingService.getLedger().subscribe({
      next: (res) => this.ledger.set(res.data),
    });
    this.inventoryService.getInventory('', false).subscribe({
      next: (res) => this.variants.set(res.data || []),
    });
  }

  setOrderPeriod(period: 'all' | 'today' | 'week' | 'month' | 'custom'): void {
    this.orderPeriod.set(period);
    this.orderPage.set(1);
  }

  onOrderSearchChange(value: string): void {
    this.orderSearchTerm.set(value);
    this.orderPage.set(1);
  }

  setOrderPage(page: number): void {
    const target = Math.max(1, Math.min(page, this.orderTotalPages()));
    this.orderPage.set(target);
  }

  private scrollToPanel(elementId: string): void {
    if (typeof document === 'undefined') return;
    setTimeout(() => {
      const el = document.getElementById(elementId);
      if (el && typeof el.scrollIntoView === 'function') {
        el.scrollIntoView({ behavior: 'smooth', block: 'start' });
      }
    }, 60);
  }

  // --- PROVEEDORES ---
  openCreateSupplier(): void {
    this.activeTab.set('suppliers');
    this.editingSupplierId.set(null);
    this.supplierForm = {
      tax_id: '',
      business_name: '',
      contact_name: '',
      email: '',
      phone: '',
      address: '',
      payment_terms: 'cash',
      credit_days: 0,
      is_active: true,
    };
    this.showSupplierForm.set(true);
    this.scrollToPanel('po-supplier-form-panel');
  }

  openEditSupplier(s: SupplierItem): void {
    this.editingSupplierId.set(s.id);
    this.supplierForm = {
      tax_id: s.tax_id,
      business_name: s.business_name,
      contact_name: s.contact_name || '',
      email: s.email || '',
      phone: s.phone || '',
      address: s.address || '',
      payment_terms: s.payment_terms,
      credit_days: s.credit_days,
      is_active: s.is_active,
    };
    this.showSupplierForm.set(true);
    this.scrollToPanel('po-supplier-form-panel');
  }

  saveSupplier(): void {
    if (!this.supplierForm.tax_id.trim() || !this.supplierForm.business_name.trim()) {
      this.notify.warning('Campos requeridos', 'Debe indicar el RIF/Cédula y la Razón Social del proveedor.');
      return;
    }

    this.isSubmitting.set(true);
    const editId = this.editingSupplierId();
    const req$ = editId
      ? this.purchasingService.updateSupplier(editId, this.supplierForm)
      : this.purchasingService.createSupplier(this.supplierForm);

    req$.subscribe({
      next: (res) => {
        this.isSubmitting.set(false);
        this.showSupplierForm.set(false);
        this.notify.success('Guardado', res.message);
        this.loadAll();
      },
      error: (err) => {
        this.isSubmitting.set(false);
        this.notify.error('Error', err?.error?.message || 'No se pudo guardar el proveedor.');
      },
    });
  }

  // --- ÓRDENES DE COMPRA ---
  openNewOrderForm(): void {
    this.activeTab.set('orders');
    this.selectedOrderDetail.set(null);
    const activeSuppliers = this.suppliers().filter((s) => s.is_active);
    const firstVariant = this.variants()[0];
    const defaultRate = Number(
      this.settingsClient?.availableTaxRates?.().find((t) => t.is_default)?.rate ??
        this.settingsClient?.availableTaxRates?.()[0]?.rate ??
        16
    );
    this.orderForm = {
      supplier_id: activeSuppliers[0]?.id || 0,
      notes: '',
      items: firstVariant
        ? [
            {
              variant_id: firstVariant.id,
              quantity_ordered: 1,
              unit_cost: Number(firstVariant.cost_price) || 0,
              tax_rate: defaultRate,
            },
          ]
        : [],
    };
    this.showOrderForm.set(true);
    this.scrollToPanel('po-new-order-panel');
  }

  addOrderLine(): void {
    const firstVariant = this.variants()[0];
    const defaultRate = Number(
      this.settingsClient?.availableTaxRates?.().find((t) => t.is_default)?.rate ??
        this.settingsClient?.availableTaxRates?.()[0]?.rate ??
        16
    );
    this.orderForm.items.push({
      variant_id: firstVariant?.id || 0,
      quantity_ordered: 1,
      unit_cost: Number(firstVariant?.cost_price) || 0,
      tax_rate: defaultRate,
    });
  }

  removeOrderLine(index: number): void {
    this.orderForm.items.splice(index, 1);
  }

  onVariantSelected(line: DraftOrderLine): void {
    const found = this.variants().find((v) => v.id === Number(line.variant_id));
    if (found) {
      line.unit_cost = Number(found.cost_price) || 0;
    }
  }

  submitOrder(): void {
    if (!this.orderForm.supplier_id || this.orderForm.items.length === 0) {
      this.notify.warning('Orden incompleta', 'Seleccione un proveedor y al menos un producto.');
      return;
    }

    this.isSubmitting.set(true);
    this.purchasingService
      .createOrder({
        supplier_id: Number(this.orderForm.supplier_id),
        notes: this.orderForm.notes || null,
        issue_immediately: true,
        items: this.orderForm.items.map((i) => ({
          variant_id: Number(i.variant_id),
          quantity_ordered: Number(i.quantity_ordered),
          unit_cost: Number(i.unit_cost),
          tax_rate: Number(i.tax_rate),
        })),
      })
      .subscribe({
        next: (res) => {
          this.isSubmitting.set(false);
          this.showOrderForm.set(false);
          this.loadAll();
          this.promptSupplierNotification(res.data);
        },
        error: (err) => {
          this.isSubmitting.set(false);
          this.notify.error('Error', err?.error?.message || 'No se pudo emitir la orden de compra.');
        },
      });
  }

  promptSupplierNotification(order: PurchaseOrderRecord): void {
    const hasEmail = !!order.supplier_email;
    const htmlMessage = `
      <p class="mb-2">¿Desea notificar esta orden de compra al proveedor <strong>${order.supplier_name}</strong> ahora?</p>
      <p class="small text-muted mb-0">Si ya realizó la compra y solo la está registrando en el sistema, presione <strong>Cancelar</strong>.</p>
    `;

    this.notify
      .confirm(
        `Orden ${order.order_number} Emitida`,
        '',
        hasEmail ? '📲 Enviar por WhatsApp y Correo' : '📲 Enviar por WhatsApp',
        false,
        htmlMessage
      )
      .then((result) => {
        if (result.isConfirmed) {
          this.openWhatsAppOrder(order);
          if (hasEmail) {
            this.sendOrderEmail(order, true);
          }
        } else {
          this.notify.toast(`Orden ${order.order_number} registrada en el sistema`, 'success');
        }
      });
  }

  openWhatsAppOrder(order: PurchaseOrderRecord): void {
    const lines = order.items
      .map((i) => `• ${i.product_name} (${i.sku}): ${i.quantity_ordered} uds x $${Number(i.unit_cost).toFixed(2)}`)
      .join('\n');
    const text =
      `Hola *${order.supplier_name}*, emitimos la Orden de Compra *${order.order_number}*:\n\n` +
      `${lines}\n\n` +
      `Subtotal: $${Number(order.subtotal).toFixed(2)}\n` +
      `IVA: $${Number(order.tax_amount).toFixed(2)}\n` +
      `*Total: $${Number(order.total_amount).toFixed(2)} USD*` +
      (order.notes ? `\nObs: ${order.notes}` : '');

    const rawPhone = (order.supplier_phone || '').replace(/\D/g, '');
    const waPhone = rawPhone.startsWith('0') ? '58' + rawPhone.substring(1) : rawPhone;
    const url = waPhone
      ? `https://wa.me/${waPhone}?text=${encodeURIComponent(text)}`
      : `https://wa.me/?text=${encodeURIComponent(text)}`;
    window.open(url, '_blank', 'noopener');
  }

  sendOrderEmail(order: PurchaseOrderRecord, silent = false): void {
    this.purchasingService.notifyOrderEmail(order.id).subscribe({
      next: (res) => {
        if (silent) {
          this.notify.toast(res.message, 'success');
        } else {
          this.notify.success('Correo Enviado', res.message);
        }
      },
      error: (err) => {
        const msg = err?.error?.message || 'No se pudo enviar el correo al proveedor.';
        if (silent) {
          this.notify.toast(msg, 'warning');
        } else {
          this.notify.warning('Aviso', msg);
        }
      },
    });
  }

  // --- DETALLE DE ORDEN Y DETALLE DE PAGO ---
  viewOrderDetail(order: PurchaseOrderRecord): void {
    this.receivingOrder.set(null);
    this.showOrderForm.set(false);
    this.selectedOrderDetail.set(order);
    this.scrollToPanel('po-detail-panel');
  }

  viewLedgerDetail(entry: SupplierLedgerEntry): void {
    this.selectedLedgerDetail.set(entry);
    this.scrollToPanel('po-ledger-detail-panel');
  }

  // --- RECEPCIÓN DE MERCANCÍA ---
  openReceiveModal(order: PurchaseOrderRecord): void {
    this.selectedOrderDetail.set(null);
    this.receivingOrder.set(order);
    this.scrollToPanel('po-receive-panel');
    this.receiveInvoiceNumber = order.supplier_invoice_number || '';
    this.receiveControlNumber = (order as unknown as { supplier_control_number?: string }).supplier_control_number || '';
    this.receiveInvoiceDate = (order as unknown as { invoice_date?: string }).invoice_date || new Date().toISOString().slice(0, 10);
    this.receiveSubtotalVes = null;
    this.receiveTaxAmountVes = null;
    this.receivePaymentMethod = 'pago_movil';
    this.receivePaymentReference = '';
    this.receiveQuantities = {};
    for (const item of order.items) {
      this.receiveQuantities[item.id] = Math.max(0, item.quantity_ordered - item.quantity_received);
    }
  }

  confirmReceive(): void {
    const order = this.receivingOrder();
    if (!order) return;

    const itemsPayload = order.items.map((item) => ({
      item_id: item.id,
      quantity_received: Number(this.receiveQuantities[item.id] || 0),
    }));

    this.isSubmitting.set(true);
    this.purchasingService
      .receiveOrder(order.id, {
        supplier_invoice_number: this.receiveInvoiceNumber || null,
        supplier_control_number: this.receiveControlNumber || null,
        invoice_date: this.receiveInvoiceDate || null,
        subtotal_ves: this.receiveSubtotalVes !== null && this.receiveSubtotalVes !== undefined && String(this.receiveSubtotalVes) !== '' ? Number(this.receiveSubtotalVes) : null,
        tax_amount_ves: this.receiveTaxAmountVes !== null && this.receiveTaxAmountVes !== undefined && String(this.receiveTaxAmountVes) !== '' ? Number(this.receiveTaxAmountVes) : null,
        payment_method: this.receivePaymentMethod,
        payment_reference: this.receivePaymentReference || null,
        items: itemsPayload,
      })
      .subscribe({
        next: (res) => {
          this.isSubmitting.set(false);
          this.receivingOrder.set(null);
          this.notify.success('Recepción Exitosa', res.message);
          this.loadAll();
        },
        error: (err) => {
          this.isSubmitting.set(false);
          this.notify.error('Error en Recepción', err?.error?.message || 'No se pudo procesar la recepción.');
        },
      });
  }

  // --- ABONO CUENTAS POR PAGAR ---
  submitSupplierPayment(): void {
    if (!this.paymentForm.supplier_id || Number(this.paymentForm.amount) <= 0) {
      this.notify.warning('Datos inválidos', 'Seleccione un proveedor e indique un monto mayor a cero.');
      return;
    }

    this.isSubmitting.set(true);
    this.purchasingService
      .recordPayment(Number(this.paymentForm.supplier_id), {
        amount: Number(this.paymentForm.amount),
        payment_method: this.paymentForm.payment_method,
        reference_number: this.paymentForm.reference_number || null,
        notes: this.paymentForm.notes || null,
      })
      .subscribe({
        next: (res) => {
          this.isSubmitting.set(false);
          this.paymentForm.amount = 0;
          this.paymentForm.reference_number = '';
          this.paymentForm.notes = '';
          this.notify.success('Abono Registrado', res.message);
          this.loadAll();
        },
        error: (err) => {
          this.isSubmitting.set(false);
          this.notify.error('Error', err?.error?.message || 'No se pudo registrar el pago.');
        },
      });
  }
}
