/**
 * Modelo de Dominio: Cupones de Descuento Locales por Tienda (US-E07-01 / US-E07-01.B)
 * Plataforma Multi-Tenant Bi-Nivel (Comunidad -> Tienda)
 *
 * Cumplimiento de Reglas:
 * - RN-E07-01.1: Unicidad y aislamiento relacional por esquema del tenant.
 * - RN-E07-01.2: Normalización cronológica y vigencia temporal en UTC.
 * - RN-E07-02.1: Valores numéricos de alta precisión libres de punto flotante binario.
 * - US-E07-01.B: Segmentación granular (ALL, CATEGORIES, PRODUCTS) y exclusión de ofertas flash.
 */

export type CouponType = 'percentage' | 'fixed_amount';

export type CouponStatus = 'active' | 'inactive' | 'expired' | 'exhausted';

export type CouponScope = 'ALL' | 'CATEGORIES' | 'PRODUCTS';

export interface CouponCategoryRelation {
  readonly id: number;
  readonly name: string;
  readonly slug?: string;
}

export interface CouponProductRelation {
  readonly id: string;
  readonly name: string;
  readonly slug?: string;
}

export interface CouponApiResponse {
  message: string;
  data: Coupon;
}

export interface Coupon {
  id: string | number;
  code: string;
  type: CouponType;
  scope?: CouponScope;
  value: number;
  min_purchase_amount: number;
  usage_limit?: number | null;
  usage_limit_global?: number | null;
  usage_limit_per_user: number;
  times_used?: number;
  used_count?: number;
  starts_at: string | null;
  expires_at: string;
  status?: string;
  is_active: boolean;
  exclude_flash_items?: boolean;
  created_at?: string;
  updated_at?: string;
}

export interface CreateCouponPayload {
  code: string;
  type: CouponType;
  scope?: CouponScope;
  exclude_flash_items?: boolean;
  value: number;
  min_purchase_amount?: number;
  usage_limit_global?: number | null;
  usage_limit_per_user?: number;
  starts_at?: string | null;
  expires_at: string;
  category_ids?: number[];
  product_ids?: string[];
}

export interface CouponPaginatedResponse {
  status: string;
  data: Coupon[];
  meta?: {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
  };
}

export interface CouponSingleResponse {
  status: string;
  message?: string;
  data: Coupon;
}

export interface BulkRevokeResponse {
  status: string;
  message: string;
  data: {
    revoked_count: number;
  };
}

