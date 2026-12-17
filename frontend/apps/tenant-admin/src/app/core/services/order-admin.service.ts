import { Injectable, inject, signal } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';
import { Observable, tap, catchError, throwError, map, of } from 'rxjs';
import { OrderAdmin, OrdersPaginatedResponse, OrderActionResponse } from '../models/order-admin.model';

@Injectable({
  providedIn: 'root',
})
export class OrderAdminService {
  private readonly http = inject(HttpClient);
  private readonly baseUrl = '/api/v1/admin/orders';

  // Signals reactivos para el estado del listado y alertas de navegación móvil
  private readonly _orders = signal<OrderAdmin[]>([]);
  private readonly _loading = signal<boolean>(false);
  private readonly _selectedOrder = signal<OrderAdmin | null>(null);
  private readonly _pendingOrdersCount = signal<number>(0);

  public readonly orders = this._orders.asReadonly();
  public readonly loading = this._loading.asReadonly();
  public readonly selectedOrder = this._selectedOrder.asReadonly();
  public readonly pendingOrdersCount = this._pendingOrdersCount.asReadonly();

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
        const list = Array.isArray(res.data) ? res.data : [];
        this._orders.set(list);
        this._loading.set(false);

        const normalizedStatus = (status || '').trim().toLowerCase();
        if (normalizedStatus === 'pending') {
          this._pendingOrdersCount.set(typeof res.meta?.total === 'number' ? res.meta.total : list.length);
        } else if (normalizedStatus === '' && page === 1) {
          const pendingInPage = list.filter((item) => this.isPendingStatus(item.status)).length;
          this._pendingOrdersCount.set(pendingInPage);
        }
      }),
      catchError((err) => {
        this._loading.set(false);
        return throwError(() => err);
      })
    );
  }

  /**
   * Consulta liviana para refrescar el badge de pedidos pendientes por verificar en el App Shell.
   */
  public refreshPendingCount(): Observable<number> {
    const params = new HttpParams().set('page', '1').set('status', 'pending');
    return this.http.get<OrdersPaginatedResponse>(this.baseUrl, { params }).pipe(
      map((res) => {
        if (typeof res?.meta?.total === 'number') {
          return res.meta.total;
        }
        return Array.isArray(res?.data) ? res.data.length : 0;
      }),
      tap((count) => this._pendingOrdersCount.set(Math.max(0, count))),
      catchError(() => of(this._pendingOrdersCount()))
    );
  }

  public resetPendingCount(): void {
    this._pendingOrdersCount.set(0);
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
        const updated = res.data;
        const previous = this._orders().find((item) => String(item.id) === String(orderId));
        this._orders.update((current) =>
          current.map((item) => (String(item.id) === String(orderId) ? updated : item))
        );
        if (this._selectedOrder() && String(this._selectedOrder()?.id) === String(orderId)) {
          this._selectedOrder.set(updated);
        }
        if (previous && this.isPendingStatus(previous.status) && !this.isPendingStatus(updated?.status)) {
          this._pendingOrdersCount.update((c) => Math.max(0, c - 1));
        }
      })
    );
  }

  public setSelectedOrder(order: OrderAdmin | null): void {
    this._selectedOrder.set(order);
  }

  private isPendingStatus(status?: string): boolean {
    const s = (status || '').toLowerCase();
    return s === 'pending' || s === 'pending_verification';
  }
}
