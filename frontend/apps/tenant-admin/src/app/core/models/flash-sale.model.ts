export type FlashDiscountMode = 'percentage' | 'fixed_amount' | 'fixed_price';

export interface FlashSaleVariant {
  id: number;
  sku: string;
  price: number | null;
  flash_price: number ;
  flash_starts_at: string | null;
  flash_ends_at: string;
  product?: {
    id: string;
    name: string;
    base_price: number;
  };
}

export interface CreateFlashSalePayload {
  variant_id: number;
  flash_price: number;
  flash_starts_at: string | null;
  flash_ends_at: string;
}

export interface FlashSaleResponse {
  status: string;
  message?: string;
  data: FlashSaleVariant[] | FlashSaleVariant;
}


export interface SelectorVariant {
  id: number;
  sku: string;
  regular_price: number;
  stock: number;
  label: string;
  flash_price: number | null;
  flash_starts_at: string | null;
  flash_ends_at: string | null;
}

export interface SelectorProduct {
  id: string;
  name: string;
  slug: string;
  base_price: number;
  variants: SelectorVariant[];
}


export interface CreateBatchFlashSalePayload {
  variant_ids: number[];
  discount_mode?: FlashDiscountMode;
  discount_value?: number;
  flash_price: number;
  flash_starts_at: string | null;
  flash_ends_at: string;
}

