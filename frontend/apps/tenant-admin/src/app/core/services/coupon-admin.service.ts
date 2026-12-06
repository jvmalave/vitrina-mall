import { Injectable, inject, signal } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable, tap, catchError, throwError } from 'rxjs';
import {
  Coupon,
  CreateCouponPayload,
  CouponPaginatedResponse,
  CouponSingleResponse,
} from '../models/coupon.model';

export interface BulkRevokeResponse {
  status: string;
  message: string;
  data: {
    revoked_count: number;
  };
}

@Injectable({
  providedIn: 'root',
})
export class CouponAdminService {
  private readonly http = inject(HttpClient);
  private readonly baseUrl = '/api/v1/admin/coupons';

  // Signals reactivos de estado
  private readonly _coupons = signal<Coupon[]>([]);
  private readonly _loading = signal<boolean>(false);
  private readonly _error = signal<string | null>(null);

  // Exposición pública inmutable (Signals de solo lectura)
  public readonly coupons = this._coupons.asReadonly();
  public readonly loading = this._loading.asReadonly();
  public readonly error = this._error.asReadonly();

  /**
   * Obtiene la colección de cupones de la tienda activa.
   */
  public fetchCoupons(page: number = 1): Observable<CouponPaginatedResponse> {
    this._loading.set(true);
    this._error.set(null);

    return this.http.get<CouponPaginatedResponse>(`${this.baseUrl}?page=${page}`).pipe(
      tap((response) => {
        this._coupons.set(response.data);
        this._loading.set(false);
      }),
      catchError((err) => {
        const errorMsg = err?.error?.message || 'Error al recuperar catálogo de cupones.';
        this._error.set(errorMsg);
        this._loading.set(false);
        return throwError(() => err);
      })
    );
  }

  /**
   * Registra un nuevo cupón de descuento en el esquema del comercio.
   */
  public createCoupon(payload: CreateCouponPayload): Observable<CouponSingleResponse> {
    this._loading.set(true);
    this._error.set(null);

    return this.http.post<CouponSingleResponse>(this.baseUrl, payload).pipe(
      tap((response) => {
        this._coupons.update((current: Coupon[]) => [response.data, ...current]);
        this._loading.set(false);
      }),
      catchError((err) => {
        this._loading.set(false);
        return throwError(() => err);
      })
    );
  }

  /**
   * Alterna el estado operativo (activo / inactivo) de un cupón individual.
   */
  public toggleStatus(couponId: string | number): Observable<CouponSingleResponse> {
    return this.http.patch<CouponSingleResponse>(`${this.baseUrl}/${couponId}/toggle`, {}).pipe(
      tap((response) => {
        this._coupons.update((current: Coupon[]) =>
          current.map((item: Coupon) => (String(item.id) === String(couponId) ? response.data : item))
        );
      })
    );
  }

  /**
   * Inactiva masivamente una lista de cupones seleccionados en una única transacción.
   */
  public bulkRevoke(couponIds: (string | number)[]): Observable<BulkRevokeResponse> {
    return this.http.post<BulkRevokeResponse>(`${this.baseUrl}/bulk-revoke`, {
      coupon_ids: couponIds,
    }).pipe(
      tap(() => {
        const idSet = new Set(couponIds.map(String));
        this._coupons.update((current: Coupon[]) =>
          current.map((item: Coupon) =>
            idSet.has(String(item.id))
              ? { ...item, status: 'inactive', is_active: false }
              : item
          )
        );
      })
    );
  }

  /**
   * Restablece el mensaje de error del estado reactivo.
   */
  public clearError(): void {
    this._error.set(null);
  }
}