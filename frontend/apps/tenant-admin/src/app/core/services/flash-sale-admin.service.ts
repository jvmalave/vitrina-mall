import { Injectable, inject, signal } from '@angular/core';
import { HttpClient, HttpHeaders } from '@angular/common/http';
import { Observable, tap, catchError, throwError } from 'rxjs';
import {
  FlashSaleVariant,
  CreateFlashSalePayload,
  CreateBatchFlashSalePayload,
  FlashSaleResponse,
  SelectorProduct,
} from '../models/flash-sale.model';

@Injectable({
  providedIn: 'root',
})
export class FlashSaleAdminService {
  private readonly http = inject(HttpClient);
  private readonly baseUrl = '/api/v1/admin/flash-sales';

  private readonly _flashSales = signal<FlashSaleVariant[]>([]);
  private readonly _selectorProducts = signal<SelectorProduct[]>([]);
  private readonly _loading = signal<boolean>(false);
  private readonly _error = signal<string | null>(null);

  public readonly flashSales = this._flashSales.asReadonly();
  public readonly selectorProducts = this._selectorProducts.asReadonly();
  public readonly loading = this._loading.asReadonly();
  public readonly error = this._error.asReadonly();

  private getAuthHeaders(): HttpHeaders {
    let headers = new HttpHeaders();
    if (typeof window !== 'undefined' && window.localStorage) {
      const token = localStorage.getItem('saas_tenant_admin_jwt');
      if (token) {
        headers = headers.set('Authorization', `Bearer ${token}`);
      }
    }
    return headers;
  }

  public fetchFlashSales(): Observable<{ status: string; data: FlashSaleVariant[] }> {
    this._loading.set(true);
    this._error.set(null);

    return this.http
      .get<{ status: string; data: FlashSaleVariant[] }>(this.baseUrl, {
        headers: this.getAuthHeaders(),
      })
      .pipe(
        tap((res) => {
          this._flashSales.set(res.data);
          this._loading.set(false);
        }),
        catchError((err) => {
          this._error.set(err.error?.message || 'Error al cargar ventas flash.');
          this._loading.set(false);
          return throwError(() => err);
        })
      );
  }

  public fetchSelectorProducts(): Observable<{ status: string; data: SelectorProduct[] }> {
    return this.http
      .get<{ status: string; data: SelectorProduct[] }>(`${this.baseUrl}/selector-products`, {
        headers: this.getAuthHeaders(),
      })
      .pipe(
        tap((res) => {
          this._selectorProducts.set(res.data);
        }),
        catchError((err) => {
          return throwError(() => err);
        })
      );
  }

  public createFlashSale(payload: CreateFlashSalePayload): Observable<FlashSaleResponse> {
    this._loading.set(true);
    return this.http
      .post<FlashSaleResponse>(this.baseUrl, payload, {
        headers: this.getAuthHeaders(),
      })
      .pipe(
        tap(() => {
          this.fetchFlashSales().subscribe();
          this.fetchSelectorProducts().subscribe();
        }),
        catchError((err) => {
          this._loading.set(false);
          return throwError(() => err);
        })
      );
  }

  public createBatchFlashSale(payload: CreateBatchFlashSalePayload): Observable<FlashSaleResponse> {
    this._loading.set(true);
    return this.http
      .post<FlashSaleResponse>(`${this.baseUrl}/batch`, payload, {
        headers: this.getAuthHeaders(),
      })
      .pipe(
        tap(() => {
          this.fetchFlashSales().subscribe();
          this.fetchSelectorProducts().subscribe();
        }),
        catchError((err) => {
          this._loading.set(false);
          return throwError(() => err);
        })
      );
  }

  public removeFlashSale(variantId: number): Observable<FlashSaleResponse> {
    this._loading.set(true);
    return this.http
      .delete<FlashSaleResponse>(`${this.baseUrl}/${variantId}`, {
        headers: this.getAuthHeaders(),
      })
      .pipe(
        tap(() => {
          this._flashSales.update((list) => list.filter((item) => item.id !== variantId));
          this._loading.set(false);
          this.fetchSelectorProducts().subscribe();
        }),
        catchError((err) => {
          this._loading.set(false);
          return throwError(() => err);
        })
      );
  }

  /**
   * Revoca masivamente un conjunto de ofertas flash activas mediante el endpoint batch-revoke.
   */
  public revokeBatchFlashSales(variantIds: number[]): Observable<FlashSaleResponse> {
    this._loading.set(true);
    return this.http
      .post<FlashSaleResponse>(
        `${this.baseUrl}/batch-revoke`,
        { variant_ids: variantIds },
        { headers: this.getAuthHeaders() }
      )
      .pipe(
        tap(() => {
          this._flashSales.update((list) => list.filter((item) => !variantIds.includes(item.id)));
          this._loading.set(false);
          this.fetchSelectorProducts().subscribe();
        }),
        catchError((err) => {
          this._loading.set(false);
          return throwError(() => err);
        })
      );
  }
}