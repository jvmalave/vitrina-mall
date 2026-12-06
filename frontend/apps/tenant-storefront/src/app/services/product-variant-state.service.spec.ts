import { TestBed } from '@angular/core/testing';
import { describe, it, expect, beforeEach } from 'vitest';
import { ProductVariantStateService } from './product-variant-state.service';
import { ProductAggregate } from '../models/product-aggregate.model';

describe('ProductVariantStateService (US-E06-02 / RN-E06-02.1 & RN-E06-02.2)', () => {
  let service: ProductVariantStateService;

  const mockProduct: ProductAggregate = {
    id: 'prod-uuid-001',
    name: 'Zapatilla Urbana Clásica',
    slug: 'zapatilla-urbana-clasica',
    description: 'Calzado ergonómico de alta durabilidad.',
    basePrice: 60.0,
    categoryName: 'Calzado',
    attributes: [
      { id: 1, name: 'Color', options: ['Negro', 'Blanco', 'Azul'] },
      { id: 2, name: 'Talla', options: ['39', '40', '41'] },
    ],
    variants: [
      {
        id: 101,
        productId: 'prod-uuid-001',
        sku: 'ZAP-NEG-39',
        price: 65.0,
        stock: 5,
        attributeValues: { Color: 'Negro', Talla: '39' },
      },
      {
        id: 102,
        productId: 'prod-uuid-001',
        sku: 'ZAP-NEG-40',
        price: (null as unknown as number), // Variante que hereda basePrice
        stock: 2,
        attributeValues: { Color: 'Negro', Talla: '40' },
      },
      {
        id: 103,
        productId: 'prod-uuid-001',
        sku: 'ZAP-BLA-41',
        price: 70.0,
        stock: 0, // Variante agotada (RN-E06-02.2)
        attributeValues: { Color: 'Blanco', Talla: '41' },
      },
    ],
    images: [
      {
        id: 201,
        productId: 'prod-uuid-001',
        variantId: null,
        url: 'assets/img/default.webp',
        thumbnailUrl: 'assets/img/default_thumb.webp',
        isDefault: true,
        sortOrder: 1,
      },
      {
        id: 202,
        productId: 'prod-uuid-001',
        variantId: 101,
        url: 'assets/img/negro.webp',
        thumbnailUrl: 'assets/img/negro_thumb.webp',
        isDefault: false,
        sortOrder: 2,
      },
    ],
  };

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [ProductVariantStateService],
    });

    service = TestBed.inject(ProductVariantStateService);
  });

  it('1. Debe inicializar correctamente la primera variante disponible con stock > 0', () => {
    service.setProduct(mockProduct);

    expect(service.selectedAttributes()).toEqual({ Color: 'Negro', Talla: '39' });
    expect(service.activeVariant()?.id).toBe(101);
    expect(service.effectivePrice()).toBe(65.0);
    expect(service.availableStock()).toBe(5);
    expect(service.isPurchasable()).toBe(true);
    expect(service.buttonLabel()).toBe('Agregar al Carrito');
  });

  it('2. Debe conmutar la variante y galería reactivamente en tiempo cero al mutar atributos (RN-E06-02.1)', () => {
    service.setProduct(mockProduct);

    // Conmuta la galería a la imagen asignada a la variante 101
    expect(service.activeGallery().length).toBe(1);
    expect(service.activeGallery()[0].variantId).toBe(101);

    // Selecciona talla 40 del mismo color
    service.selectAttribute('Talla', '40');

    expect(service.selectedAttributes()).toEqual({ Color: 'Negro', Talla: '40' });
    expect(service.activeVariant()?.id).toBe(102);
    expect(service.availableStock()).toBe(2);
  });

  it('3. Debe heredar deterministamente el basePrice del producto maestro si la variante no define precio', () => {
    service.setProduct(mockProduct);
    service.selectAttribute('Talla', '40'); // Variante 102 (price: null)

    expect(service.activeVariant()?.price).toBeNull();
    expect(service.effectivePrice()).toBe(mockProduct.basePrice); // 60.0
  });

  it('4. Debe bloquear la compra con etiqueta "Agotado" si la variante seleccionada tiene stock == 0 (RN-E06-02.2)', () => {
    service.setProduct(mockProduct);
    service.selectAttribute('Color', 'Blanco');
    service.selectAttribute('Talla', '41'); // Variante 103 (stock: 0)

    expect(service.activeVariant()?.id).toBe(103);
    expect(service.availableStock()).toBe(0);
    expect(service.isPurchasable()).toBe(false);
    expect(service.buttonLabel()).toBe('Agotado');
  });

  it('5. Debe manejar combinaciones de atributos no modeladas en la matriz', () => {
    service.setProduct(mockProduct);
    // Selección inexistente en variants: Color "Azul" + Talla "39"
    service.selectAttribute('Color', 'Azul');

    expect(service.activeVariant()).toBeNull();
    expect(service.isPurchasable()).toBe(false);
    expect(service.buttonLabel()).toBe('Combinación no disponible');
  });
});
