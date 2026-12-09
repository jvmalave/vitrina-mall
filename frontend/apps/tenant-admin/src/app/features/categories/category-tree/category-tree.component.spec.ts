import { TestBed, ComponentFixture } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { describe, it, expect, beforeEach, vi } from 'vitest';
import { of } from 'rxjs';
import { CategoryTreeComponent } from './category-tree.component';
import { CategoryAttributeService } from '../../../core/services/category-attribute.service';
import { NotificationService } from '../../../core/services/notification.service';
import { Category, ApiResponse } from '../../../core/models/catalog.model';

describe('CategoryTreeComponent', () => {
  let component: CategoryTreeComponent;
  let fixture: ComponentFixture<CategoryTreeComponent>;
  let categoryService: CategoryAttributeService;
  let notificationService: NotificationService;

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [CategoryTreeComponent],
      providers: [
        CategoryAttributeService,
        NotificationService,
        provideHttpClient(),
        provideHttpClientTesting(),
      ],
    }).compileComponents();

    fixture = TestBed.createComponent(CategoryTreeComponent);
    component = fixture.componentInstance;
    categoryService = TestBed.inject(CategoryAttributeService);
    notificationService = TestBed.inject(NotificationService);
  });

  it('debe instanciarse correctamente con formulario inválido por defecto', () => {
    expect(component).toBeTruthy();
    expect(component.categoryForm.valid).toBe(false);
    expect(component.isModalOpen()).toBe(false);
  });

  it('debe cargar las categorías al inicializar el componente', () => {
    const mockCategories: Category[] = [
      {
        id: 1,
        name: 'Ropa Masculina',
        slug: 'ropa-masculina',
        description: null,
        parent_id: null,
        is_active: true,
      },
    ];

    const mockResponse: ApiResponse<Category[]> = {
      data: mockCategories,
    };

    vi.spyOn(categoryService, 'loadCategories').mockReturnValue(of(mockResponse));

    component.ngOnInit();

    expect(categoryService.loadCategories).toHaveBeenCalled();
  });

  it('debe generar el slug reactivamente a partir del nombre ingresado', () => {
    component.categoryForm.patchValue({ name: 'Zapatos Cómodos & Urbanos' });
    component.onNameChange();

    expect(component.slugPreview()).toBe('zapatos-comodos-urbanos');
  });

  it('debe abrir el modal para categoría raíz con parent_id nulo', () => {
    component.openCreateModal();

    expect(component.isModalOpen()).toBe(true);
    expect(component.modalParentId()).toBeNull();
    expect(component.categoryForm.get('parent_id')?.value).toBeNull();
  });

  it('debe abrir el modal para subcategoría asignando el parent_id correspondiente', () => {
    const parentCategory: Category = {
      id: 5,
      name: 'Calzado',
      slug: 'calzado',
      description: null,
      parent_id: null,
      is_active: true,
    };

    component.openAddSubcategory(parentCategory);

    expect(component.isModalOpen()).toBe(true);
    expect(component.modalParentId()).toBe(5);
    expect(component.categoryForm.get('parent_id')?.value).toBe(5);
  });

  it('debe enviar la petición de creación al completar el formulario válido', () => {
    vi.spyOn(notificationService, 'success').mockResolvedValue({} as any);

    const createdCategory: Category = {
      id: 10,
      name: 'Pantalones',
      slug: 'pantalones',
      description: 'Prendas de vestir',
      parent_id: null,
      is_active: true,
    };

    const mockResponse: ApiResponse<Category> = {
      data: createdCategory,
    };

    const createSpy = vi.spyOn(categoryService, 'createCategory').mockReturnValue(of(mockResponse));
    const loadSpy = vi.spyOn(categoryService, 'loadCategories').mockReturnValue(of({ data: [createdCategory] }));

    component.categoryForm.patchValue({
      name: 'Pantalones',
      description: 'Prendas de vestir',
      parent_id: null,
      is_active: true,
    });

    component.onSubmit();

    expect(createSpy).toHaveBeenCalledWith({
      name: 'Pantalones',
      description: 'Prendas de vestir',
      parent_id: null,
      tax_rate: null,
      is_active: true,
    });
    expect(component.isModalOpen()).toBe(false);
    expect(loadSpy).toHaveBeenCalled();
  });
});