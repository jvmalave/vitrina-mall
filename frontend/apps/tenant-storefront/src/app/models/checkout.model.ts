/**
 * Modelos de Dominio: Checkout Transaccional Dual y Conversión BCV (US-E08-01).
 * Soporta discriminación bi-nivel por suscripción de tienda (Single vs Pro) y Pago Móvil en Bs.
 */

export type PaymentTier = 'pro' | 'single';
export type PaymentMethod = 'stripe' | 'mercadopago' | 'paypal' | 'pago_movil' | 'cash_usd' | 'zelle' | 'binance' | 'credit';

export interface PaymentMethodOption {
  id: PaymentMethod;
  name: string;
  type: 'automated' | 'manual';
}

export interface AvailablePaymentMethodsResponse {
  status: 'success';
  data: {
    payment_tier: PaymentTier;
    available_methods: PaymentMethodOption[];
    default_method: PaymentMethod;
    credit_config?: {
      online_mode: 'trusted_only' | 'open_request';
      default_initial_percent: number;
      max_installments: number;
      auto_block_high_risk: boolean;
    } | null;
  };
}

export interface MerchantCashUsdInfo {
  enabled: boolean;
  instructions?: string;
}

export interface MerchantZelleInfo {
  enabled: boolean;
  email?: string;
  holder_name?: string;
}

export interface MerchantBinanceInfo {
  enabled: boolean;
  pay_id?: string;
  email?: string;
  instructions?: string;
}

export interface CreditRequestFormValues {
  id_number: string;
  installments_count: number;
  notes?: string;
  initial_percent?: number;
}

export interface ManualPaymentFormValues {
  reference: string;
  payer_identifier?: string;
  receipt_image: File | null;
}

export interface MerchantPagoMovilInfo {
  enabled: boolean;
  bank_code: string;
  bank_name: string;
  phone_number: string;
  id_number: string;
}

export interface ExchangeRateData {
  currency_pair: string;
  rate_ves: string;
  rate_ves_formatted?: string;
  operation_date: string;
  value_date: string;
  source: string;
}

export interface CheckoutCustomerData {
  name: string;
  email: string;
  phone: string;
  shipping_address?: {
    street: string;
    city: string;
    state?: string;
    zip?: string;
  } | null;
  billing_address?: {
    street: string;
    city: string;
    state?: string;
    zip?: string;
  } | null;
}

export interface PagoMovilFormValues {
  bank_code: string;
  id_number: string;
  phone_number: string;
  reference: string;
  amount: number;
  currency?: 'VES' | 'USD';
  payment_date: string;
  receipt_image: File | null;
}

export interface CheckoutOrderItemPayload {
  variant_id: number;
  quantity: number;
}

export interface CheckoutOrderResponse {
  status: 'success' | 'error';
  message: string;
  data: {
    order_id: string;
    order_number: string;
    status: 'pending' | 'paid';
    grand_total: string;
    currency: string;
    payment_tier: PaymentTier;
    payment_method: PaymentMethod;
    payment_session: {
      payment_tier: PaymentTier;
      payment_method: PaymentMethod;
      payment_intent_id: string | null;
      client_secret: string | null;
      redirect_url: string | null;
      metadata: Record<string, unknown>;
    };
    items_count: number;
  };
}

export interface VenezuelanBankOption {
  code: string;
  name: string;
}

export const VENEZUELAN_BANKS: readonly VenezuelanBankOption[] = [
  { code: '0102', name: '0102 - Banco de Venezuela' },
  { code: '0105', name: '0105 - Banco Mercantil' },
  { code: '0108', name: '0108 - Banco Provincial (BBVA)' },
  { code: '0134', name: '0134 - Banesco Banco Universal' },
  { code: '0114', name: '0114 - Bancaribe' },
  { code: '0172', name: '0172 - Bancamiga Banco Microfinanciero' },
  { code: '0169', name: '0169 - Mi Banco' },
  { code: '0171', name: '0171 - Banco Activo' },
  { code: '0191', name: '0191 - Banco Nacional de Crédito (BNC)' },
];
