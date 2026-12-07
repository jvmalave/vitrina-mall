import { Component, OnInit, computed, inject, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { HttpClient } from '@angular/common/http';
import Swal from 'sweetalert2';
import { InventoryClientService } from '../../core/services/inventory-client.service';
import { InventoryVariantItem } from '../../core/models/inventory.model';
import { TenantDashboardClientService } from '../../core/services/tenant-dashboard-client.service';

export interface PosTicketLine {
  variant: InventoryVariantItem;
  quantity: number;
}

export type PosPaymentMethod = 'pos_cash_usd' | 'pos_cash_ves' | 'pos_pago_movil' | 'pos_debit_card';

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
  private readonly http = inject(HttpClient);

  readonly catalogVariants = signal<InventoryVariantItem[]>([]);
  readonly searchTerm = signal<string>('');
  readonly flashOnly = signal<boolean>(false);
  readonly isLoadingCatalog = signal<boolean>(true);
  readonly isSubmitting = signal<boolean>(false);

  // Tasa BCV vigente
  readonly bcvRate = signal<number>(0);

  // Ticket de venta rápida
  readonly ticketLines = signal<PosTicketLine[]>([]);
  readonly paymentMethod = signal<PosPaymentMethod>('pos_cash_usd');
  readonly paymentReference = signal<string>('');
  readonly discountAmount = signal<number>(0);
  readonly applyTax = signal<boolean>(false);
  readonly cashReceived = signal<number | null>(null);

  // Datos opcionales del cliente
  readonly customerName = signal<string>('');
  readonly customerPhone = signal<string>('');
  readonly customerEmail = signal<string>('');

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

  readonly taxUsd = computed<number>(() => {
    if (!this.applyTax()) {
      return 0;
    }
    const base = Math.max(0, this.subtotalUsd() - this.effectiveDiscountUsd());
    return Number((base * 0.16).toFixed(2));
  });

  readonly totalUsd = computed<number>(() => {
    const raw = Math.max(0, this.subtotalUsd() - this.effectiveDiscountUsd() + this.taxUsd());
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
    this.loadCatalog();
    this.loadBcvRate();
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
    this.discountAmount.set(0);
    this.paymentReference.set('');
    this.cashReceived.set(null);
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
          html: `Orden <strong>${data.order_number}</strong> liquidada por <strong>$${Number(data.grand_total).toFixed(2)} USD</strong> (Bs. ${data.grand_total_ves}).<br><small>El inventario y las métricas del Dashboard se han actualizado.</small>`,
          confirmButtonColor: '#4BB543'
        });
        this.clearTicket();
        this.loadCatalog();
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
}
