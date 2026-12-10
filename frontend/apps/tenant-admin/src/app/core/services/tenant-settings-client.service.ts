import { computed, inject, Injectable, signal } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable, tap } from 'rxjs';
import { ApiResponse } from '../models/catalog.model';
import {
  AvailableTaxRateItem,
  TenantAdminSettingsDTO,
  UpdateTenantSettingsPayload,
} from '../models/tenant-settings.model';

@Injectable({
  providedIn: 'root',
})
export class TenantSettingsClientService {
  private readonly http = inject(HttpClient);
  private readonly adminEndpoint = '/api/v1/admin/settings';

  readonly settingsState = signal<TenantAdminSettingsDTO | null>(null);
  readonly isLoading = signal<boolean>(false);

  private readonly defaultTaxRates: AvailableTaxRateItem[] = [
    { id: 1, code: 'EXEMPT', name: 'Exento (E)', rate: '0.00', is_default: false, is_system: true, is_active: true, effective_from: '2026-01-01' },
    { id: 2, code: 'REDUCED', name: 'Alícuota Reducida', rate: '8.00', is_default: false, is_system: false, is_active: true, effective_from: '2026-01-01' },
    { id: 3, code: 'GENERAL', name: 'Alícuota General', rate: '16.00', is_default: true, is_system: false, is_active: true, effective_from: '2026-01-01' },
    { id: 4, code: 'LUXURY', name: 'Alícuota Adicional Suntuaria', rate: '31.00', is_default: false, is_system: false, is_active: true, effective_from: '2026-01-01' },
  ];

  readonly availableTaxRates = computed<AvailableTaxRateItem[]>(() => {
    const rates = this.settingsState()?.financial?.available_tax_rates;
    return rates && rates.length > 0 ? rates : this.defaultTaxRates;
  });

  ensureTaxRatesLoaded(): void {
    if (!this.settingsState() && !this.isLoading()) {
      this.getAdminSettings().subscribe({ error: () => {} });
    }
  }

  getAdminSettings(): Observable<ApiResponse<TenantAdminSettingsDTO>> {
    this.isLoading.set(true);
    return this.http.get<ApiResponse<TenantAdminSettingsDTO>>(this.adminEndpoint).pipe(
      tap({
        next: (res) => {
          if (res?.data) {
            this.settingsState.set(res.data);
          }
          this.isLoading.set(false);
        },
        error: () => this.isLoading.set(false),
      })
    );
  }

  updateAdminSettings(
    payload: UpdateTenantSettingsPayload
  ): Observable<ApiResponse<TenantAdminSettingsDTO>> {
    return this.http.put<ApiResponse<TenantAdminSettingsDTO>>(this.adminEndpoint, payload).pipe(
      tap((res) => {
        if (res?.data) {
          this.settingsState.set(res.data);
        }
      })
    );
  }

  uploadBrandingMedia(
    type: 'logo' | 'banner',
    file: File
  ): Observable<ApiResponse<{ type: string; url: string; settings: TenantAdminSettingsDTO }>> {
    const formData = new FormData();
    formData.append('type', type);
    formData.append('file', file);

    return this.http
      .post<ApiResponse<{ type: string; url: string; settings: TenantAdminSettingsDTO }>>(
        `${this.adminEndpoint}/media`,
        formData
      )
      .pipe(
        tap((res) => {
          if (res?.data?.settings) {
            this.settingsState.set(res.data.settings);
          }
        })
      );
  }
}
