import { inject, Injectable, signal } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable, tap } from 'rxjs';
import { ApiResponse } from '../models/catalog.model';
import {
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
