import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { describe, it, expect, beforeEach, afterEach } from 'vitest';
import { CategoryAttributeService } from './category-attribute.service';
import { Category, Attribute, ApiResponse } from '../models/catalog.model';

describe('CategoryAttributeService', () => {
  let service: CategoryAttributeService;
  let httpMock: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        CategoryAttributeService,
        provideHttpClient(),
        provideHttpClientTesting(),
      ],
    });

    service = TestBed.inject(CategoryAttributeService);
    httpMock = TestBed.inject(HttpTestingController);
  });

  afterEach(() => {
    httpMock.verify();
  });

  it('debe instanciarse correctamente con signals inicializados vacíos', () => {
    expect(service).toBeTruthy();
    expect(service.categoriesSignal()).toEqual([]);
    expect(service.attributesSignal()).toEqual([]);
    expect(service.loadingSignal()).toBe(false);
  });

  it('debe cargar categorías y actualizar categoriesSignal reactivamente', () => {
    const mockCategories: Category[] = [
      {
        id: 1,
        name: 'Calzado Deportivo',
        slug: 'calzado-deportivo',
        description: 'Zapatos de alto rendimiento',
        parent_id: null,
        is_active: true,
      },
    ];

    const mockResponse: ApiResponse<Category[]> = {
      message: 'Categorías listadas con éxito',
      data: mockCategories,
    };

    service.loadCategories().subscribe((response) => {
      expect(response.data.length).toBe(1);
      expect(response.data[0].slug).toBe('calzado-deportivo');
    });

    const req = httpMock.expectOne('/api/v1/categories');
    expect(req.request.method).toBe('GET');
    req.flush(mockResponse);

    expect(service.categoriesSignal()).toEqual(mockCategories);
    expect(service.loadingSignal()).toBe(false);
  });

  it('debe registrar una categoría y agregarla al signal reactivo', () => {
    const newCategoryPayload = {
      name: 'Sneakers',
      description: 'Zapatos urbanos',
      parent_id: 1,
      is_active: true,
    };

    const createdCategory: Category = {
      id: 2,
      name: 'Sneakers',
      slug: 'sneakers',
      description: 'Zapatos urbanos',
      parent_id: 1,
      is_active: true,
    };

    const mockResponse: ApiResponse<Category> = {
      message: 'Categoría creada',
      data: createdCategory,
    };

    service.createCategory(newCategoryPayload).subscribe((response) => {
      expect(response.data.id).toBe(2);
    });

    const req = httpMock.expectOne('/api/v1/categories');
    expect(req.request.method).toBe('POST');
    expect(req.request.body).toEqual(newCategoryPayload);
    req.flush(mockResponse);

    expect(service.categoriesSignal()).toContainEqual(createdCategory);
  });

  it('debe cargar atributos y actualizar attributesSignal reactivamente', () => {
    const mockAttributes: Attribute[] = [
      {
        id: 1,
        name: 'Talla',
        values: [
          { id: 10, attribute_id: 1, value: '41' },
          { id: 11, attribute_id: 1, value: '42' },
        ],
      },
    ];

    const mockResponse: ApiResponse<Attribute[]> = {
      data: mockAttributes,
    };

    service.loadAttributes().subscribe((response) => {
      expect(response.data.length).toBe(1);
    });

    const req = httpMock.expectOne('/api/v1/attributes');
    expect(req.request.method).toBe('GET');
    req.flush(mockResponse);

    expect(service.attributesSignal()).toEqual(mockAttributes);
  });

  it('debe eliminar un atributo y removerlo del signal reactivo', () => {
    const initialAttribute: Attribute = {
      id: 5,
      name: 'Material',
      values: [{ id: 20, attribute_id: 5, value: 'Cuero' }],
    };

    service.attributesSignal.set([initialAttribute]);

    service.deleteAttribute(5).subscribe();

    const req = httpMock.expectOne('/api/v1/attributes/5');
    expect(req.request.method).toBe('DELETE');
    req.flush(null);

    expect(service.attributesSignal()).toEqual([]);
  });
});