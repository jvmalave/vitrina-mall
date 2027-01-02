import { Injectable, inject, signal } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';
import { Observable, catchError, tap, throwError } from 'rxjs';
import {
  AdminQuickReplyActionResponse,
  AdminQuickReplyListResponse,
  AdminQuickReplyScope,
  AdminQuickReplyTemplate,
  UpsertQuickReplyPayload,
} from '../models/private-conversation-admin.model';

/**
 * Administra el catálogo configurable de respuestas rápidas del comercio (Plan Crecimiento+).
 * Alimenta tanto Preguntas Públicas (Etapa 1) como Mensajes Privados (Etapa 2).
 */
@Injectable({
  providedIn: 'root',
})
export class QuickReplyTemplateAdminService {
  private readonly http = inject(HttpClient);
  private readonly baseUrl = '/api/v1/admin/quick-replies';

  private readonly _templates = signal<AdminQuickReplyTemplate[]>([]);
  private readonly _loading = signal<boolean>(false);
  private readonly _maxAllowed = signal<number>(20);

  public readonly templates = this._templates.asReadonly();
  public readonly loading = this._loading.asReadonly();
  public readonly maxAllowed = this._maxAllowed.asReadonly();

  public fetchTemplates(
    channel?: AdminQuickReplyScope,
    includeInactive: boolean = false
  ): Observable<AdminQuickReplyListResponse> {
    this._loading.set(true);

    let params = new HttpParams();
    if (channel) {
      params = params.set('channel', channel);
    }
    if (includeInactive) {
      params = params.set('include_inactive', 'true');
    }

    return this.http
      .get<AdminQuickReplyListResponse>(this.baseUrl, {
        params,
        withCredentials: true,
      })
      .pipe(
        tap((res) => {
          this._templates.set(Array.isArray(res?.data) ? res.data : []);
          if (typeof res?.meta?.max_allowed === 'number') {
            this._maxAllowed.set(res.meta.max_allowed);
          }
          this._loading.set(false);
        }),
        catchError((err) => {
          this._loading.set(false);
          return throwError(() => err);
        })
      );
  }

  public createTemplate(
    payload: UpsertQuickReplyPayload
  ): Observable<AdminQuickReplyActionResponse> {
    return this.http.post<AdminQuickReplyActionResponse>(this.baseUrl, payload, {
      withCredentials: true,
    });
  }

  public updateTemplate(
    templateId: string,
    payload: Partial<UpsertQuickReplyPayload>
  ): Observable<AdminQuickReplyActionResponse> {
    return this.http.put<AdminQuickReplyActionResponse>(
      `${this.baseUrl}/${encodeURIComponent(templateId)}`,
      payload,
      { withCredentials: true }
    );
  }

  public deleteTemplate(templateId: string): Observable<AdminQuickReplyActionResponse> {
    return this.http.delete<AdminQuickReplyActionResponse>(
      `${this.baseUrl}/${encodeURIComponent(templateId)}`,
      { withCredentials: true }
    );
  }

  public reset(): void {
    this._templates.set([]);
  }
}
