import { ComponentFixture, TestBed } from '@angular/core/testing';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { HttpClient } from '@angular/common/http';
import { signal } from '@angular/core';
import { of } from 'rxjs';
import { PosComponent } from './pos.component';
import { InventoryClientService } from '../../core/services/inventory-client.service';
import { TenantDashboardClientService } from '../../core/services/tenant-dashboard-client.service';
import { TenantSettingsClientService } from '../../core/services/tenant-settings-client.service';
import { InventoryVariantItem } from '../../core/models/inventory.model';

describe('PosComponent (Gherkin: Agrupación POS, Barra Flotante y Drawer de Cobro)', () => {
  let component: PosComponent;
  let fixture: ComponentFixture<PosComponent>;

  const mockVariants: InventoryVariantItem[] = [
    {
      id: 101,
      product_id: 'prod-1',
      product_name: 'Zapato Deportivo Runner Pro',
      category_name: 'Calzado Deportivo',
      sku: 'ZAP-PRO-NEG-40',
      stock: 7,
      low_stock_threshold: 2,
      price: 145,
      effective_price: 145,
      cost_price: 90,
      combination: 'Negro / 40',
      is_low_stock: false,
    },
    {
      id: 102,
      product_id: 'prod-1',
      product_name: 'Zapato Deportivo Runner Pro',
      category_name: 'Calzado Deportivo',
      sku: 'ZAP-PRO-NEG-41',
      stock: 4,
      low_stock_threshold: 2,
      price: 145,
      effective_price: 145,
      cost_price: 90,
      combination: 'Negro / 41',
      is_low_stock: false,
    },
    {
      id: 201,
      product_id: 'prod-2',
      product_name: 'Medias Deportivas Pack',
      category_name: 'Accesorios',
      sku: 'MED-PACK-01',
      stock: 15,
      low_stock_threshold: 3,
      price: 10,
      effective_price: 10,
      cost_price: 5,
      combination: 'Única',
      is_low_stock: false,
    },
  ];

  const mockInventoryService = {
    getInventory: vi.fn(() => of({ success: true, data: mockVariants, total: mockVariants.length })),
  };

  const mockDashboardService = {
    getOverview: vi.fn(() => of({ status: 'success', data: { bcv_rate: 936.96 } })),
    getSummary: vi.fn(() => of({ status: 'success', data: { bcv_rate: 936.96 } })),
  };

  const mockSettingsService = {
    settingsState: signal(null),
    getSettings: vi.fn(() => of({ status: 'success', data: {} })),
    ensureTaxRatesLoaded: vi.fn(),
  };

  const mockHttp = {
    get: vi.fn(() =>
      of({
        status: 'success',
        data: {
          policy: { mode: 'multi_session', max_open_sessions: 2, plan_name: 'Plan Crecimiento', plan_level: 2 },
          can_view_history: true,
          can_operate_pos: true,
          my_session: { id: 'sess-1', register_label: 'Caja Principal', status: 'open', sales_count: 0, total_sales_usd: 0 },
          open_sessions: [],
          recent_closed: [],
        },
      })
    ),
    post: vi.fn(() => of({ status: 'success', data: {} })),
  };

  beforeEach(async () => {
    vi.clearAllMocks();
    await TestBed.configureTestingModule({
      imports: [PosComponent],
      providers: [
        { provide: InventoryClientService, useValue: mockInventoryService },
        { provide: TenantDashboardClientService, useValue: mockDashboardService },
        { provide: TenantSettingsClientService, useValue: mockSettingsService },
        { provide: HttpClient, useValue: mockHttp },
      ],
    }).compileComponents();

    fixture = TestBed.createComponent(PosComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  });

  it('agrupa variantes por producto maestro y extrae categorías disponibles', () => {
    const groups = component.groupedProducts();
    expect(groups.length).toBe(2);

    const runner = groups.find((g) => g.product_id === 'prod-1');
    expect(runner?.variants.length).toBe(2);
    expect(runner?.total_stock).toBe(11);
    expect(component.availableCategories()).toEqual(['Accesorios', 'Calzado Deportivo']);
  });

  it('abre modal táctil para producto multivariante y agrega directo para producto simple', () => {
    const groups = component.groupedProducts();
    const multi = groups.find((g) => g.product_id === 'prod-1')!;
    const simple = groups.find((g) => g.product_id === 'prod-2')!;

    component.handleProductTileClick(multi);
    expect(component.activeVariantModalProduct()?.product_id).toBe('prod-1');
    expect(component.totalTicketUnits()).toBe(0);

    component.closeVariantModal();
    component.handleProductTileClick(simple);
    expect(component.activeVariantModalProduct()).toBeNull();
    expect(component.totalTicketUnits()).toBe(1);
  });

  it('agrega variante directa por SKU exacto al presionar Enter y abre el drawer de cobro', () => {
    component.onSearchTermChange('ZAP-PRO-NEG-40');
    component.onSearchEnter();

    expect(component.totalTicketUnits()).toBe(1);
    expect(component.searchTerm()).toBe('');

    component.openCheckoutModal();
    expect(component.isCheckoutModalOpen()).toBe(true);
  });
});
