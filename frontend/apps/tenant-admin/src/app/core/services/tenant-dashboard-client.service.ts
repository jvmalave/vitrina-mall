import { inject, Injectable } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';
import { Observable, map } from 'rxjs';
import { DashboardSummary, DashboardSummaryResponse } from '../models/dashboard.model';

export type DashboardPeriodOption = 'today' | 'week' | 'month' | 'all' | 'custom';

@Injectable({
  providedIn: 'root'
})
export class TenantDashboardClientService {
  private readonly http = inject(HttpClient);
  private readonly apiUrl = '/api/v1/admin/dashboard/summary';

  /**
   * Obtiene el resumen financiero y operativo acotado al período seleccionado.
   */
  getSummary(
    period: DashboardPeriodOption = 'all',
    fromDate?: string,
    toDate?: string
  ): Observable<DashboardSummary> {
    let params = new HttpParams().set('period', period);
    if (period === 'custom' && fromDate && toDate) {
      params = params.set('from', fromDate).set('to', toDate);
    }

    return this.http.get<DashboardSummaryResponse>(this.apiUrl, { params }).pipe(
      map(response => response.data)
    );
  }
}
