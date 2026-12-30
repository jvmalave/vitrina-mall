import { Injectable, inject, signal } from '@angular/core';
import { HttpClient, HttpHeaders } from '@angular/common/http';
import { Observable, tap, catchError, throwError } from 'rxjs';
import {
  AvailablePaymentMethodsResponse,
  CheckoutCustomerData,
  CheckoutOrderItemPayload,
  CheckoutOrderResponse,
  PagoMovilFormValues,
  ManualPaymentFormValues,
  CreditRequestFormValues,
  PaymentMethod,
  PaymentTier,
} from '../models/checkout.model';
import { CartClientService } from './cart-client.service';

export interface CouponBreakdown {
  coupon_id: number;
  coupon_code: string;
  discount_type: 'percentage' | 'fixed_amount';
  discount_value: string;
  original_subtotal: string;
  discount_amount: string;
  taxable_base: string;
  tax_rate: string;
  tax_amount: string;
  grand_total: string;
}

export interface CouponApplyResponse {
  message?: string;
  data: {
    original_subtotal: string;
    discount_amount: string;
    taxable_base: string;
    tax_amount: string;
    grand_total: string;
    applied_coupon_code: string;
    is_free_shipping: boolean;
  };
}

@Injectable({
  providedIn: 'root',
})
export class CheckoutClientService {
  private readonly http = inject(HttpClient);
  private readonly cartService = inject(CartClientService);

  private readonly checkoutUrl = '/api/v1/checkout';
  private readonly couponUrl = '/api/v1/cart/apply-coupon';

  public readonly isProcessing = signal<boolean>(false);
  public readonly lastCreatedOrder = signal<CheckoutOrderResponse['data'] | null>(null);

  /**
   * Obtiene los métodos de pago autorizados para la tienda activa según su plan SaaS.
   */
  public checkAuthSession(): Observable<{
    authenticated: boolean;
    user: {
      id: string;
      name?: string;
      email: string;
      id_number?: string | null;
      phone?: string | null;
      address?: string | null;
      role: string;
    } | null;
  }> {
    return this.http.get<{
      authenticated: boolean;
      user: {
        id: string;
        name?: string;
        email: string;
        id_number?: string | null;
        phone?: string | null;
        address?: string | null;
        role: string;
      } | null;
    }>('/api/v1/auth/me');
  }

  public logoutCustomer(): Observable<{ message: string }> {
    return this.http.post<{ message: string }>('/api/v1/auth/customer-logout', {});
  }

  public getAvailablePaymentMethods(): Observable<AvailablePaymentMethodsResponse> {
    return this.http.get<AvailablePaymentMethodsResponse>(`${this.checkoutUrl}/payment-methods`);
  }

  /**
   * Valida y aplica un cupón de descuento en el backend (US-E07-02).
   * Adjunta obligatoriamente la sesión de carrito mediante encabezado y cuerpo.
   */
  public applyCoupon(code: string, subtotal: number): Observable<CouponApplyResponse> {
    const cartToken = this.cartService.cartSummary()?.cart_token ?? localStorage.getItem('cart_token') ?? '';

    const headers = new HttpHeaders({
      'X-Cart-Session': cartToken,
    });

    const payload = {
      code: code.trim().toUpperCase(),
      session_id: cartToken,
      subtotal: subtotal.toFixed(4),
      tax_rate: '0.1600',
    };

    return this.http.post<CouponApplyResponse>(this.couponUrl, payload, { headers });
  }

  /**
   * Envía la orden de compra a la API. Si el método elegido es Pago Móvil,
   * empaqueta los datos como multipart/form-data para transmitir el capture bancario.
   */
  public submitCheckout(params: {
    paymentTier: PaymentTier;
    paymentMethod: PaymentMethod;
    customer: CheckoutCustomerData;
    items: CheckoutOrderItemPayload[];
    couponCode?: string | null;
    pagoMovil?: PagoMovilFormValues | null;
    manualPayment?: ManualPaymentFormValues | null;
    creditRequest?: CreditRequestFormValues | null;
  }): Observable<CheckoutOrderResponse> {
    this.isProcessing.set(true);

    if (params.paymentMethod === 'pago_movil' && params.pagoMovil) {
      const formData = new FormData();
      formData.append('payment_tier', params.paymentTier);
      formData.append('payment_method', params.paymentMethod);
      formData.append('customer_name', params.customer.name);
      formData.append('customer_email', params.customer.email);
      formData.append('customer_phone', params.customer.phone);

      if (params.couponCode) {
        formData.append('coupon_code', params.couponCode);
      }

      params.items.forEach((item, index) => {
        formData.append(`cart_items[${index}][variant_id]`, item.variant_id.toString());
        formData.append(`cart_items[${index}][quantity]`, item.quantity.toString());
      });

      formData.append('pago_movil[bank_code]', params.pagoMovil.bank_code);
      formData.append('pago_movil[id_number]', params.pagoMovil.id_number);
      formData.append('pago_movil[phone_number]', params.pagoMovil.phone_number);
      formData.append('pago_movil[reference]', params.pagoMovil.reference);
      formData.append('pago_movil[amount]', params.pagoMovil.amount.toString());
      if (params.pagoMovil.currency) {
        formData.append('pago_movil[currency]', params.pagoMovil.currency);
      }
      formData.append('pago_movil[payment_date]', params.pagoMovil.payment_date);

      if (params.pagoMovil.receipt_image) {
        formData.append('pago_movil[receipt_image]', params.pagoMovil.receipt_image);
      }

      return this.http.post<CheckoutOrderResponse>(`${this.checkoutUrl}/orders`, formData).pipe(
        tap((res) => {
          this.lastCreatedOrder.set(res.data);
          this.isProcessing.set(false);
        }),
        catchError((err) => {
          this.isProcessing.set(false);
          return throwError(() => err);
        })
      );
    }

    if ((params.paymentMethod === 'zelle' || params.paymentMethod === 'binance') && params.manualPayment) {
      const formData = new FormData();
      formData.append('payment_tier', params.paymentTier);
      formData.append('payment_method', params.paymentMethod);
      formData.append('customer_name', params.customer.name);
      formData.append('customer_email', params.customer.email);
      formData.append('customer_phone', params.customer.phone);

      if (params.couponCode) {
        formData.append('coupon_code', params.couponCode);
      }

      params.items.forEach((item, index) => {
        formData.append(`cart_items[${index}][variant_id]`, item.variant_id.toString());
        formData.append(`cart_items[${index}][quantity]`, item.quantity.toString());
      });

      formData.append('manual_payment[reference]', params.manualPayment.reference);
      if (params.manualPayment.payer_identifier) {
        formData.append('manual_payment[payer_identifier]', params.manualPayment.payer_identifier);
      }
      if (params.manualPayment.receipt_image) {
        formData.append('manual_payment[receipt_image]', params.manualPayment.receipt_image);
      }

      return this.http.post<CheckoutOrderResponse>(`${this.checkoutUrl}/orders`, formData).pipe(
        tap((res) => {
          this.lastCreatedOrder.set(res.data);
          this.isProcessing.set(false);
        }),
        catchError((err) => {
          this.isProcessing.set(false);
          return throwError(() => err);
        })
      );
    }

    // Modalidad Efectivo USD o Pasarela Automatizada (JSON)
    const jsonPayload = {
      payment_tier: params.paymentTier,
      payment_method: params.paymentMethod,
      customer_name: params.customer.name,
      customer_email: params.customer.email,
      customer_phone: params.customer.phone,
      coupon_code: params.couponCode || undefined,
      cart_items: params.items,
      ...(params.paymentMethod === 'credit' && params.creditRequest
        ? { credit_request: params.creditRequest }
        : {}),
    };

    return this.http.post<CheckoutOrderResponse>(`${this.checkoutUrl}/orders`, jsonPayload).pipe(
      tap((res) => {
        this.lastCreatedOrder.set(res.data);
        this.isProcessing.set(false);
      }),
      catchError((err) => {
        this.isProcessing.set(false);
        return throwError(() => err);
      })
    );
  }
}
