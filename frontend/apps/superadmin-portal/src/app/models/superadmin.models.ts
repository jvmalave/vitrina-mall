/**
 * Modelos e Interfaces de Dominio — Consola Central SuperAdmin (Vitrina Mall)
 * Homologados con la respuesta JSON real de /api/v1/saas/*
 */

export type CommunityStatus = 'active' | 'inactive';

export type TenantStatus = 'active' | 'suspended' | 'provisioning' | 'cancelled';

export type SubscriptionStatus = 'active' | 'past_due' | 'suspended' | 'cancelled' | 'trial' | null;

export interface CommunityItem {
  id: number;
  uuid: string;
  tenant_uuid?: string;
  name: string;
  slug: string;
  domain: string;
  state?: string;
  city?: string;
  status: CommunityStatus;
  tenants_count?: number;
  active_tenants_count?: number;
  created_at?: string;
}

export interface SaasPlan {
  id: number;
  name: string;
  slug: string;
  level: number;
  monthly_price: string;
  max_products: number;
  commission_rate: string;
  has_academy_access: boolean;
  is_active?: boolean;
}

export interface TenantItem {
  id: number;
  uuid: string;
  tenant_uuid?: string;
  community_id: number;
  community_name?: string;
  community_slug?: string;
  community_domain?: string;
  name: string;
  slug: string;
  tax_id?: string | null;
  owner_email?: string;
  status: TenantStatus;
  domain?: string;
  primary_domain?: string;
  plan_name?: string | null;
  plan_level?: number | null;
  plan_price?: string | null;
  subscription_status?: SubscriptionStatus;
  current_period_ends_at?: string | null;
  grace_period_ends_at?: string | null;
  created_at?: string;
}

export interface CommunityBreakdownMetric {
  community_id: number;
  name?: string;
  community_name?: string;
  slug?: string;
  community_slug?: string;
  community_domain?: string;
  domain?: string;
  tenants_count?: number;
  active_tenants?: number;
  suspended_tenants?: number;
  community_mrr?: string;
  mrr?: string;
  gmv?: string;
}

export interface MrrEvolutionPoint {
  period: string;
  value: string;
}

export interface SaasAnalyticsSummary {
  mrr: string;
  arr: string;
  churn_rate: number | string;
  gmv: string;
  active_tenants_count: number;
  suspended_tenants_count: number;
  communities_count?: number;
  total_communities_count?: number;
  mrr_evolution: MrrEvolutionPoint[];
  community_breakdown: CommunityBreakdownMetric[];
  cached_hit?: boolean;
  generated_at: string;
}

export interface AuditTrailLogItem {
  id: string;
  timestamp?: string;
  created_at?: string;
  tenant_id: string | null;
  user_id: string | null;
  action: string;
  entity_type: string;
  entity_id: string | null;
  before_state: Record<string, unknown> | null;
  after_state: Record<string, unknown> | null;
  ip_address: string | null;
  user_agent: string | null;
  previous_hash: string;
  entry_hash: string;
}

export interface ChainVerificationResult {
  is_intact: boolean;
  total_verified: number;
  compromised_id: string | null;
  error_message: string | null;
  verified_at: string;
}

export interface ProvisionTenantPayload {
  community_id: number;
  plan_id: number;
  name: string;
  tax_id: string;
  owner_name: string;
  email: string;
  owner_email: string;
  password?: string;
  owner_password?: string;
  subdomain: string;
  plan_level?: number;
  months?: number;
  payment_method?: string;
  payment_reference?: string;
  payment_notes?: string;
}

export interface CreateCommunityPayload {
  name: string;
  slug?: string;
  domain: string;
  state: string;
  city: string;
}

export interface ApiResponse<T> {
  status?: string;
  source?: string;
  data: T;
  message?: string;
}

export interface BcvRateCurrent {
  currency_pair: string;
  rate_ves: string;
  rate_ves_formatted: string;
  operation_date: string;
  value_date: string;
  source: string;
  updated_at: string;
}

export interface BcvSyncAlert {
  id: number;
  status: 'unresolved' | 'resolved';
  error_message: string;
  whatsapp_notified: boolean;
  created_at_caracas: string;
}

export interface BcvRateHistoryItem {
  id: number;
  currency_pair: string;
  rate_ves: string;
  operation_date: string;
  value_date: string;
  source: string;
  is_active: boolean;
  published_at: string;
}

export interface BcvGovernanceStatusPayload {
  current_rate: BcvRateCurrent;
  active_alert: BcvSyncAlert | null;
  recent_rates: BcvRateHistoryItem[];
}

export interface StoreManualBcvRatePayload {
  rate_ves: string;
  operation_date: string;
  value_date: string;
}

export interface BcvRateCurrent {
  currency_pair: string;
  rate_ves: string;
  rate_ves_formatted: string;
  operation_date: string;
  value_date: string;
  source: string;
  updated_at: string;
}

export interface BcvSyncAlert {
  id: number;
  status: 'unresolved' | 'resolved';
  error_message: string;
  whatsapp_notified: boolean;
  created_at_caracas: string;
}

export interface BcvRateHistoryItem {
  id: number;
  currency_pair: string;
  rate_ves: string;
  operation_date: string;
  value_date: string;
  source: string;
  is_active: boolean;
  published_at: string;
}

export interface BcvGovernanceStatusPayload {
  current_rate: BcvRateCurrent;
  active_alert: BcvSyncAlert | null;
  recent_rates: BcvRateHistoryItem[];
}

export interface StoreManualBcvRatePayload {
  rate_ves: string;
  operation_date: string;
  value_date: string;
}

export interface UpdateCommunityPayload {
  name: string;
  status: CommunityStatus;
  state: string;
  city: string;
  domain?: string;
}

export interface UpdateTenantPayload {
  name: string;
  tax_id: string;
  reassign_subdomain?: boolean;
  subdomain?: string;
}

export interface UpdateSubscriptionPayload {
  plan_level: number;
  months: number;
  payment_reference: string;
  payment_method: string;
  notes?: string;
}

export interface TaxRatePropagationStats {
  tenants_updated: number;
  categories_updated: number;
  products_updated: number;
}

export interface TaxRateItem {
  id: number;
  code: string;
  name: string;
  rate: string;
  is_default: boolean;
  is_system: boolean;
  is_active: boolean;
  effective_from: string;
  propagation?: TaxRatePropagationStats;
}

export interface TaxRatesGovernancePayload {
  tax_rates: TaxRateItem[];
  default_rate: string;
}

export interface CreateTaxRatePayload {
  code: string;
  name: string;
  rate: number;
  is_default?: boolean;
  effective_from?: string;
}

export interface UpdateTaxRatePayload {
  name?: string;
  rate?: number;
  is_default?: boolean;
  effective_from?: string;
  propagate_to_tenants?: boolean;
}

export interface AiPlanQuotaItem {
  id: number;
  name: string;
  slug: string;
  level: number;
  monthly_price: string;
  max_products: number;
  ai_monthly_credits: number;
  is_active: boolean;
}

export interface AiTenantQuotaItem {
  id: number;
  uuid: string;
  name: string;
  slug: string;
  status: string;
  community_name: string;
  plan_name: string;
  plan_level: number | null;
  plan_quota: number;
  quota_source: 'plan' | 'custom' | 'default';
  monthly_quota: number;
  used_credits: number;
  remaining_credits: number;
  provider: string;
}

export interface AiGovernanceOverviewPayload {
  period: string;
  active_driver: string;
  active_model: string;
  plans: AiPlanQuotaItem[];
  tenants: AiTenantQuotaItem[];
}
