import { Injectable, inject } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';
import { Observable } from 'rxjs';

export interface PurchasingPolicy {
  plan_level: number;
  plan_name: string;
  enabled: boolean;
  max_suppliers: number | null;
  current_suppliers: number;
  max_monthly_orders: number | null;
  current_monthly_orders: number;
  can_use_ledger: boolean;
  can_notify_email: boolean;
  tier_label: string;
}

export interface PurchasingOverview {
  policy?: PurchasingPolicy;
  active_suppliers: number;
  open_orders: number;
  monthly_purchases_usd: string;
  monthly_input_vat_usd: string;
  accounts_payable_balance_usd: string;
}

export interface SupplierItem {
  id: number;
  uuid: string;
  tax_id: string;
  business_name: string;
  contact_name: string | null;
  email: string | null;
  phone: string | null;
  address: string | null;
  payment_terms: 'cash' | 'credit';
  credit_days: number;
  is_active: boolean;
  current_balance: string;
  orders_count: number;
}

export interface PurchaseOrderLineItem {
  id: number;
  purchase_order_id: number;
  variant_id: number;
  sku: string;
  product_name: string;
  current_stock: number;
  current_cost_price: string;
  quantity_ordered: number;
  quantity_received: number;
  unit_cost: string;
  tax_rate: string;
  line_subtotal: string;
  line_tax: string;
  line_total: string;
}

export interface PurchaseOrderRecord {
  id: number;
  uuid: string;
  order_number: string;
  supplier_id: number;
  supplier_name: string;
  supplier_tax_id: string;
  supplier_phone: string | null;
  supplier_email: string | null;
  supplier_contact: string | null;
  supplier_payment_terms: 'cash' | 'credit';
  supplier_credit_days: number;
  status: 'draft' | 'ordered' | 'partially_received' | 'received' | 'cancelled';
  currency: string;
  bcv_rate: string;
  subtotal: string;
  tax_amount: string;
  total_amount: string;
  supplier_invoice_number: string | null;
  notes: string | null;
  ordered_at: string | null;
  received_at: string | null;
  created_at: string;
  items: PurchaseOrderLineItem[];
}

export interface SupplierLedgerEntry {
  id: number;
  uuid: string;
  supplier_id: number;
  supplier_name: string;
  supplier_tax_id: string;
  purchase_order_id: number | null;
  order_number: string | null;
  entry_type: 'invoice' | 'payment' | 'credit_note';
  reference_number: string | null;
  payment_method: string | null;
  amount: string;
  balance_after: string;
  due_date: string | null;
  notes: string | null;
  created_at: string;
}

@Injectable({ providedIn: 'root' })
export class PurchasingClientService {
  private readonly http = inject(HttpClient);
  private readonly baseUrl = '/api/v1/admin/purchasing';

  getOverview(): Observable<{ status: string; data: PurchasingOverview }> {
    return this.http.get<{ status: string; data: PurchasingOverview }>(`${this.baseUrl}/overview`);
  }

  getSuppliers(): Observable<{ status: string; data: SupplierItem[] }> {
    return this.http.get<{ status: string; data: SupplierItem[] }>(`${this.baseUrl}/suppliers`);
  }

  createSupplier(payload: Partial<SupplierItem>): Observable<{ status: string; message: string; data: SupplierItem }> {
    return this.http.post<{ status: string; message: string; data: SupplierItem }>(`${this.baseUrl}/suppliers`, payload);
  }

  updateSupplier(id: number, payload: Partial<SupplierItem>): Observable<{ status: string; message: string; data: SupplierItem }> {
    return this.http.put<{ status: string; message: string; data: SupplierItem }>(`${this.baseUrl}/suppliers/${id}`, payload);
  }

  getOrders(status = 'all'): Observable<{ status: string; data: PurchaseOrderRecord[] }> {
    const params = new HttpParams().set('status', status);
    return this.http.get<{ status: string; data: PurchaseOrderRecord[] }>(`${this.baseUrl}/orders`, { params });
  }

  createOrder(payload: unknown): Observable<{ status: string; message: string; data: PurchaseOrderRecord }> {
    return this.http.post<{ status: string; message: string; data: PurchaseOrderRecord }>(`${this.baseUrl}/orders`, payload);
  }

  receiveOrder(orderId: number, payload: unknown): Observable<{ status: string; message: string; data: PurchaseOrderRecord }> {
    return this.http.post<{ status: string; message: string; data: PurchaseOrderRecord }>(
      `${this.baseUrl}/orders/${orderId}/receive`,
      payload
    );
  }

  notifyOrderEmail(orderId: number): Observable<{ status: string; message: string }> {
    return this.http.post<{ status: string; message: string }>(`${this.baseUrl}/orders/${orderId}/notify-email`, {});
  }

  getLedger(supplierId?: number): Observable<{ status: string; data: SupplierLedgerEntry[] }> {
    let params = new HttpParams();
    if (supplierId) {
      params = params.set('supplier_id', supplierId.toString());
    }
    return this.http.get<{ status: string; data: SupplierLedgerEntry[] }>(`${this.baseUrl}/ledger`, { params });
  }

  recordPayment(supplierId: number, payload: unknown): Observable<{ status: string; message: string; data: SupplierLedgerEntry }> {
    return this.http.post<{ status: string; message: string; data: SupplierLedgerEntry }>(
      `${this.baseUrl}/suppliers/${supplierId}/payments`,
      payload
    );
  }
}
