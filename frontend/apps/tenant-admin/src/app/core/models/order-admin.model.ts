export type OrderStatus = 'pending' | 'paid' | 'rejected' | 'cancelled';
export type PaymentMethod = 'stripe' | 'pago_movil' | 'zelle';

export interface OrderItemAdmin {
  id: number;
  product_name: string;
  sku: string;
  unit_price: number | string;
  quantity: number;
  tax_amount?: number | string;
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
  discount_amount?: number | string;
  discount_total?: number | string;
  tax_amount: number | string;
  grand_total: number | string;
  coupon_code?: string;
  created_at: string;
  paid_at?: string;
  items?: OrderItemAdmin[];
  notification_logs?: OrderNotificationLog[];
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