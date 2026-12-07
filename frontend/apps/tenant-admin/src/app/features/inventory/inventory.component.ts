import { Component, OnInit, inject, signal, computed } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute } from '@angular/router';
import { InventoryClientService } from '../../core/services/inventory-client.service';
import { NotificationService } from '../../core/services/notification.service';
import {
  InventoryVariantItem,
  BatchInventoryUpdatePayload,
} from '../../core/models/inventory.model';

@Component({
  selector: 'app-inventory',
  standalone: true,
  imports: [CommonModule, FormsModule],
  templateUrl: './inventory.component.html',
  styleUrls: ['./inventory.component.scss'],
})
export class InventoryComponent implements OnInit {
  private readonly inventoryService = inject(InventoryClientService);
  private readonly notificationService = inject(NotificationService);
  private readonly route = inject(ActivatedRoute);

  readonly inventoryList = signal<InventoryVariantItem[]>([]);
  readonly isLoading = signal<boolean>(false);
  readonly isSaving = signal<boolean>(false);
  readonly searchTerm = signal<string>('');
  readonly lowStockOnly = signal<boolean>(false);
  readonly totalItems = signal<number>(0);

  readonly dirtyItemsCount = computed(() => {
    return this.inventoryList().filter((item) => item.isDirty).length;
  });

  readonly hasInvalidEntries = computed(() => {
    return this.inventoryList().some((item) => item.isInvalid);
  });

  ngOnInit(): void {
    this.loadInventory();
  }

  loadInventory(): void {
    this.isLoading.set(true);
    this.inventoryService
      .getInventory(this.searchTerm(), this.lowStockOnly())
      .subscribe({
        next: (response) => {
          const mapped = response.data.map((item) => {
            const numericPrice = Number(item.price ?? 0);
            const numericCost = Number(item.cost_price ?? 0);
            return {
              ...item,
              price: numericPrice,
              cost_price: numericCost,
              editedStock: item.stock,
              editedPrice: numericPrice,
              editedCostPrice: numericCost,
              editedThreshold: item.low_stock_threshold,
              isDirty: false,
              isInvalid: false,
            };
          });
          this.inventoryList.set(mapped);
          this.totalItems.set(response.total);
          this.isLoading.set(false);

          this.handleHighlightedSku();
        },
        error: () => {
          this.isLoading.set(false);
          this.notifyWarning('Ocurrió un error al cargar el inventario.');
        },
      });
  }

  private handleHighlightedSku(): void {
    const targetSku = this.route.snapshot.queryParamMap.get('highlight');
    if (!targetSku) {
      return;
    }

    let attempts = 0;
    const maxAttempts = 25;

    const intervalId = setInterval(() => {
      attempts++;
      const rowId = `sku-row-${targetSku}`;
      const rowElement = document.getElementById(rowId);

      if (rowElement) {
        clearInterval(intervalId);
        rowElement.scrollIntoView({ behavior: 'smooth', block: 'center' });
        rowElement.classList.add('highlight-row-pulse');
        const cells = rowElement.querySelectorAll('td');
        cells.forEach((td) => {
          td.style.backgroundColor = '#FEF3C7';
        });

        setTimeout(() => {
          rowElement.classList.remove('highlight-row-pulse');
          cells.forEach((td) => {
            td.style.backgroundColor = '';
          });
        }, 3500);
      } else if (attempts >= maxAttempts) {
        clearInterval(intervalId);
      }
    }, 80);
  }

  onSearchChange(term: string): void {
    this.searchTerm.set(term);
    this.loadInventory();
  }

  toggleLowStockOnly(): void {
    this.lowStockOnly.update((prev) => !prev);
    this.loadInventory();
  }

  onStockCellChange(item: InventoryVariantItem, event: Event): void {
    const target = event.target as HTMLInputElement;
    const parsed = parseInt(target.value, 10);

    if (isNaN(parsed) || parsed < 0) {
      item.isInvalid = true;
      item.editedStock = isNaN(parsed) ? 0 : parsed;
    } else {
      item.isInvalid = false;
      item.editedStock = parsed;
    }

    this.evaluateRowDirtyState(item);
    this.refreshSignalState();
  }

  onThresholdCellChange(item: InventoryVariantItem, event: Event): void {
    const target = event.target as HTMLInputElement;
    const parsed = parseInt(target.value, 10);

    item.editedThreshold = isNaN(parsed) || parsed < 0 ? 0 : parsed;
    this.evaluateRowDirtyState(item);
    this.refreshSignalState();
  }

  onPriceCellChange(item: InventoryVariantItem, event: Event): void {
    const target = event.target as HTMLInputElement;
    const parsed = parseFloat(target.value);

    if (isNaN(parsed) || parsed < 0) {
      item.isInvalid = true;
      item.editedPrice = isNaN(parsed) ? 0 : parsed;
    } else {
      item.isInvalid = false;
      item.editedPrice = parsed;
    }

    this.evaluateRowDirtyState(item);
    this.refreshSignalState();
  }

  onCostPriceCellChange(item: InventoryVariantItem, event: Event): void {
    const target = event.target as HTMLInputElement;
    const parsed = parseFloat(target.value);

    if (isNaN(parsed) || parsed < 0) {
      item.isInvalid = true;
      item.editedCostPrice = isNaN(parsed) ? 0 : parsed;
    } else {
      item.isInvalid = false;
      item.editedCostPrice = parsed;
    }

    this.evaluateRowDirtyState(item);
    this.refreshSignalState();
  }

  getRowProfitMargin(item: InventoryVariantItem): number {
    const price = Number(item.editedPrice ?? item.price ?? 0);
    const cost = Number(item.editedCostPrice ?? item.cost_price ?? 0);
    if (price <= 0) {
      return 0;
    }
    return ((price - cost) / price) * 100;
  }

  private evaluateRowDirtyState(item: InventoryVariantItem): void {
    const originalCost = Number(item.cost_price ?? 0);
    const currentEditedCost = Number(item.editedCostPrice ?? originalCost);

    const isStockModified = item.editedStock !== item.stock;
    const isPriceModified = item.editedPrice !== item.price;
    const isCostModified = Math.abs(currentEditedCost - originalCost) > 0.0001;
    const isThresholdModified = item.editedThreshold !== item.low_stock_threshold;

    item.isDirty = isStockModified || isPriceModified || isCostModified || isThresholdModified;

    if (item.editedStock !== undefined && item.editedThreshold !== undefined) {
      item.is_low_stock = item.editedStock <= item.editedThreshold;
    }
  }

  resetRow(item: InventoryVariantItem): void {
    const originalCost = Number(item.cost_price ?? 0);
    item.editedStock = item.stock;
    item.editedPrice = item.price;
    item.editedCostPrice = originalCost;
    item.editedThreshold = item.low_stock_threshold;
    item.isDirty = false;
    item.isInvalid = false;
    item.is_low_stock = item.stock <= item.low_stock_threshold;
    this.refreshSignalState();
  }

  private refreshSignalState(): void {
    this.inventoryList.update((items) => [...items]);
  }

  saveChanges(): void {
    if (this.hasInvalidEntries()) {
      this.notifyWarning('Corrige los valores negativos o inválidos antes de guardar.');
      return;
    }

    const dirtyItems = this.inventoryList().filter((item) => item.isDirty);
    if (dirtyItems.length === 0) return;

    const payload: BatchInventoryUpdatePayload = {
      items: dirtyItems.map((item) => ({
        variant_id: item.id,
        stock: item.editedStock ?? item.stock,
        price: item.editedPrice ?? item.price,
        cost_price: item.editedCostPrice ?? Number(item.cost_price ?? 0),
        low_stock_threshold: item.editedThreshold ?? item.low_stock_threshold,
      })),
    };

    this.isSaving.set(true);

    this.inventoryService.updateBatch(payload).subscribe({
      next: (response) => {
        this.isSaving.set(false);
        this.notifySuccess(response.message || 'Inventario y costos actualizados con éxito.');
        this.loadInventory();
      },
      error: () => {
        this.isSaving.set(false);
        this.notifyWarning('Ocurrió un error al persistir los cambios en lote.');
      },
    });
  }

  trackByVariantId(index: number, item: InventoryVariantItem): number {
    return item.id;
  }

  private notifySuccess(message: string): void {
    const notify = this.notificationService as any;
    if (typeof notify.showSuccess === 'function') {
      notify.showSuccess(message);
    } else if (typeof notify.success === 'function') {
      notify.success('Operación Exitosa', message);
    }
  }

  private notifyWarning(message: string): void {
    const notify = this.notificationService as any;
    if (typeof notify.showWarning === 'function') {
      notify.showWarning(message);
    } else if (typeof notify.warning === 'function') {
      notify.warning('Atención', message);
    }
  }
}
