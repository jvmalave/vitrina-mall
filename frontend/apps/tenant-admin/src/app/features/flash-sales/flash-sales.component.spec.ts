import { ComponentFixture, TestBed } from '@angular/core/testing';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { signal } from '@angular/core';
import { FlashSalesComponent } from './flash-sales.component';
import { TenantSettingsClientService } from '../../core/services/tenant-settings-client.service';
import { FlashSaleAdminService } from '../../core/services/flash-sale-admin.service';
import { NotificationService } from '@vitrina-mall/ui-notifications';
import { of } from 'rxjs';

describe('FlashSalesComponent', () => {
  let component: FlashSalesComponent;
  let fixture: ComponentFixture<FlashSalesComponent>;

  const mockFlashService = {
    flashSales: vi.fn(() => []),
    selectorProducts: vi.fn(() => []),
    fetchSelectorProducts: vi.fn(() => of({ status: 'success', data: [] })),
    loading: vi.fn(() => false),
    fetchFlashSales: vi.fn(() => of({ status: 'success', data: [] })),
    createFlashSale: vi.fn(() => of({ status: 'success', data: [] })),
    removeFlashSale: vi.fn(() => of({ status: 'success', data: [] })),
  };

  const mockNotifier = {
    success: vi.fn(),
    error: vi.fn(),
    warning: vi.fn(),
    info: vi.fn(),
  };

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [FlashSalesComponent],
      providers: [
        { provide: TenantSettingsClientService, useValue: { settingsState: signal(null), ensureTaxRatesLoaded: vi.fn() } },
        { provide: FlashSaleAdminService, useValue: mockFlashService },
        { provide: NotificationService, useValue: mockNotifier },
      ],
    }).compileComponents();

    fixture = TestBed.createComponent(FlashSalesComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  });

  it('inicializa el formulario de ventas flash con controles requeridos', () => {
    expect(component.form.contains('product_id')).toBe(true);
    expect(component.form.contains('flash_price')).toBe(true);
    expect(component.form.contains('flash_ends_at')).toBe(true);
    expect(component.form.invalid).toBe(true);
  });

  it('solicita la carga de ofertas flash al inicializar el componente', () => {
    expect(mockFlashService.fetchFlashSales).toHaveBeenCalled();
  });
});