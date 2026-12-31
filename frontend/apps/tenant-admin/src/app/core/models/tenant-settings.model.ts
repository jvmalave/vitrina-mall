export interface TenantPlanFeatures {
  trial_days?: number;
  store_payment_methods?: {
    pago_movil_manual?: boolean;
    pago_movil_assisted?: boolean;
    cash_usd?: boolean;
    zelle?: boolean;
    binance?: boolean;
    paypal?: boolean;
  };
  customer_credit?: {
    enabled?: boolean;
    credit_limits_and_reports?: boolean;
  };
  marketing?: {
    flash_sales_mode?: string;
    max_active_flash_sales?: number | null;
    coupons_mode?: string;
    max_active_coupons?: number | null;
    mall_positioning?: string;
    priority_campaigns?: boolean;
  };
  pos?: {
    mode?: string;
    max_open_sessions?: number;
    purchasing_module?: boolean;
  };
  team?: {
    max_collaborators?: number;
    roles_summary?: string;
  };
  academy?: {
    tier?: string;
    mentorship?: boolean;
    mall_featured_badge?: boolean;
  };
  communications?: {
    public_qa?: boolean;
    private_messaging?: boolean;
    quick_replies?: boolean;
    ai_assistant?: boolean;
  };
}

export interface TenantPlanInfo {
  level: number;
  name: string;
  slug: string;
  subscription_status: string;
  max_products: number;
  commission_rate: string;
  has_academy_access: boolean;
  ai_monthly_credits?: number;
  allows_payment_gateways: boolean;
  payment_tier: 'single' | 'pro';
  features?: TenantPlanFeatures;
}

export interface TenantContactSettings {
  email: string;
  whatsapp_phone: string;
  address: string;
}

export interface TenantBrandingSettings {
  primary_color: string;
  secondary_color: string;
  logo_url: string | null;
  banner_url?: string | null;
  banner_title?: string;
  banner_subtitle?: string;
}

export interface BcvExchangeRateInfo {
  currency_pair: string;
  rate_ves: string;
  rate_ves_formatted?: string;
  operation_date: string;
  value_date: string;
  source: string;
  updated_at?: string;
}

export interface AvailableTaxRateItem {
  id: number;
  code: string;
  name: string;
  rate: string;
  is_default: boolean;
  is_system: boolean;
  is_active: boolean;
  effective_from: string;
}

export interface TenantFinancialSettings {
  currency: string;
  tax_rate: string | number;
  prices_include_tax?: boolean;
  exchange_rate?: BcvExchangeRateInfo;
  available_tax_rates?: AvailableTaxRateItem[];
}

export interface PagoMovilSettings {
  enabled: boolean;
  assisted_verification?: boolean;
  bank_code: string;
  bank_name: string;
  phone_number: string;
  id_number: string;
}

export interface CashUsdSettings {
  enabled: boolean;
  instructions: string;
}

export interface ZelleSettings {
  enabled: boolean;
  email: string;
  holder_name: string;
}

export interface BinanceSettings {
  enabled: boolean;
  pay_id: string;
  email: string;
}

export interface StripeGatewaySettings {
  enabled: boolean;
  public_key: string;
  secret_key: string;
}

export interface MercadoPagoGatewaySettings {
  enabled: boolean;
  public_key: string;
  access_token: string;
}

export interface PayPalGatewaySettings {
  enabled: boolean;
  client_id: string;
  secret_key: string;
}

export interface TenantPaymentMethodsSettings {
  pago_movil: PagoMovilSettings;
  cash_usd?: CashUsdSettings;
  zelle?: ZelleSettings;
  binance?: BinanceSettings;
  gateways: {
    stripe: StripeGatewaySettings;
    mercadopago: MercadoPagoGatewaySettings;
    paypal: PayPalGatewaySettings;
  };
}

export interface TenantCommunicationsSettings {
  public_qa_allowed_by_plan?: boolean;
  private_messaging_allowed_by_plan?: boolean;
  quick_replies_allowed_by_plan?: boolean;
  ai_assistant_allowed_by_plan?: boolean;
  public_qa_enabled: boolean;
  private_messaging_enabled: boolean;
  ai_assistant_enabled: boolean;
  public_qa?: boolean;
  private_messaging?: boolean;
  quick_replies?: boolean;
  ai_assistant?: boolean;
  min_answers_for_sla_badge?: number;
}

export interface TenantAdminSettingsDTO {
  tenant_uuid: string;
  name: string;
  slug: string;
  tax_id: string;
  status: string;
  community_name: string;
  community_slug: string;
  plan: TenantPlanInfo;
  contact: TenantContactSettings;
  branding: TenantBrandingSettings;
  financial: TenantFinancialSettings;
  payment_methods: TenantPaymentMethodsSettings;
  communications?: TenantCommunicationsSettings;
}

export interface UpdateTenantSettingsPayload {
  communications?: {
    public_qa_enabled: boolean;
    private_messaging_enabled: boolean;
    ai_assistant_enabled: boolean;
  };
  credit?: {
    enabled: boolean;
    allow_pos: boolean;
    allow_online: boolean;
    online_mode: 'trusted_only' | 'open_request';
    default_initial_percent: number;
    max_installments: number;
    auto_block_high_risk: boolean;
  };
  name: string;
  tax_id: string | null;
  contact: TenantContactSettings;
  branding: TenantBrandingSettings;
  financial: {
    currency: string;
    tax_rate: number | string;
    prices_include_tax: boolean;
  };
  payment_methods: TenantPaymentMethodsSettings;
}
