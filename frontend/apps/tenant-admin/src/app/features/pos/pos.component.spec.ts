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
    getAdminSettings: vi.fn(() => of({ status: 'success', data: { financial: { prices_include_tax: true } } })),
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

  it('calcula el efectivo esperado al cierre y detecta faltante o caja cuadrada', () => {
    const baseSession: any = {
      opening_cash_usd: 50,
      opening_cash_ves: 3000,
      closing_cash_usd: 50,
      closing_cash_ves: 3000,
      payment_breakdown: { pos_cash_usd: 5 },
    };

    const shortage = component.computeSessionCashReconciliation(baseSession);
    expect(shortage.expectedCashUsd).toBe(55);
    expect(shortage.diffUsd).toBe(-5);
    expect(shortage.status).toBe('shortage');

    const balanced = component.computeSessionCashReconciliation({ ...baseSession, closing_cash_usd: 55 });
    expect(balanced.expectedCashUsd).toBe(55);
    expect(balanced.diffUsd).toBe(0);
    expect(balanced.status).toBe('balanced');
  });

  it('concilia efectivo esperado en Bs. sumando fondo inicial y ventas cobradas en Efectivo (Bs.)', () => {
    const vesSession: any = {
      opening_cash_usd: 48,
      opening_cash_ves: 2000,
      closing_cash_usd: 48,
      closing_cash_ves: 6684.8,
      payment_breakdown: { pos_cash_ves: 5, pos_cash_ves_amount: 4684.8 },
    };

    const recon = component.computeSessionCashReconciliation(vesSession);
    expect(recon.expectedCashUsd).toBe(48);
    expect(recon.status).toBe('balanced');
    expect(recon.cashSalesVes).toBe(4684.8);
    expect(recon.expectedCashVes).toBe(6684.8);
    expect(recon.diffVes).toBe(0);
    expect(recon.statusVes).toBe('balanced');
  });

  it('permite dividir un pago de $20 en 3 medios ($10 Efectivo $, $5 Pago Móvil y $5 Efectivo Bs.)', () => {
    component.bcvRate.set(936.96);
    // Agregar 2 unidades de $10 = $20 total
    const simple = component.groupedProducts().find((g) => g.product_id === 'prod-2')!.variants[0];
    component.addVariantToTicket(simple);
    component.addVariantToTicket(simple);

    component.selectMixedMethod();
    component.updateSplitLineUsd(0, 10); // $10 Efectivo ($)
    component.updateSplitLineUsd(1, 5);  // $5 Pago Móvil
    component.addSplitPaymentLine();     // $5 Efectivo (Bs.) automático por restante

    expect(component.splitPayments().length).toBe(3);
    expect(component.splitPaidUsd()).toBe(20);
    expect(component.splitRemainingUsd()).toBe(0);
    expect(component.isSplitPaymentReady()).toBe(true);
    expect(component.splitPayments()[2].method).toBe('pos_cash_ves');
    expect(component.splitPayments()[2].amount_ves).toBe(4684.8);
  });
});
