import { Injectable, inject, signal } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';
import { Observable, catchError, map, of, tap, throwError } from 'rxjs';
import {
  AdminPendingQuestionsCountResponse,
  AdminProductQuestionActionResponse,
  AdminProductQuestionCounts,
  AdminProductQuestionItem,
  AdminProductQuestionSla,
  AdminProductQuestionsResponse,
} from '../models/product-question-admin.model';
import { TenantCommunicationsSettings } from '../models/tenant-settings.model';

/**
 * Servicio administrativo para la Bandeja Unificada de Comunicaciones (Etapa 1: Q&A Público).
 * Mantiene sincronizado el contador de preguntas pendientes para el App Shell mediante Signals.
 */
@Injectable({
  providedIn: 'root',
})
export class ProductQuestionAdminService {
  private readonly http = inject(HttpClient);
  private readonly baseUrl = '/api/v1/admin/questions';

  private readonly _questions = signal<AdminProductQuestionItem[]>([]);
  private readonly _loading = signal<boolean>(false);
  private readonly _counts = signal<AdminProductQuestionCounts>({
    pending: 0,
    answered: 0,
    hidden: 0,
    total: 0,
  });
  private readonly _sla = signal<AdminProductQuestionSla | null>(null);
  private readonly _communications = signal<TenantCommunicationsSettings | null>(null);
  private readonly _pendingQuestionsCount = signal<number>(0);

  public readonly questions = this._questions.asReadonly();
  public readonly loading = this._loading.asReadonly();
  public readonly counts = this._counts.asReadonly();
  public readonly sla = this._sla.asReadonly();
  public readonly communications = this._communications.asReadonly();
  public readonly pendingQuestionsCount = this._pendingQuestionsCount.asReadonly();

  public fetchQuestions(
    status: string = 'all',
    search: string = '',
    page: number = 1,
    perPage: number = 20
  ): Observable<AdminProductQuestionsResponse> {
    this._loading.set(true);

    let params = new HttpParams()
      .set('status', status || 'all')
      .set('page', String(page))
      .set('per_page', String(perPage));

    const cleanSearch = search.trim();
    if (cleanSearch !== '') {
      params = params.set('search', cleanSearch);
    }

    return this.http.get<AdminProductQuestionsResponse>(this.baseUrl, { params }).pipe(
      tap((res) => {
        this._questions.set(Array.isArray(res?.data) ? res.data : []);
        if (res?.counts) {
          this._counts.set(res.counts);
          this._pendingQuestionsCount.set(Math.max(0, Number(res.counts.pending ?? 0)));
        }
        this._sla.set(res?.sla ?? null);
        this._communications.set(res?.communications ?? null);
        this._loading.set(false);
      }),
      catchError((err) => {
        this._loading.set(false);
        return throwError(() => err);
      })
    );
  }

  public refreshPendingCount(): Observable<number> {
    return this.http
      .get<AdminPendingQuestionsCountResponse>(`${this.baseUrl}/pending-count`)
      .pipe(
        map((res) => Math.max(0, Number(res?.data?.pending_count ?? 0))),
        tap((count) => this._pendingQuestionsCount.set(count)),
        catchError(() => of(this._pendingQuestionsCount()))
      );
  }

  public resetPendingCount(): void {
    this._pendingQuestionsCount.set(0);
  }

  public answerQuestion(
    questionId: string,
    answerText: string
  ): Observable<AdminProductQuestionActionResponse> {
    return this.http.patch<AdminProductQuestionActionResponse>(
      `${this.baseUrl}/${encodeURIComponent(questionId)}/answer`,
      { answer_text: answerText }
    );
  }

  public togglePin(questionId: string): Observable<AdminProductQuestionActionResponse> {
    return this.http.patch<AdminProductQuestionActionResponse>(
      `${this.baseUrl}/${encodeURIComponent(questionId)}/pin`,
      {}
    );
  }

  public updateVisibility(
    questionId: string,
    hidden: boolean
  ): Observable<AdminProductQuestionActionResponse> {
    return this.http.patch<AdminProductQuestionActionResponse>(
      `${this.baseUrl}/${encodeURIComponent(questionId)}/visibility`,
      { hidden }
    );
  }

  public deleteQuestion(questionId: string): Observable<AdminProductQuestionActionResponse> {
    return this.http.delete<AdminProductQuestionActionResponse>(
      `${this.baseUrl}/${encodeURIComponent(questionId)}`
    );
  }
}
