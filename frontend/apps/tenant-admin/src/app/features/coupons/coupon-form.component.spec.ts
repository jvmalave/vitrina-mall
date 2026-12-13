import { ComponentFixture, TestBed } from '@angular/core/testing';
import { ReactiveFormsModule } from '@angular/forms';
import { HttpClientTestingModule, HttpTestingController } from '@angular/common/http/testing';
import { of } from 'rxjs';
import { vi, describe, beforeEach, afterEach, it, expect } from 'vitest';
import { signal } from '@angular/core';
import { CouponFormComponent } from './coupon-form.component';
import { TenantSettingsClientService } from '../../core/services/tenant-settings-client.service';
import { CouponAdminService } from '../../core/services/coupon-admin.service';
import { NotificationService } from '@vitrina-mall/ui-notifications';
import { CouponApiResponse } from '../../core/models/coupon.model';

describe('CouponFormComponent (US-E07-01 / US-E07-01.B)', () => {
  let component: CouponFormComponent;
  let fixture: ComponentFixture<CouponFormComponent>;
  let httpMock: HttpTestingController;

  const mockCouponAdminService = {
    coupons: vi.fn(() => []),
    isLoading: vi.fn(() => false),
    loading: vi.fn(() => false),
    createCoupon: vi.fn(),
    fetchCoupons: vi.fn(() => of({ status: 'success', data: [] })),
  };

  const mockNotificationService = {
    success: vi.fn(),
    error: vi.fn(),
    warning: vi.fn(),
    toast: vi.fn(),
    confirm: vi.fn(),
  };

  beforeEach(async () => {
    vi.clearAllMocks();

    await TestBed.configureTestingModule({
      imports: [CouponFormComponent, ReactiveFormsModule, HttpClientTestingModule],
      providers: [
        { provide: TenantSettingsClientService, useValue: { settingsState: signal(null), ensureTaxRatesLoaded: vi.fn() } },
        { provide: CouponAdminService, useValue: mockCouponAdminService },
        { provide: NotificationService, useValue: mockNotificationService },
      ],
    }).compileComponents();

    httpMock = TestBed.inject(HttpTestingController);
    fixture = TestBed.createComponent(CouponFormComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();

    // Atender peticiones de catálogo iniciales generadas en loadCatalogDependencies()
    const reqCat = httpMock.expectOne('/api/v1/categories');
    expect(reqCat.request.method).toBe('GET');
    reqCat.flush({ data: [{ id: 1, name: 'Calzado Deportivo' }] });

    const reqProd = httpMock.expectOne('/api/v1/products?per_page=100');
    expect(reqProd.request.method).toBe('GET');
    reqProd.flush({ data: [{ id: 'prod-uuid-1', name: 'Runner Pro', base_price: 100 }] });
  });

  afterEach(() => {
    httpMock.verify();
  });

  it('debe inicializar el formulario con valores y validadores por defecto incluyendo segmentación (US-E07-01.B)', () => {
    expect(component.couponForm).toBeDefined();
    expect(component.couponForm.get('type')?.value).toBe('percentage');
    expect(component.couponForm.get('scope')?.value).toBe('ALL');
    expect(component.couponForm.get('exclude_flash_items')?.value).toBe(true);
    expect(component.couponForm.get('value')?.value).toBe(10);
    expect(component.couponForm.valid).toBe(false); // code es requerido
  });

  it('debe ajustar dinámicamente las restricciones al conmutar entre percentage y fixed_amount', () => {
    const valueControl = component.couponForm.get('value');

    // Porcentaje: 1 a 100
    component.couponForm.patchValue({ type: 'percentage', value: 150 });
    expect(valueControl?.valid).toBe(false);

    component.couponForm.patchValue({ type: 'percentage', value: 50 });
    expect(valueControl?.valid).toBe(true);

    // Monto fijo: >= 0.01
    component.couponForm.patchValue({ type: 'fixed_amount', value: 150 });
    expect(valueControl?.valid).toBe(true);

    component.couponForm.patchValue({ type: 'fixed_amount', value: 0 });
    expect(valueControl?.valid).toBe(false);
  });

  it('debe exigir category_ids cuando scope es CATEGORIES y product_ids cuando scope es PRODUCTS (US-E07-01.B)', () => {
    const catControl = component.couponForm.get('category_ids');
    const prodControl = component.couponForm.get('product_ids');

    // Conmutar a CATEGORIES
    component.couponForm.patchValue({ scope: 'CATEGORIES', category_ids: [] });
    expect(catControl?.valid).toBe(false);

    component.couponForm.patchValue({ category_ids: [1] });
    expect(catControl?.valid).toBe(true);

    // Conmutar a PRODUCTS
    component.couponForm.patchValue({ scope: 'PRODUCTS', product_ids: [] });
    expect(prodControl?.valid).toBe(false);

    component.couponForm.patchValue({ product_ids: ['prod-uuid-1'] });
    expect(prodControl?.valid).toBe(true);

    // Retornar a ALL
    component.couponForm.patchValue({ scope: 'ALL' });
    expect(catControl?.valid).toBe(true);
    expect(prodControl?.valid).toBe(true);
  });

  it('debe emitir alerta y bloquear guardado si el formulario es inválido', () => {
    component.couponForm.patchValue({ code: '' });
    component.onSubmit();

    expect(mockNotificationService.error).toHaveBeenCalledWith(
      'Formulario incompleto',
      expect.stringContaining('campos requeridos')
    );
    expect(mockCouponAdminService.createCoupon).not.toHaveBeenCalled();
  });

  it('debe rechazar fechas de expiración pasadas en cliente según RN-E07-01.2', () => {
    const pastDate = new Date();
    pastDate.setDate(pastDate.getDate() - 1);

    component.couponForm.patchValue({
      code: 'PROMO10',
      type: 'percentage',
      value: 10,
      scope: 'ALL',
      expires_at: pastDate.toISOString().slice(0, 16),
    });

    component.onSubmit();

    expect(mockNotificationService.error).toHaveBeenCalledWith(
      'Fecha inválida',
      expect.stringContaining('estrictamente posterior')
    );
    expect(mockCouponAdminService.createCoupon).not.toHaveBeenCalled();
  });

  it('debe registrar el cupón exitosamente normalizando código, enviando scope y emitiendo notificación (US-E07-01.B)', () => {
    const futureDate = new Date();
    futureDate.setDate(futureDate.getDate() + 10);

    const mockResponse: CouponApiResponse = {
      message: 'Cupón creado con éxito',
      data: {
        id: 1,
        code: 'CATPROMO15',
        type: 'percentage',
        scope: 'CATEGORIES',
        exclude_flash_items: true,
        value: 15,
        min_purchase_amount: 0,
        usage_limit_global: null,
        usage_limit_per_user: 1,
        times_used: 0,
        status: 'active',
        starts_at: null,
        expires_at: futureDate.toISOString(),
        created_at: new Date().toISOString(),
        updated_at: new Date().toISOString(),
      },
    };

    mockCouponAdminService.createCoupon.mockReturnValue(of(mockResponse));

    component.couponForm.patchValue({
      code: '  catpromo15  ',
      type: 'percentage',
      scope: 'CATEGORIES',
      exclude_flash_items: true,
      category_ids: [1],
      value: 15,
      expires_at: futureDate.toISOString().slice(0, 16),
    });

    component.onSubmit();

    expect(mockCouponAdminService.createCoupon).toHaveBeenCalledWith(
      expect.objectContaining({
        code: 'CATPROMO15',
        type: 'percentage',
        scope: 'CATEGORIES',
        exclude_flash_items: true,
        category_ids: [1],
        value: 15,
      })
    );
    expect(mockNotificationService.success).toHaveBeenCalledWith(
      '¡Cupón Creado!',
      expect.stringContaining('CATPROMO15')
    );
  });
});