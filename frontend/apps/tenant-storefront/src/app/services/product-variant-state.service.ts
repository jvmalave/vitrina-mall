import { Injectable, signal, computed, Signal } from '@angular/core';
import {
  ProductAggregate,
  ProductVariant,
  ProductImage,
  ResolvedVariantState,
  SelectedAttributesMap,
} from '../models/product-aggregate.model';

@Injectable({
  providedIn: 'root',
})
export class ProductVariantStateService {
  private readonly productSignal = signal<ProductAggregate | null>(null);
  public readonly selectedAttributes = signal<SelectedAttributesMap>({});

  public readonly product = this.productSignal.asReadonly();

  /**
   * Computed: Resuelve la variante activa según la combinación de atributos seleccionada.
   */
  public readonly activeVariant: Signal<ProductVariant | null> = computed(() => {
    const prod = this.productSignal();
    const selected = this.selectedAttributes();
    if (!prod || !prod.variants) return null;

    const attrKeys = Object.keys(selected);

    return (
      prod.variants.find((variant) => {
        const variantAttrs = variant.attributeValues ?? variant.attributes ?? {};
        return attrKeys.every((key) => variantAttrs[key] === selected[key]);
      }) ?? null
    );
  });

  /**
   * Computed: Determina el precio efectivo aplicando herencia determinista y venta flash.
   */
  public readonly effectivePrice: Signal<number> = computed(() => {
    const variant = this.activeVariant();
    const prod = this.productSignal();

    if (variant) {
      const isFlash = variant.isFlashActive ?? variant.is_flash_active ?? false;
      const flashPrice = variant.flashPrice ?? variant.flash_price;
      if (isFlash && flashPrice !== null && flashPrice !== undefined) {
        return Number(flashPrice);
      }
      if (variant.price !== undefined && variant.price !== null) {
        return Number(variant.price);
      }
    }

    return prod ? Number(prod.basePrice ?? prod.base_price ?? 0) : 0;
  });

  /**
   * Computed: Conmuta la galería de imágenes específica para la variante.
   */
  public readonly activeGallery: Signal<readonly ProductImage[]> = computed(() => {
    const prod = this.productSignal();
    const variant = this.activeVariant();
    if (!prod) return [];

    if (variant) {
      const variantImages = prod.images.filter(
        (img) => img.variantId !== null && img.variantId !== undefined && String(img.variantId) === String(variant.id)
      );
      if (variantImages.length > 0) return variantImages;
    }

    return prod.images.filter((img) => !img.variantId || img.isDefault);
  });

  /**
   * Computed: Evalúa el stock disponible de la variante seleccionada.
   */
  public readonly availableStock: Signal<number> = computed(() => {
    const variant = this.activeVariant();
    return variant ? variant.stock : 0;
  });

  /**
   * Computed: Evalúa si la combinación seleccionada puede comprarse.
   */
  public readonly isPurchasable: Signal<boolean> = computed(() => {
    const variant = this.activeVariant();
    return variant !== null && variant.stock > 0;
  });

  /**
   * Computed: Etiqueta reactiva del botón de compra según stock y disponibilidad.
   */
  public readonly buttonLabel: Signal<string> = computed(() => {
    const variant = this.activeVariant();
    if (!variant) return 'Combinación no disponible';
    if (variant.stock <= 0) return 'Agotado';
    return 'Agregar al Carrito';
  });

  /**
   * Computed: Estado consolidado de la variante seleccionada para la vista.
   */
  public readonly state: Signal<ResolvedVariantState> = computed(() => {
    const variant = this.activeVariant();
    return {
      variant,
      effectivePrice: this.effectivePrice(),
      isPurchasable: this.isPurchasable(),
      buttonLabel: this.buttonLabel(),
      activeGallery: this.activeGallery(),
      availableStock: this.availableStock(),
    };
  });

  public setProduct(product: ProductAggregate): void {
    this.productSignal.set(product);
    if (product && product.variants && product.variants.length > 0) {
      const initialVariant =
        product.variants.find((v) => v.is_flash_active || v.isFlashActive) ||
        product.variants.find((v) => v.stock > 0) ||
        product.variants[0];

      const initialAttrs = initialVariant.attributeValues ?? initialVariant.attributes ?? {};
      this.selectedAttributes.set({ ...initialAttrs });
    }
  }

  public selectAttribute(name: string, value: string): void {
    this.selectedAttributes.update((current) => ({
      ...current,
      [name]: value,
    }));
  }

  /**
   * Evalúa si una opción de atributo tiene disponibilidad en al menos una variante.
   */
  public isOptionAvailable(attributeName: string, value: string): boolean {
    const product = this.productSignal();
    if (!product || !product.variants) {
      return false;
    }

    const currentSelection = this.selectedAttributes();
    const targetSelection: Record<string, string> = { ...currentSelection, [attributeName]: value };
    const targetKeys = Object.keys(targetSelection);

    return product.variants.some((variant) => {
      const variantAttrs = variant.attributeValues ?? variant.attributes ?? {};
      const match = targetKeys.every((key) => variantAttrs[key] === targetSelection[key]);
      return match && variant.stock > 0;
    });
  }

  /**
   * Conmuta la venta flash a inactiva en caliente (Zero-Reload UI Switch).
   */
  public expireFlashSale(): void {
    const prod = this.productSignal();
    if (!prod || !prod.variants) return;

    const currentVariant = this.activeVariant();
    if (!currentVariant) return;

    const updatedVariants = prod.variants.map((v) => {
      if (String(v.id) === String(currentVariant.id)) {
        return {
          ...v,
          isFlashActive: false,
          is_flash_active: false,
          flashPrice: null,
          flash_price: null,
        };
      }
      return v;
    });

    this.productSignal.set({
      ...prod,
      variants: updatedVariants,
    });
  }
}
