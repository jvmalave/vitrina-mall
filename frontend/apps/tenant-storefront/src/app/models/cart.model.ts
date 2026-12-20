/**
 * Modelos de Dominio para el Carrito Volátil y Persistente
 * Ecosistema SaaS Multi-Tenant Vitrina Mall (tenant-storefront)
 */

export interface CartItemModel {
  readonly variant_id: number;
  readonly product_name: string;
  readonly sku: string;
  readonly price: number;
  readonly quantity: number;
  tax_rate?: number;
  readonly attributes: Readonly<Record<string, string>>;
  readonly added_at?: string;
  readonly image_url?: string | null;
}

export interface CartSummaryModel {
  readonly cart_token: string;
  readonly total_items: number;
  readonly subtotal: number;
  readonly items: readonly CartItemModel[];
  readonly ttl_remaining_seconds: number;
}

export interface AddCartItemPayload {
  readonly variant_id: number;
  readonly quantity: number;
  tax_rate?: number;
}

export interface ConsolidatedCartModel {
  readonly user_id: number;
  readonly total_items: number;
  readonly subtotal: number;
  readonly items: readonly CartItemModel[];
  readonly stock_warnings: readonly string[];
}