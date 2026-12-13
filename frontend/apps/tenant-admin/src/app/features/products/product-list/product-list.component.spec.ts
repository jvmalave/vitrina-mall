import { ComponentFixture, TestBed } from '@angular/core/testing';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { Router } from '@angular/router';
import { of } from 'rxjs';
import { ProductListComponent } from './product-list.component';
import { ProductService } from '../../../core/services/product.service';
import { NotificationService } from '../../../core/services/notification.service';

describe('ProductListComponent (Gherkin: Cuota de Catálogo)', () => {
  let component: ProductListComponent;
  let fixture: ComponentFixture<ProductListComponent>;

  const mockProductService = {
    getProducts: vi.fn(),
    deleteProduct: vi.fn(() => of({ success: true })),
  };

  const mockNotificationService = {
    success: vi.fn(),
    error: vi.fn(),
    warning: vi.fn(),
    info: vi.fn(),
  };

  const mockRouter = {
    navigate: vi.fn(),
  };

  beforeEach(async () => {
    vi.clearAllMocks();
    mockProductService.getProducts.mockReturnValue(
      of({
        success: true,
        data: [],
        meta: {
          current_page: 1,
          last_page: 1,
          per_page: 10,
          total: 40,
          policy: {
            plan_level: 1,
            plan_name: 'Plan Emprendedor',
            current_products: 40,
            max_products: 40,
            usage_percent: 100,
            can_create: false,
            is_warning: false,
            is_reached: true,
          },
        },
      })
    );

    await TestBed.configureTestingModule({
      imports: [ProductListComponent],
      providers: [
        { provide: ProductService, useValue: mockProductService },
        { provide: NotificationService, useValue: mockNotificationService },
        { provide: Router, useValue: mockRouter },
      ],
    }).compileComponents();

    fixture = TestBed.createComponent(ProductListComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  });

  it('captura meta.policy y renderiza la insignia de límite alcanzado', () => {
    const pol = component.catalogPolicy();
    expect(pol).not.toBeNull();
    expect(pol?.plan_name).toBe('Plan Emprendedor');
    expect(pol?.current_products).toBe(40);
    expect(pol?.max_products).toBe(40);
    expect(pol?.is_reached).toBe(true);

    const text = (fixture.nativeElement as HTMLElement).textContent || '';
    expect(text).toContain('Plan Emprendedor · Productos: 40 / 40 (100%)');
  });

  it('bloquea preventivamente navigateToCreate() cuando can_create es false', () => {
    component.navigateToCreate();

    expect(mockNotificationService.warning).toHaveBeenCalledWith(
      'Límite de catálogo alcanzado',
      expect.stringContaining('40 productos')
    );
    expect(mockRouter.navigate).not.toHaveBeenCalled();
  });
});
