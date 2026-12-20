export interface ApiResponse<T> {
  data: T;
  message?: string;
  success?: boolean;
  meta?: {
    current_page?: number;
    last_page?: number;
    per_page?: number;
    total?: number;
  };
}

export interface Category {
  id: number;
  name: string;
  slug: string;
  parent_id: number | null;
  description: string | null;
  tax_rate?: number | null;
  is_active?: boolean;
  children?: Category[];
}

export interface CreateCategoryPayload {
  name: string;
  parent_id?: number | null;
  description?: string | null;
  tax_rate?: number | null;
  is_active?: boolean;
}

export interface UpdateCategoryPayload {
  name: string;
  parent_id?: number | null;
  description?: string | null;
  tax_rate?: number | null;
  is_active?: boolean;
}

export interface AttributeValue {
  id: number;
  attribute_id: number;
  value: string;
  hex_color?: string | null;
}

export interface Attribute {
  id: number;
  name: string;
  values: AttributeValue[];
}

export interface CreateAttributePayload {
  name: string;
  values: string[];
  value_colors?: Record<string, string | null>;
}

export interface UpdateAttributePayload {
  name: string;
  values?: string[];
  value_colors?: Record<string, string | null>;
}

// Entidad Multimedia de Producto (US-E04-03)
export interface ProductImageDTO {
  id: number;
  product_id: string;
  variant_id?: number | null;
  image_path: string;
  thumbnail_path: string;
  url: string;
  thumbnail_url: string;
  is_default: boolean;
  sort_order: number;
}

export interface CreateVariantPayload {
  sku: string;
  price?: number | string | null;
  cost_price?: number | string | null;
  stock: number;
  attribute_value_ids: number[];
}

export interface CreateProductPayload {
  name: string;
  description?: string | null;
  tax_rate?: number | null;
  category_id: number;
  base_price: number | string;
  base_cost_price?: number | string | null;
  variants: CreateVariantPayload[];
}

export interface ProductVariantDTO {
  id: number;
  product_id: string;
  sku: string;
  price: string;
  cost_price?: string | null;
  stock: number;
  is_active: boolean;
  attribute_values?: AttributeValue[];
}

export interface ProductResponseDTO {
  id: string;
  category_id: number;
  name: string;
  slug: string;
  description?: string | null;
  tax_rate?: number | null;
  base_price: string;
  base_cost_price?: string | null;
  is_active: boolean;
  created_at: string;
  updated_at: string;
  category?: Category;
  variants?: ProductVariantDTO[];
  images?: ProductImageDTO[];
}