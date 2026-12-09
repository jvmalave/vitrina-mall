import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { of, throwError } from 'rxjs';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { DashboardComponent } from './dashboard.component';
import { TenantDashboardClientService } from '../../core/services/tenant-dashboard-client.service';
import { DashboardSummary } from '../../core/models/dashboard.model';

describe('DashboardComponent (US-E05-03)', () => {
  let component: DashboardComponent;
  let fixture: ComponentFixture<DashboardComponent>;
  let dashboardServiceMock: { getSummary: ReturnType<typeof vi.fn> };

  const mockActiveSummary: DashboardSummary = {
    total_sales: '1250.5000',
    total_sales_ves: '1171669.00',
    total_cost: '700.0000',
    net_profit: '550.5000',
    profit_margin_pct: '44.02',
    paid_orders_count: 4,
    pending_orders: 1,
    average_ticket: '312.6250',
    inventory_cost_value: '2500.0000',
    inventory_retail_value: '4200.0000',
    exchange_rate: {
      currency_pair: 'USD/VES',
      rate_ves: '936.9604',
      operation_date: '2026-12-08',
      value_date: '2026-12-08',
      source: 'BCV_OFFICIAL'
    },
    category_breakdown: [],
    low_stock_alerts: [
      {
        variant_id: 101,
        sku: 'ZAPATO-D-AZUL-42',
        product_name: 'Zapato Deportivo Azul',
        current_stock: 2,
        low_stock_threshold: 5,
        is_depleted: false
      },
      {
        variant_id: 102,
        sku: 'ZAPATO-D-ROJO-40',
        product_name: 'Zapato Deportivo Rojo',
        current_stock: 0,
        low_stock_threshold: 4,
        is_depleted: true
      }
    ],
    has_transactions: true
  };

  const mockEmptySummary: DashboardSummary = {
    total_sales: '0.0000',
    total_sales_ves: '0.00',
    total_cost: '0.0000',
    net_profit: '0.0000',
    profit_margin_pct: '0.00',
    paid_orders_count: 0,
    pending_orders: 0,
    average_ticket: '0.0000',
    inventory_cost_value: '0.0000',
    inventory_retail_value: '0.0000',
    exchange_rate: {
      currency_pair: 'USD/VES',
      rate_ves: '936.9604',
      operation_date: '2026-12-08',
      value_date: '2026-12-08',
      source: 'BCV_OFFICIAL'
    },
    category_breakdown: [],
    low_stock_alerts: [],
    has_transactions: false
  };

  beforeEach(async () => {
    dashboardServiceMock = {
      getSummary: vi.fn().mockReturnValue(of(mockActiveSummary))
    };

    await TestBed.configureTestingModule({
      imports: [DashboardComponent],
      providers: [
        provideRouter([]),
        { provide: TenantDashboardClientService, useValue: dashboardServiceMock }
      ]
    }).compileComponents();
  });

  it('debe crear el componente e inicializar con datos cargados', () => {
    fixture = TestBed.createComponent(DashboardComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();

    expect(component).toBeTruthy();
    expect(component.isLoading()).toBe(false);
  });

  it('debe renderizar métricas cuantitativas y modal de alertas críticas al cargar', () => {
    dashboardServiceMock.getSummary.mockReturnValue(of(mockActiveSummary));
    fixture = TestBed.createComponent(DashboardComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();

    expect(component.isLoading()).toBe(false);
    expect(component.summarySignal()).toEqual(mockActiveSummary);
    expect(component.criticalStockAlerts().length).toBe(2);
    expect(component.isEmptyState()).toBe(false);

    // Abrir modal bajo demanda de alertas críticas
    component.showStockAlertsModal.set(true);
    fixture.detectChanges();

    const compiled = fixture.nativeElement as HTMLElement;
    expect(compiled.textContent).toContain('Dashboard Operativo');
    expect(compiled.textContent).toContain('ZAPATO-D-AZUL-42');
    expect(compiled.textContent).toContain('Crítico (≤ 5)');
    expect(compiled.textContent).toContain('Agotado');
  });

  it('debe renderizar el Empty State cuando la tienda no registra actividad', () => {
    dashboardServiceMock.getSummary.mockReturnValue(of(mockEmptySummary));
    fixture = TestBed.createComponent(DashboardComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();

    expect(component.isLoading()).toBe(false);
    expect(component.isEmptyState()).toBe(true);

    const compiled = fixture.nativeElement as HTMLElement;
    expect(compiled.textContent).toContain('Aún no registras movimientos comerciales en tu tienda');
    expect(compiled.querySelector('.empty-state-card')).toBeTruthy();
  });

  it('debe manejar error de comunicación y permitir reintentar', () => {
    dashboardServiceMock.getSummary.mockReturnValue(throwError(() => new Error('Error de red')));
    fixture = TestBed.createComponent(DashboardComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();

    expect(component.isLoading()).toBe(false);
    expect(component.errorMessage()).toBe('No fue posible sincronizar las métricas operativas del comercio.');

    const compiled = fixture.nativeElement as HTMLElement;
    expect(compiled.querySelector('.alert-banner')).toBeTruthy();

    dashboardServiceMock.getSummary.mockReturnValue(of(mockActiveSummary));
    component.loadSummary();
    fixture.detectChanges();

    expect(component.isLoading()).toBe(false);
    expect(component.errorMessage()).toBeNull();
    expect(component.summarySignal()).toEqual(mockActiveSummary);
  });
});
