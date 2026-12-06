import { Injectable, inject, signal } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';
import { Observable, tap, catchError, throwError } from 'rxjs';
import { OrderAdmin, OrdersPaginatedResponse, OrderActionResponse } from '../models/order-admin.model';

@Injectable({
  providedIn: 'root',
})
export class OrderAdminService {
  private readonly http = inject(HttpClient);
  private readonly baseUrl = '/api/v1/admin/orders';

  // Signals reactivos para el estado del listado
  private readonly _orders = signal<OrderAdmin[]>([]);
  private readonly _loading = signal<boolean>(false);
  private readonly _selectedOrder = signal<OrderAdmin | null>(null);

  public readonly orders = this._orders.asReadonly();
  public readonly loading = this._loading.asReadonly();
  public readonly selectedOrder = this._selectedOrder.asReadonly();

  /**
   * Obtiene la colección paginada de órdenes del comercio, con filtro opcional por estado.
   */
  public fetchOrders(status?: string, page: number = 1): Observable<OrdersPaginatedResponse> {
    this._loading.set(true);

    let params = new HttpParams().set('page', page.toString());
    if (status && status.trim() !== '') {
      params = params.set('status', status.trim());
    }

    return this.http.get<OrdersPaginatedResponse>(this.baseUrl, { params }).pipe(
      tap((res) => {
        this._orders.set(Array.isArray(res.data) ? res.data : []);
        this._loading.set(false);
      }),
      catchError((err) => {
        this._loading.set(false);
        return throwError(() => err);
      })
    );
  }

  /**
   * Consulta el detalle exhaustivo de una orden específica.
   */
  public getOrderDetail(orderId: number | string): Observable<{ status: string; data: OrderAdmin }> {
    return this.http.get<{ status: string; data: OrderAdmin }>(`${this.baseUrl}/${orderId}`).pipe(
      tap((res) => this._selectedOrder.set(res.data))
    );
  }

  /**
   * Descarga el archivo binario del comprobante bancario privado mediante petición segura autenticada.
   */
  public getReceiptBlob(receiptUrl: string): Observable<Blob> {
    return this.http.get(receiptUrl, { responseType: 'blob' });
  }

  /**
   * Ejecuta la aprobación o rechazo manual de un pago (Modalidad Single).
   */
  public verifyPayment(orderId: number | string, action: 'approve' | 'reject', notes?: string): Observable<OrderActionResponse> {
    return this.http.patch<OrderActionResponse>(`${this.baseUrl}/${orderId}/verify-payment`, {
      action,
      notes,
    }).pipe(
      tap((res) => {
        // Actualiza el Signal reactivo en memoria con el nuevo estado retornado
        const updated = res.data;
        this._orders.update((current) =>
          current.map((item) => (String(item.id) === String(orderId) ? updated : item))
        );
        if (this._selectedOrder() && String(this._selectedOrder()?.id) === String(orderId)) {
          this._selectedOrder.set(updated);
        }
      })
    );
  }

  public setSelectedOrder(order: OrderAdmin | null): void {
    this._selectedOrder.set(order);
  }
}