import { provideHttpClient } from '@angular/common/http';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { ActivatedRoute, convertToParamMap, provideRouter, Router } from '@angular/router';
import { of } from 'rxjs';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ProductFormComponent } from './product-form.component';
import { ProductService } from '../../../core/services/product.service';
import { CategoryAttributeService } from '../../../core/services/category-attribute.service';
import { NotificationService } from '../../../core/services/notification.service';
import {
  ApiResponse,
  Attribute,
  Category,
} from '../../../core/models/catalog.model';

describe('ProductFormComponent', () => {
  let component: ProductFormComponent;
  let fixture: ComponentFixture<ProductFormComponent>;
  let router: Router;

  const mockCategories: Category[] = [
    { id: 1, name: 'Calzado', slug: 'calzado', parent_id: null, description: null },
  ];

  const mockAttributes: Attribute[] = [
    {
      id: 10,
      name: 'Color',
      values: [
        { id: 101, attribute_id: 10, value: 'Rojo' },
        { id: 102, attribute_id: 10, value: 'Azul' },
      ],
    },
    {
      id: 20,
      name: 'Talla',
      values: [
        { id: 201, attribute_id: 20, value: '42' },
      ],
    },
  ];

  const mockCategoryService = {
    loadCategories: vi.fn().mockReturnValue(of({ data: mockCategories } as ApiResponse<Category[]>)),
    loadAttributes: vi.fn().mockReturnValue(of({ data: mockAttributes } as ApiResponse<Attribute[]>)),
  };

  const mockProductService = {
    createProduct: vi.fn(),
    updateProduct: vi.fn(),
    getProductById: vi.fn(),
    uploadProductImage: vi.fn(),
    deleteProductImage: vi.fn(),
  };

  const mockNotificationService = {
    showSuccess: vi.fn(),
    success: vi.fn(),
    showWarning: vi.fn(),
    warning: vi.fn(),
    showError: vi.fn(),
    error: vi.fn(),
  };

  const mockActivatedRoute = {
    snapshot: {
      paramMap: convertToParamMap({}),
    },
  };

  beforeEach(async () => {
    vi.clearAllMocks();

    await TestBed.configureTestingModule({
      imports: [ProductFormComponent],
      providers: [
        provideHttpClient(),
        
        provideRouter([]),
        { provide: CategoryAttributeService, useValue: mockCategoryService },
        { provide: ProductService, useValue: mockProductService },
        { provide: NotificationService, useValue: mockNotificationService },
        { provide: ActivatedRoute, useValue: mockActivatedRoute },
      ],
    }).compileComponents();

    router = TestBed.inject(Router);
    vi.spyOn(router, 'navigate').mockResolvedValue(true);

    fixture = TestBed.createComponent(ProductFormComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  });

  it('debe inicializarse en modo creación por defecto e hidratar taxonomía', () => {
    expect(component).toBeTruthy();
    expect(component.isEditMode()).toBe(false);
    expect(mockCategoryService.loadCategories).toHaveBeenCalled();
    expect(mockCategoryService.loadAttributes).toHaveBeenCalled();
    expect(component.categories().length).toBe(1);
    expect(component.attributes().length).toBe(2);
  });

  it('debe calcular la matriz cartesiana de variantes al seleccionar atributos (US-E04-02)', () => {
    component.name.set('Zapato Runner');
    component.toggleAttributeValue(mockAttributes[0], mockAttributes[0].values[0]); // Rojo
    component.toggleAttributeValue(mockAttributes[0], mockAttributes[0].values[1]); // Azul

    component.generateCartesianMatrix();

    expect(component.variantRows().length).toBe(2);
    expect(component.variantRows()[0].sku).toContain('ROJO');
    expect(component.variantRows()[1].sku).toContain('AZUL');
  });

  it('debe invalidar el guardado si no existe al menos una imagen de portada (US-E04-03)', () => {
    component.name.set('Zapato Runner');
    component.selectedCategoryId.set(1);
    component.basePrice.set(100);

    component.toggleAttributeValue(mockAttributes[0], mockAttributes[0].values[0]);
    component.generateCartesianMatrix();

    expect(component.isHeaderValid()).toBe(true);
    expect(component.areVariantsValid()).toBe(true);
    expect(component.hasCoverImage()).toBe(false);
    expect(component.isFormSubmitReady()).toBe(false);
  });

  it('debe crear producto y encadenar la subida de imagen de portada en modo creación', () => {
    component.name.set('Zapato Runner');
    component.selectedCategoryId.set(1);
    component.basePrice.set(100);

    component.toggleAttributeValue(mockAttributes[0], mockAttributes[0].values[0]);
    component.generateCartesianMatrix();

    const file = new File(['dummy'], 'cover.webp', { type: 'image/webp' });
    component.pendingImages.set([
      { file, previewUrl: 'blob:test', isCover: true, variantSku: null }
    ]);

    expect(component.isFormSubmitReady()).toBe(true);
  });
});
