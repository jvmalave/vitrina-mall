import { TenantConfigService } from '../../services/tenant-config.service';
import { Component, OnInit, inject, signal, computed } from '@angular/core';
import { CommonModule } from '@angular/common';
import { ActivatedRoute , RouterLink } from '@angular/router';
import { HttpErrorResponse } from '@angular/common/http';
import Swal from 'sweetalert2';

import { CatalogClientService } from '../../services/catalog-client.service';
import { ProductVariantStateService } from '../../services/product-variant-state.service';
import { CartClientService } from '../../services/cart-client.service';
import { FlashCountdownComponent } from '../flash-countdown/flash-countdown.component';
import { ProductQuestionsComponent } from '../product-questions/product-questions.component';
import { PrivateChatDrawerComponent } from '../private-chat-drawer/private-chat-drawer.component';
import { ProductAggregate } from '../../models/product-aggregate.model';

@Component({
  selector: 'vm-product-detail',
  standalone: true,
  imports: [RouterLink, CommonModule, FlashCountdownComponent, ProductQuestionsComponent, PrivateChatDrawerComponent],
  templateUrl: './product-detail.component.html',
  styleUrls: ['./product-detail.component.scss'],
  providers: [ProductVariantStateService],
})
export class ProductDetailComponent implements OnInit {
  private readonly route = inject(ActivatedRoute);
  private readonly catalogService = inject(CatalogClientService);
  private readonly cartService = inject(CartClientService);
  public readonly tenantConfig = inject(TenantConfigService, { optional: true });
  public readonly pricesIncludeTax = computed<boolean>(() => this.tenantConfig?.pricesIncludeTax() ?? true);
  public readonly state = inject(ProductVariantStateService);

  // Bandera reactiva para prevenir dobles envíos y reflejar estado en UI
  public readonly isAddingToCart = signal<boolean>(false);
  public readonly isPrivateChatOpen = signal<boolean>(false);
  public readonly privateMessagingEnabled = computed<boolean>(
    () => this.tenantConfig?.privateMessagingEnabled() ?? false
  );
  public readonly activeProductSlug = signal<string>('');

  // Señal local para sobreescribir la imagen seleccionada manualmente por el usuario
  private readonly manualSelectedImage = signal<any | null>(null);

  // Imagen principal calculada reactivamente: prioridad a selección manual, luego a la primera de la galería
  public readonly selectedImage = computed(() => {
    const override = this.manualSelectedImage();
    if (override) {
      return override;
    }
    const gallery = this.state.activeGallery();
    if (gallery.length === 0) return null;

    const activeVar: any = this.state.activeVariant();
    if (activeVar?.id !== undefined && activeVar?.id !== null) {
      const variantImg = gallery.find(
        (img: any) => Number(img?.variantId ?? img?.variant_id) === Number(activeVar.id)
      );
      if (variantImg) return variantImg;
    }

    return gallery[0];
  });

  public ngOnInit(): void {
    this.route.paramMap.subscribe((params) => {
      const slug = params.get('slug');
      if (slug) {
        this.activeProductSlug.set(slug);
        this.loadProduct(slug);
      }
    });
  }

  private loadProduct(slug: string): void {
    this.catalogService.getProductBySlug(slug).subscribe({
      next: (product: ProductAggregate) => {
        this.state.setProduct(product);
        this.manualSelectedImage.set(null);
      },
      error: (err: HttpErrorResponse) => {
        console.error('Error al cargar la ficha del producto:', err);
      },
    });
  }


  /**
   * Lista todas las variantes del producto que tienen Venta Flash activa,
   * exponiendo su etiqueta combinada (ej. "Azul · 43") y su mapa de atributos
   * para permitir selección directa en un solo clic.
   */
  public readonly promoVariantCombos = computed(() => {
    const prod = this.state.product();
    if (!prod || !Array.isArray(prod.variants)) {
      return [];
    }

    const attrsOrder = (prod.attributes || []).map((a) => a.name);

    return prod.variants
      .filter((v: any) => {
        const active = Boolean(v.isFlashActive || v.is_flash_active);
        const flashPrice = Number(v.flashPrice ?? v.flash_price ?? 0);
        return active && flashPrice > 0;
      })
      .map((v: any) => {
        const map: Record<string, string> = v.attributeValues || v.attributes || {};
        const orderedValues = attrsOrder.length > 0
          ? attrsOrder.map((k) => map[k]).filter(Boolean)
          : Object.values(map).filter(Boolean);

        return {
          id: v.id,
          sku: v.sku,
          label: orderedValues.length > 0 ? orderedValues.join(' · ') : v.sku,
          attributes: map,
        };
      });
  });

  /**
   * Selecciona de forma directa todos los atributos de una combinación en Venta Flash.
   */
  public onSelectPromoCombo(comboAttributes: Record<string, string>): void {
    for (const [attrName, val] of Object.entries(comboAttributes)) {
      if (val) {
        this.state.selectAttribute(attrName, val);
      }
    }
    this.manualSelectedImage.set(null);
  }

  /**
   * Verifica si el combo promocional coincide exactamente con la selección actual.
   */
  public isPromoComboActive(comboAttributes: Record<string, string>): boolean {
    const selected = this.state.selectedAttributes();
    const entries = Object.entries(comboAttributes);
    if (entries.length === 0) {
      return false;
    }
    return entries.every(([k, v]) => selected[k] === v);
  }

  /**
   * Indica si una opción de atributo tiene Venta Flash activa SIN falsos positivos:
   * - Para el primer atributo (ej. Color), indica si ese color posee al menos una variante en oferta.
   * - Para atributos subsecuentes (ej. Talla), SOLO marca ⚡ si la combinación exacta
   *   con los atributos previos seleccionados (ej. Color = Azul + Talla = 43) está en oferta.
   */
  public hasOptionFlashSale(attributeName: string, value: string): boolean {
    const prod = this.state.product();
    if (!prod || !Array.isArray(prod.variants)) {
      return false;
    }

    const attrsOrder = (prod.attributes || []).map((a) => a.name);
    const attrIndex = attrsOrder.indexOf(attributeName);
    const selected = this.state.selectedAttributes();

    const isFlashVariant = (v: any): boolean => {
      const active = Boolean(v.isFlashActive || v.is_flash_active);
      const flashPrice = Number(v.flashPrice ?? v.flash_price ?? 0);
      return active && flashPrice > 0;
    };

    const getAttrVal = (v: any, attrKey: string): string => {
      const map = v.attributeValues || v.attributes || {};
      return String(map[attrKey] ?? '');
    };

    // Filtrar restricciones solo de los atributos anteriores en jerarquía (ej. Color antes que Talla)
    const priorConstraints: [string, string][] = [];
    if (attrIndex > 0) {
      for (let i = 0; i < attrIndex; i++) {
        const prevAttr = attrsOrder[i];
        if (selected[prevAttr]) {
          priorConstraints.push([prevAttr, selected[prevAttr]]);
        }
      }
    }

    return prod.variants.some(
      (v) =>
        isFlashVariant(v) &&
        getAttrVal(v, attributeName) === value &&
        priorConstraints.every(([k, selVal]) => getAttrVal(v, k) === selVal)
    );
  }
  public isOptionSelected(attributeName: string, value: string): boolean {
    const selected = this.state.selectedAttributes();
    return selected[attributeName] === value;
  }

  /**
   * Conmuta la opción de un atributo en el servicio de variantes.
   * Invoca selectAttribute() en ProductVariantStateService y resetea la imagen manual.
   */
  public onSelectAttribute(attributeName: string, value: string): void {
    this.state.selectAttribute(attributeName, value);
    this.manualSelectedImage.set(null);
  }

  /**
   * Conmuta la fotografía destacada al hacer clic sobre una miniatura de la galería.
   */
  public onSelectThumbnail(img: any): void {
    this.manualSelectedImage.set(img);
  }

  /**
   * Determina si la miniatura iterada coincide con la imagen que se encuentra activa en pantalla.
   */
  public isSelectedThumbnail(img: any): boolean {
    const current = this.selectedImage();
    if (!current || !img) {
      return false;
    }
    const currentUrl = current.url || current.image_path || current;
    const targetUrl = img.url || img.image_path || img;
    return currentUrl === targetUrl;
  }

  public getOptionValue(opt: any): string {
    return typeof opt === 'string' ? opt : opt.value ?? opt.label ?? '';
  }

  public getOptionLabel(opt: any): string {
    return typeof opt === 'string' ? opt : opt.label ?? opt.value ?? '';
  }

  public getOptionHexColor(opt: any): string | null {
    if (typeof opt === 'object' && opt.hexColor) {
      return opt.hexColor;
    }
    return null;
  }

  public openPrivateChat(): void {
    this.isPrivateChatOpen.set(true);
  }

  public closePrivateChat(): void {
    this.isPrivateChatOpen.set(false);
  }

  public onFlashExpired(): void {
    const currentProd = this.state.product();
    if (currentProd) {
      this.state.setProduct({
        ...currentProd,
        variants: currentProd.variants.map((v) => ({
          ...v,
          isFlashActive: false,
          is_flash_active: false,
        })),
      });
    }
  }

  /**
   * Despacha la adición de la variante activa al carrito volátil en Redis (US-E06-03).
   * Consume la promesa de CartClientService con async/await y notifica mediante SweetAlert2.
   */
  public async onAddToCart(): Promise<void> {
    const active = this.state.activeVariant();

    if (!active || active.id === undefined || active.id === null) {
      Swal.fire({
        icon: 'info',
        title: 'Selección Incompleta',
        text: 'Por favor, selecciona las opciones de Color y Talla antes de continuar.',
        confirmButtonColor: '#0F172A',
      });
      return;
    }

    if (active.stock <= 0) {
      Swal.fire({
        icon: 'warning',
        title: 'Producto Agotado',
        text: 'La variante seleccionada no cuenta con existencias disponibles en bodega.',
        confirmButtonColor: '#0F172A',
      });
      return;
    }

    this.isAddingToCart.set(true);

    try {
      const targetVariantId: any = active.id;
      const success = await this.cartService.addItem(targetVariantId, 1);

      this.isAddingToCart.set(false);

      if (success !== false) {
        Swal.fire({
          icon: 'success',
          title: '¡Añadido al Carrito!',
          text: `${this.state.product()?.name} (${active.sku}) se agregó con éxito.`,
          showConfirmButton: false,
          timer: 1800,
          toast: true,
          position: 'top-end',
        });
      }
    } catch (err: any) {
      this.isAddingToCart.set(false);
      const errorMsg =
        err?.error?.error ||
        err?.error?.message ||
        err?.message ||
        'No fue posible agregar el producto al carrito. Por favor, intente nuevamente.';
      Swal.fire({
        icon: 'error',
        title: 'Error al agregar',
        text: errorMsg,
        confirmButtonColor: '#EF4444',
      });
    }
  }

  getSortedOptions(options: readonly any[] | undefined | null): any[] {
    if (!Array.isArray(options)) return [];
    const copy = [...options];
    const allNumeric = copy.length > 1 && copy.every((opt) => {
      const val = String(this.getOptionLabel(opt) ?? this.getOptionValue(opt) ?? '').trim();
      return val !== '' && !Number.isNaN(Number(val));
    });
    if (!allNumeric) return copy;
    return copy.sort((a, b) => {
      const na = Number(String(this.getOptionLabel(a) ?? this.getOptionValue(a)).trim());
      const nb = Number(String(this.getOptionLabel(b) ?? this.getOptionValue(b)).trim());
      return na - nb;
    });
  }

  public readonly stockStatus = computed<{ type: 'low' | 'out' | 'ok'; text: string } | null>(() => {
    const active = this.state.activeVariant();
    if (!active) return null;
    const stock = Number(active.stock ?? 0);
    if (stock <= 0) {
      return { type: 'out', text: 'Sin existencias para esta combinación' };
    }
    if (stock <= 3) {
      return {
        type: 'low',
        text: stock === 1 ? '¡Última unidad disponible!' : `¡Quedan solo ${stock} unidades!`,
      };
    }
    return { type: 'ok', text: 'Disponible para entrega' };
  });

  public isOptionOutOfStock(attributeName: string, value: string): boolean {
    const prod = this.state.product();
    if (!prod || !Array.isArray(prod.variants) || prod.variants.length === 0) {
      return false;
    }

    const attrsOrder = (prod.attributes || []).map((a) => a.name);
    const attrIndex = attrsOrder.indexOf(attributeName);
    const selected = this.state.selectedAttributes();

    const getAttrVal = (v: any, attrKey: string): string => {
      const map = v.attributeValues || v.attributes || {};
      return String(map[attrKey] ?? '');
    };

    const priorConstraints: [string, string][] = [];
    if (attrIndex > 0) {
      for (let i = 0; i < attrIndex; i++) {
        const prevAttr = attrsOrder[i];
        if (selected[prevAttr]) {
          priorConstraints.push([prevAttr, selected[prevAttr]]);
        }
      }
    }

    const hasAvailable = prod.variants.some(
      (v: any) =>
        Number(v.stock ?? 0) > 0 &&
        getAttrVal(v, attributeName) === value &&
        priorConstraints.every(([k, selVal]) => getAttrVal(v, k) === selVal)
    );

    return !hasAvailable;
  }

  public getOptionPriceHint(attributeName: string, value: string): number | null {
    const prod = this.state.product();
    if (!prod || !Array.isArray(prod.variants) || prod.variants.length < 2) {
      return null;
    }

    const attr = (prod.attributes || []).find((a) => a.name === attributeName);
    if (!attr || !Array.isArray(attr.options) || attr.options.length <= 1) {
      return null;
    }

    const selected = this.state.selectedAttributes();
    const getAttrVal = (v: any, attrKey: string): string => {
      const map = v.attributeValues || v.attributes || {};
      return String(map[attrKey] ?? '');
    };
    const getEffectivePrice = (v: any): number => {
      const flash = Boolean(v.isFlashActive || v.is_flash_active);
      const flashPrice = Number(v.flashPrice ?? v.flash_price ?? 0);
      if (flash && flashPrice > 0) return flashPrice;
      return Number(v.price ?? v.base_price ?? 0);
    };

    const otherConstraints = Object.entries(selected).filter(([k, val]) => k !== attributeName && Boolean(val));

    const priceByOption = new Map<string, number>();
    for (const opt of attr.options) {
      const optVal = this.getOptionValue(opt);
      let matches = prod.variants.filter(
        (v: any) =>
          getAttrVal(v, attributeName) === optVal &&
          otherConstraints.every(([k, selVal]) => getAttrVal(v, k) === selVal)
      );
      if (matches.length === 0) {
        matches = prod.variants.filter((v: any) => getAttrVal(v, attributeName) === optVal);
      }
      if (matches.length > 0) {
        const minPrice = Math.min(...matches.map(getEffectivePrice).filter((p) => p > 0));
        if (Number.isFinite(minPrice)) {
          priceByOption.set(optVal, minPrice);
        }
      }
    }

    const uniquePrices = new Set(Array.from(priceByOption.values()).map((p) => p.toFixed(2)));
    if (uniquePrices.size <= 1) {
      return null;
    }

    return priceByOption.get(value) ?? null;
  }
}
