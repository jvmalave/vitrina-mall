export interface InventoryVariantItem {
  id: number;
  product_id: string;
  product_name: string;
  category_name: string;
  effective_tax_rate?: number;
  sku: string;
  stock: number;
  low_stock_threshold: number;
  price: number;
  flash_price?: number | null;
  is_flash_active?: boolean;
  effective_price?: number;
  cost_price: number | null;
  combination: string;
  is_low_stock: boolean;
  // Propiedades reactivas locales para control de edición (dirty state)
  editedStock?: number;
  editedPrice?: number;
  editedCostPrice?: number;
  editedThreshold?: number;
  isDirty?: boolean;
  isInvalid?: boolean;
}

export interface BatchInventoryItemUpdate {
  variant_id: number;
  stock: number;
  price?: number;
  cost_price?: number | null;
  low_stock_threshold?: number;
}

export interface BatchInventoryUpdatePayload {
  items: BatchInventoryItemUpdate[];
}

export interface BatchInventoryResponse {
  success: boolean;
  message: string;
  data: {
    updated_count: number;
    variant_ids: number[];
  };
}

export interface InventoryListResponse {
  success: boolean;
  data: InventoryVariantItem[];
  total: number;
}
