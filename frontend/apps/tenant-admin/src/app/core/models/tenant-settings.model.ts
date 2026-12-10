export interface TenantPlanInfo {
  level: number;
  name: string;
  slug: string;
  subscription_status: string;
  max_products: number;
  commission_rate: string;
  has_academy_access: boolean;
  allows_payment_gateways: boolean;
  payment_tier: 'single' | 'pro';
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
  bank_code: string;
  bank_name: string;
  phone_number: string;
  id_number: string;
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
  gateways: {
    stripe: StripeGatewaySettings;
    mercadopago: MercadoPagoGatewaySettings;
    paypal: PayPalGatewaySettings;
  };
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
}

export interface UpdateTenantSettingsPayload {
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
