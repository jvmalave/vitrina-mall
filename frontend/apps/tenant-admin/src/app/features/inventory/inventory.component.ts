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

  // Señales reactivas de estado
  readonly inventoryList = signal<InventoryVariantItem[]>([]);
  readonly isLoading = signal<boolean>(false);
  readonly isSaving = signal<boolean>(false);
  readonly searchTerm = signal<string>('');
  readonly lowStockOnly = signal<boolean>(false);
  readonly totalItems = signal<number>(0);

  // Computado: Conteo de variantes que presentan modificaciones pendientes
  readonly dirtyItemsCount = computed(() => {
    return this.inventoryList().filter((item) => item.isDirty).length;
  });

  // Computado: Detección preventiva de valores inválidos (stock < 0 o no numérico)
  readonly hasInvalidEntries = computed(() => {
    return this.inventoryList().some((item) => item.isInvalid);
  });

  ngOnInit(): void {
    this.loadInventory();
  }

  /**
   * Carga el inventario desde el endpoint del backend y gestiona el posicionamiento si viene un SKU por parámetro
   */
  loadInventory(): void {
    this.isLoading.set(true);
    this.inventoryService
      .getInventory(this.searchTerm(), this.lowStockOnly())
      .subscribe({
        next: (response) => {
          const mapped = response.data.map((item) => ({
            ...item,
            editedStock: item.stock,
            editedPrice: item.price,
            editedThreshold: item.low_stock_threshold,
            isDirty: false,
            isInvalid: false,
          }));
          this.inventoryList.set(mapped);
          this.totalItems.set(response.total);
          this.isLoading.set(false);

          // Ejecutar foco y desplazamiento hacia la fila del SKU referenciado desde el Dashboard
          this.handleHighlightedSku();
        },
        error: () => {
          this.isLoading.set(false);
          this.notifyWarning('Ocurrió un error al cargar el inventario.');
        },
      });
  }

  /**
   * Captura el query param 'highlight' y ejecuta el scroll y resaltado visual sobre la fila destino
   */
  private handleHighlightedSku(): void {
    // 1. Obtener el SKU objetivo desde la URL
    const targetSku = this.route.snapshot.queryParamMap.get('highlight');
    if (!targetSku) {
      return;
    }

    // 2. Mecanismo de sondeo activo en el DOM para esperar a que Angular renderice el *ngFor
    let attempts = 0;
    const maxAttempts = 25; // 25 intentos * 80ms = 2 segundos máximo

    const intervalId = setInterval(() => {
      attempts++;
      const rowId = `sku-row-${targetSku}`;
      const rowElement = document.getElementById(rowId);

      if (rowElement) {
        clearInterval(intervalId);

        // Scroll suave centrado en la pantalla
        rowElement.scrollIntoView({ behavior: 'smooth', block: 'center' });

        // Aplicar clase y forzar estilos en línea
        rowElement.classList.add('highlight-row-pulse');
        const cells = rowElement.querySelectorAll('td');
        cells.forEach((td) => {
          td.style.backgroundColor = '#FEF3C7';
        });

        // Retirar el resaltado tras 3.5 segundos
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

  /**
   * Manejador de edición reactiva en celda de Stock con validación preventiva (RN-E05-02.1)
   */
  onStockCellChange(item: InventoryVariantItem, event: Event): void {
    const target = event.target as HTMLInputElement;
    const value = target.value;
    const parsed = parseInt(value, 10);

    // Validación celda a celda: no permitir valores negativos o vacíos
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

    item.editedPrice = isNaN(parsed) || parsed < 0 ? 0 : parsed;
    this.evaluateRowDirtyState(item);
    this.refreshSignalState();
  }

  /**
   * Determina si la fila contiene modificaciones respecto al valor de base de datos
   */
  private evaluateRowDirtyState(item: InventoryVariantItem): void {
    const isStockModified = item.editedStock !== item.stock;
    const isPriceModified = item.editedPrice !== item.price;
    const isThresholdModified = item.editedThreshold !== item.low_stock_threshold;

    item.isDirty = isStockModified || isPriceModified || isThresholdModified;

    // Recalcular localmente la alerta de stock crítico
    if (item.editedStock !== undefined && item.editedThreshold !== undefined) {
      item.is_low_stock = item.editedStock <= item.editedThreshold;
    }
  }

  /**
   * Restaura los valores de la fila a su estado original sin recargar toda la página
   */
  resetRow(item: InventoryVariantItem): void {
    item.editedStock = item.stock;
    item.editedPrice = item.price;
    item.editedThreshold = item.low_stock_threshold;
    item.isDirty = false;
    item.isInvalid = false;
    item.is_low_stock = item.stock <= item.low_stock_threshold;
    this.refreshSignalState();
  }

  private refreshSignalState(): void {
    this.inventoryList.update((items) => [...items]);
  }

  /**
   * Despacha la actualización en lote hacia la API de Laravel
   */
  saveChanges(): void {
    if (this.hasInvalidEntries()) {
      this.notifyWarning('Corrige las existencias negativas antes de guardar.');
      return;
    }

    const dirtyItems = this.inventoryList().filter((item) => item.isDirty);
    if (dirtyItems.length === 0) return;

    const payload: BatchInventoryUpdatePayload = {
      items: dirtyItems.map((item) => ({
        variant_id: item.id,
        stock: item.editedStock ?? item.stock,
        price: item.editedPrice ?? item.price,
        low_stock_threshold: item.editedThreshold ?? item.low_stock_threshold,
      })),
    };

    this.isSaving.set(true);

    this.inventoryService.updateBatch(payload).subscribe({
      next: (response) => {
        this.isSaving.set(false);
        this.notifySuccess(response.message || 'Inventario actualizado con éxito.');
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