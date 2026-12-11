import { ComponentFixture, TestBed } from '@angular/core/testing';
import { of } from 'rxjs';
import { vi } from 'vitest';
import { PurchasingComponent } from './purchasing.component';
import { PurchasingClientService } from '../../core/services/purchasing-client.service';
import { InventoryClientService } from '../../core/services/inventory-client.service';
import { TenantSettingsClientService } from '../../core/services/tenant-settings-client.service';
import { NotificationService } from '../../core/services/notification.service';

describe('PurchasingComponent', () => {
  let fixture: ComponentFixture<PurchasingComponent>;
  let component: PurchasingComponent;

  const purchasingMock = {
    getOverview: vi.fn().mockReturnValue(
      of({
        status: 'success',
        data: {
          active_suppliers: 2,
          open_orders: 1,
          monthly_purchases_usd: '450.00',
          monthly_input_vat_usd: '72.00',
          accounts_payable_balance_usd: '120.00',
        },
      })
    ),
    getSuppliers: vi.fn().mockReturnValue(of({ status: 'success', data: [] })),
    getOrders: vi.fn().mockReturnValue(of({ status: 'success', data: [] })),
    getLedger: vi.fn().mockReturnValue(of({ status: 'success', data: [] })),
    createSupplier: vi.fn(),
    updateSupplier: vi.fn(),
    createOrder: vi.fn(),
    receiveOrder: vi.fn(),
    recordPayment: vi.fn(),
    notifyOrderEmail: vi.fn(),
  };

  const inventoryMock = {
    getInventory: vi.fn().mockReturnValue(of({ status: 'success', data: [] })),
  };

  const settingsMock = {
    ensureTaxRatesLoaded: vi.fn(),
    availableTaxRates: vi.fn().mockReturnValue([
      { code: 'GENERAL', name: 'Alícuota General', rate: '16.00', is_default: true, is_active: true },
    ]),
  };

  const notifyMock = {
    success: vi.fn().mockResolvedValue({ isConfirmed: true }),
    error: vi.fn().mockResolvedValue({ isConfirmed: true }),
    warning: vi.fn().mockResolvedValue({ isConfirmed: true }),
    confirm: vi.fn().mockResolvedValue({ isConfirmed: false }),
    toast: vi.fn(),
  };

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [PurchasingComponent],
      providers: [
        { provide: PurchasingClientService, useValue: purchasingMock },
        { provide: InventoryClientService, useValue: inventoryMock },
        { provide: TenantSettingsClientService, useValue: settingsMock },
        { provide: NotificationService, useValue: notifyMock },
      ],
    }).compileComponents();

    fixture = TestBed.createComponent(PurchasingComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  });

  it('debe cargar las métricas ejecutivas de compras y cuentas por pagar al iniciar', () => {
    expect(component.overview().monthly_purchases_usd).toBe('450.00');
    expect(component.overview().accounts_payable_balance_usd).toBe('120.00');
    expect(purchasingMock.getSuppliers).toHaveBeenCalled();
    expect(purchasingMock.getOrders).toHaveBeenCalled();
  });

  it('debe calcular dinámicamente subtotal, IVA crédito fiscal y total al armar una orden de compra', () => {
    component.orderForm.items = [
      { variant_id: 1, quantity_ordered: 5, unit_cost: 20, tax_rate: 16 },
    ];
    expect(component.getOrderTotals().subtotal).toBe(100);
    expect(component.getOrderTotals().tax).toBe(16);
    expect(component.getOrderTotals().total).toBe(116);
  });
});
