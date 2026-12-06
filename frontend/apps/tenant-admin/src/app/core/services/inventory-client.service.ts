import { Injectable, inject } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';
import { Observable } from 'rxjs';
import {
  BatchInventoryResponse,
  BatchInventoryUpdatePayload,
  InventoryListResponse,
} from '../models/inventory.model';

@Injectable({
  providedIn: 'root',
})
export class InventoryClientService {
  private readonly http = inject(HttpClient);
  private readonly apiUrl = '/api/v1/admin/inventory';

  /**
   * Obtiene la matriz de variantes con existencias y umbrales dinámicos.
   */
  getInventory(search: string = '', lowStockOnly: boolean = false): Observable<InventoryListResponse> {
    let params = new HttpParams();
    if (search.trim()) {
      params = params.set('search', search.trim());
    }
    if (lowStockOnly) {
      params = params.set('low_stock_only', 'true');
    }

    return this.http.get<InventoryListResponse>(this.apiUrl, { params });
  }

  /**
   * Envía la actualización reactiva en lote (Batch API) de variantes modificadas.
   */
  updateBatch(payload: BatchInventoryUpdatePayload): Observable<BatchInventoryResponse> {
    return this.http.patch<BatchInventoryResponse>(this.apiUrl, payload);
  }
}