import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router'; // <-- Importar provideRouter
import { of } from 'rxjs';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { InventoryComponent } from './inventory.component';
import { InventoryClientService } from '../../core/services/inventory-client.service';
import { NotificationService } from '../../core/services/notification.service';

describe('InventoryComponent (US-E05-02 - Gestión Reactiva de Inventario en Lote)', () => {
  let component: InventoryComponent;
  let fixture: ComponentFixture<InventoryComponent>;
  let inventoryServiceMock: any;
  let notificationServiceMock: any;

  const mockInventoryResponse = {
    data: [
      {
        id: 1,
        sku: 'ZAPATO-D-ROJO-40',
        product_name: 'Zapato Deportivo Runner Pro',
        price: '145.0000',
        cost_price: '65.0000',
        stock: 4,
        low_stock_threshold: 5,
        is_active: true,
        is_low_stock: true,
      },
      {
        id: 2,
        sku: 'ZAPATO-D-AZUL-42',
        product_name: 'Zapato Deportivo Runner Pro',
        price: '145.0000',
        cost_price: '65.0000',
        stock: 2,
        low_stock_threshold: 5,
        is_active: true,
        is_low_stock: true,
      },
    ],
    total: 2,
  };

  beforeEach(async () => {
    inventoryServiceMock = {
      getInventory: vi.fn().mockReturnValue(of(mockInventoryResponse)),
      updateBatch: vi.fn().mockReturnValue(of({ success: true, message: 'Inventario actualizado con éxito.' })),
    };

    notificationServiceMock = {
      showSuccess: vi.fn(),
      showWarning: vi.fn(),
      success: vi.fn(),
      warning: vi.fn(),
    };

    await TestBed.configureTestingModule({
      imports: [InventoryComponent],
      providers: [
        provideRouter([]), // <-- Provee ActivatedRoute y Router al inyector
        { provide: InventoryClientService, useValue: inventoryServiceMock },
        { provide: NotificationService, useValue: notificationServiceMock },
      ],
    }).compileComponents();

    fixture = TestBed.createComponent(InventoryComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  });

  it('debe inicializar el componente y cargar reactivamente la matriz de inventario', () => {
    expect(component).toBeTruthy();
    expect(component.inventoryList().length).toBe(2);
    expect(component.isLoading()).toBe(false);
  });

  it('debe marcar una fila como dirty cuando se modifica el stock físico', () => {
    const item = component.inventoryList()[0];
    const event = { target: { value: '15' } } as unknown as Event;

    component.onStockCellChange(item, event);

    expect(item.isDirty).toBe(true);
    expect(item.editedStock).toBe(15);
    expect(component.dirtyItemsCount()).toBe(1);
  });

  it('debe marcar invalid y deshabilitar guardado ante stock negativo bajo la regla RN-E05-02.1', () => {
    const item = component.inventoryList()[0];
    const event = { target: { value: '-3' } } as unknown as Event;

    component.onStockCellChange(item, event);

    expect(item.isInvalid).toBe(true);
    expect(component.hasInvalidEntries()).toBe(true);
  });

  it('debe restaurar los valores originales de la fila al pulsar resetRow', () => {
    const item = component.inventoryList()[0];
    item.editedStock = 99;
    item.isDirty = true;

    component.resetRow(item);

    expect(item.editedStock).toBe(item.stock);
    expect(item.isDirty).toBe(false);
  });

  it('debe enviar únicamente los items dirty al ejecutar saveChanges()', () => {
    const item = component.inventoryList()[1];
    item.editedStock = 10;
    item.isDirty = true;

    component.saveChanges();

    expect(inventoryServiceMock.updateBatch).toHaveBeenCalledWith({
      items: [
        {
          variant_id: item.id,
          stock: 10,
          price: item.price,
          cost_price: 65,
          low_stock_threshold: item.low_stock_threshold,
        },
      ],
    });
  });

  it('debe evaluar dinámicamente is_low_stock considerando el umbral configurado por variante', () => {
    const item = component.inventoryList()[0];
    item.low_stock_threshold = 8;
    item.editedThreshold = 8;

    const event = { target: { value: '7' } } as unknown as Event;
    component.onStockCellChange(item, event);

    expect(item.is_low_stock).toBe(true);
  });
});