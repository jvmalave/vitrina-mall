/**
 * Modelo de Dominio: Agregado de Producto, Variantes y Taxonomía de Atributos
 * Ecosistema SaaS Multi-Tenant Vitrina Mall (tenant-storefront)
 *
 * Cumplimiento de Criterios:
 * - RN-E06-02.1: Resolución combinatoria en tiempo cero mediante Signals.
 * - RN-E06-02.2: Verificación de existencias para bloqueo reactivo si stock == 0.
 * - RN-E07-03.1: Metadatos para cronómetro reactivo sincronizado con hora UTC del servidor.
 * - RN-E07-03.2: Transparencia comercial en vitrina ("Desde / Variantes Seleccionadas") para erradicar ofertas engañosas.
 * - Regla de Oro Financiera: Precios tipados como números decimales precisos (numeric 12,4).
 */

export type FlashSaleCoverage = 'FULL' | 'PARTIAL' | 'NONE';

export interface AttributeOption {
  readonly id: number;
  readonly attributeId?: number;
  readonly value: string;
  readonly label?: string;
  readonly hexColor?: string;
}

export interface AttributeDefinition {
  readonly id: number;
  readonly name: string;
  readonly code?: string;
  readonly options: readonly (string | AttributeOption)[];
}

export interface ProductImage {
  readonly id: number | string;
  readonly productId?: string;
  readonly variantId?: number | string | null;
  readonly url: string;
  readonly altText?: string;
  readonly thumbnailUrl?: string;
  readonly isDefault?: boolean;
  readonly sortOrder?: number;
}

export interface ProductVariant {
  readonly id: number | string;
  readonly productId?: string;
  readonly sku: string;
  readonly price: number; // Precio base regular o específico de la variante
  readonly stock: number; // Existencias físicas operativas (stock >= 0)
  readonly attributeValues: Readonly<Record<string, string>>; // Diccionario de atributos garantizado
  readonly attributes?: Readonly<Record<string, string>>; // Alias opcional para compatibilidad

  // Metadatos de Venta Flash (US-E07-03) en camelCase
  readonly flashPrice?: number | null;
  readonly flashStartsAt?: string | null;
  readonly flashEndsAt?: string | null;
  readonly isFlashActive?: boolean;

  // Alias en snake_case para enlace directo en plantillas HTML y mapeo de backend
  readonly flash_price?: number | null;
  readonly flash_starts_at?: string | null;
  readonly flash_ends_at?: string | null;
  readonly is_flash_active?: boolean;
}

export interface ProductAggregate {
  readonly id: string;
  readonly tenantId?: string;
  readonly name: string;
  readonly slug: string;
  readonly description: string;
  readonly basePrice: number;
  readonly base_price?: number; // Alias para compatibilidad de plantilla
  readonly currency?: string;
  readonly categoryName?: string;
  readonly category_name?: string;
  readonly tax_rate?: number | string | null;
  readonly effective_tax_rate?: number | string | null;

  // Rangos de precio regular a nivel de producto (cobertura multivariante)
  readonly basePriceMin?: number;
  readonly basePriceMax?: number;
  readonly base_price_min?: number;
  readonly base_price_max?: number;

  // Metadatos de Venta Flash a nivel de catálogo para eliminar oferta engañosa
  readonly hasFlashSale?: boolean;
  readonly has_flash_sale?: boolean;
  readonly flashCoverage?: FlashSaleCoverage;
  readonly flash_coverage?: FlashSaleCoverage;
  readonly minFlashPrice?: number | null;
  readonly flash_base_price?: number | null;
  flashBasePrice?: number | null;
  min_flash_price?: number | null;
  readonly flash_ends_at?: string | null;
  readonly flashEndsAt?: string | null;
  readonly flash_variants_count?: number;
  readonly flash_variants_summary?: readonly string[];

  // Marca de tiempo absoluta del servidor para compensación de reloj (RN-E07-03.1)
  readonly serverTimeUtc?: string | null;
  readonly server_time_utc?: string | null;

  readonly attributes: readonly AttributeDefinition[];
  readonly variants: readonly ProductVariant[];
  readonly images: readonly ProductImage[];
}

/**
 * DTO para la selección activa de atributos en la interfaz de usuario.
 * Representa el estado reactivo que gobierna los Signals de la vista.
 */
export type SelectedAttributesMap = Readonly<Record<string, string>>;

/**
 * Estado resuelto de la variante seleccionada para consumo en la UI.
 */
export interface ResolvedVariantState {
  readonly variant: ProductVariant | null;
  readonly effectivePrice: number;
  readonly isPurchasable: boolean;
  readonly buttonLabel: string;
  readonly activeGallery: readonly ProductImage[];
  readonly availableStock: number;
}