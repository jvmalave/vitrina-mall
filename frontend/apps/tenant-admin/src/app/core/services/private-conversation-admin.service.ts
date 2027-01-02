import { Injectable, computed, inject, signal } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';
import { Observable, catchError, map, of, tap, throwError } from 'rxjs';
import {
  AdminConversationStatus,
  AdminPrivateConversationCounts,
  AdminPrivateConversationItem,
  AdminPrivateConversationsResponse,
  AdminSendPrivateMessageResponse,
  AdminThreadMessagesResponse,
  AdminUnreadSummary,
  AdminUnreadSummaryResponse,
  AdminUpdateConversationStatusResponse,
} from '../models/private-conversation-admin.model';

export const ADMIN_MAX_ATTACHMENT_BYTES = 3 * 1024 * 1024; // 3 MB exactos
export const ADMIN_ALLOWED_ATTACHMENT_MIMES = ['image/jpeg', 'image/png', 'image/webp'] as const;

/**
 * Servicio administrativo para Mensajería Privada Contextual (Etapa 2).
 * Centraliza listado, sondeo incremental por cursor (?after_id), envío con adjunto
 * opcional de máx. 3 MB y el resumen consolidado de atención pendiente del App Shell.
 */
@Injectable({
  providedIn: 'root',
})
export class PrivateConversationAdminService {
  private readonly http = inject(HttpClient);
  private readonly baseUrl = '/api/v1/admin/conversations';

  private readonly _conversations = signal<AdminPrivateConversationItem[]>([]);
  private readonly _loading = signal<boolean>(false);
  private readonly _counts = signal<AdminPrivateConversationCounts>({
    open: 0,
    unread: 0,
    resolved: 0,
    archived: 0,
    total: 0,
  });
  private readonly _unreadSummary = signal<AdminUnreadSummary>({
    pending_questions_count: 0,
    unread_conversations_count: 0,
    unread_messages_count: 0,
    total_attention_count: 0,
  });

  public readonly conversations = this._conversations.asReadonly();
  public readonly loading = this._loading.asReadonly();
  public readonly counts = this._counts.asReadonly();
  public readonly unreadSummary = this._unreadSummary.asReadonly();

  public readonly unreadConversationsCount = computed(
    () => this._unreadSummary().unread_conversations_count
  );
  public readonly totalAttentionCount = computed(
    () => this._unreadSummary().total_attention_count
  );

  public validateAttachment(file: File | null): string | null {
    if (!file) {
      return null;
    }

    if (
      !ADMIN_ALLOWED_ATTACHMENT_MIMES.includes(
        file.type as (typeof ADMIN_ALLOWED_ATTACHMENT_MIMES)[number]
      )
    ) {
      return 'Solo se permiten imágenes en formato JPG, PNG o WebP.';
    }

    if (file.size > ADMIN_MAX_ATTACHMENT_BYTES) {
      return 'La imagen adjunta supera el tamaño máximo permitido de 3 MB.';
    }

    return null;
  }

  public fetchConversations(
    status: string = 'all',
    search: string = '',
    onlyUnread: boolean = false,
    page: number = 1,
    perPage: number = 20
  ): Observable<AdminPrivateConversationsResponse> {
    this._loading.set(true);

    let params = new HttpParams()
      .set('status', status || 'all')
      .set('page', String(page))
      .set('per_page', String(perPage));

    if (onlyUnread) {
      params = params.set('unread', 'true');
    }

    const cleanSearch = search.trim();
    if (cleanSearch !== '') {
      params = params.set('search', cleanSearch);
    }

    return this.http
      .get<AdminPrivateConversationsResponse>(this.baseUrl, {
        params,
        withCredentials: true,
      })
      .pipe(
        tap((res) => {
          this._conversations.set(Array.isArray(res?.data) ? res.data : []);
          if (res?.counts) {
            this._counts.set(res.counts);
            this._unreadSummary.update((curr) => ({
              ...curr,
              unread_conversations_count: Math.max(0, Number(res.counts.unread ?? 0)),
              total_attention_count:
                curr.pending_questions_count + Math.max(0, Number(res.counts.unread ?? 0)),
            }));
          }
          this._loading.set(false);
        }),
        catchError((err) => {
          this._loading.set(false);
          return throwError(() => err);
        })
      );
  }

  public refreshUnreadSummary(): Observable<AdminUnreadSummary> {
    return this.http
      .get<AdminUnreadSummaryResponse>(`${this.baseUrl}/unread-summary`, {
        withCredentials: true,
      })
      .pipe(
        map((res) => ({
          pending_questions_count: Math.max(0, Number(res?.data?.pending_questions_count ?? 0)),
          unread_conversations_count: Math.max(
            0,
            Number(res?.data?.unread_conversations_count ?? 0)
          ),
          unread_messages_count: Math.max(0, Number(res?.data?.unread_messages_count ?? 0)),
          total_attention_count: Math.max(0, Number(res?.data?.total_attention_count ?? 0)),
        })),
        tap((summary) => this._unreadSummary.set(summary)),
        catchError(() => of(this._unreadSummary()))
      );
  }

  public resetUnreadSummary(): void {
    this._unreadSummary.set({
      pending_questions_count: 0,
      unread_conversations_count: 0,
      unread_messages_count: 0,
      total_attention_count: 0,
    });
  }

  public fetchMessages(
    conversationId: string,
    afterId?: string | null,
    limit: number = 50
  ): Observable<AdminThreadMessagesResponse> {
    let params = new HttpParams().set('limit', String(limit));
    if (afterId && afterId.trim().length > 0) {
      params = params.set('after_id', afterId.trim());
    }

    return this.http.get<AdminThreadMessagesResponse>(
      `${this.baseUrl}/${encodeURIComponent(conversationId)}/messages`,
      { params, withCredentials: true }
    );
  }

  public sendMessage(
    conversationId: string,
    body: string | null,
    attachment: File | null = null,
    isAiAssisted = false
  ): Observable<AdminSendPrivateMessageResponse> {
    const formData = new FormData();
    const cleanBody = (body ?? '').trim();

    if (cleanBody.length > 0) {
      formData.append('body', cleanBody);
    }

    if (attachment) {
      formData.append('attachment', attachment, attachment.name);
    }

    if (isAiAssisted) {
      formData.append('is_ai_assisted', '1');
    }

    return this.http.post<AdminSendPrivateMessageResponse>(
      `${this.baseUrl}/${encodeURIComponent(conversationId)}/messages`,
      formData,
      { withCredentials: true }
    );
  }

  public updateStatus(
    conversationId: string,
    status: AdminConversationStatus
  ): Observable<AdminUpdateConversationStatusResponse> {
    return this.http.patch<AdminUpdateConversationStatusResponse>(
      `${this.baseUrl}/${encodeURIComponent(conversationId)}/status`,
      { status },
      { withCredentials: true }
    );
  }

  public upsertLocalConversation(updated: AdminPrivateConversationItem): void {
    this._conversations.update((list) => {
      const others = list.filter((c) => c.id !== updated.id);
      return [updated, ...others].sort((a, b) => {
        const ta = a.last_message_at ? Date.parse(a.last_message_at) : 0;
        const tb = b.last_message_at ? Date.parse(b.last_message_at) : 0;
        return tb - ta;
      });
    });
  }
}
