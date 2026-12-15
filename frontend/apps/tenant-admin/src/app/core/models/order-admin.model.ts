export type OrderStatus = 'pending' | 'paid' | 'rejected' | 'cancelled';
export type PaymentMethod = 'stripe' | 'pago_movil' | 'zelle';

export interface OrderItemAdmin {
  id: number;
  product_name: string;
  sku: string;
  unit_price: number | string;
  quantity: number;
  tax_rate?: number | string;
  tax_amount?: number | string;
  line_subtotal?: number | string;
  discount_amount?: number | string;
}

export interface PagoMovilDetails {
  bank_code?: string;
  id_number?: string;
  phone_number?: string;
  reference?: string;
  amount?: number | string;
  payment_date?: string;
  receipt_url?: string;
  receipt_path?: string;
}

export interface OrderAdmin {
  id: string;
  order_number?: string;
  customer_name: string;
  customer_email: string;
  customer_phone?: string;
  payment_tier?: string;
  payment_method: string;
  status: string;
  subtotal: number | string;
  exempt_subtotal?: number | string;
  taxable_subtotal?: number | string;
  discount_amount?: number | string;
  discount_total?: number | string;
  tax_amount: number | string;
  grand_total: number | string;
  coupon_code?: string;
  created_at: string;
  paid_at?: string;
  items?: OrderItemAdmin[];
  notification_logs?: OrderNotificationLog[];
  payment_breakdown?: OrderPaymentLine[];
  credit_plan?: OrderCreditPlan | null;
  pago_movil?: {
    bank_code?: string;
    id_number?: string;
    phone_number?: string;
    reference?: string;
    amount?: number | string;
    receipt_url?: string;
  } | null;
}

export interface OrdersPaginatedResponse {
  status: string;
  data: OrderAdmin[];
  meta?: {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
  };
}

export interface OrderActionResponse {
  status: string;
  message: string;
  data: OrderAdmin;
}

export interface OrderNotificationLog {
  id: string;
  channel: 'email' | 'whatsapp' | string;
  recipient: string;
  external_message_id?: string | null;
  status: 'sent' | 'failed' | string;
  error_message?: string | null;
  sent_at: string;
}

export interface OrderPaymentLine {
  method: string;
  label: string;
  amount_usd: number;
  amount_ves: number;
  reference?: string | null;
  is_initial?: boolean;
}

export interface OrderCreditInstallment {
  number: number;
  amount: number;
  due_date?: string | null;
  status: string;
  notes?: string | null;
}

export interface OrderCreditPlan {
  initial_payment_usd: number;
  initial_payment_method: string;
  initial_payment_method_label: string;
  initial_reference?: string | null;
  financed_amount_usd: number;
  installments_count: number;
  installment_frequency: string;
  installments: OrderCreditInstallment[];
}
