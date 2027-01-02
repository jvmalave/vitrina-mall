import { Injectable, inject, signal } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';
import { Observable, tap } from 'rxjs';
import {
  ConversationContextType,
  CustomerConversationsListResponse,
  CustomerUnreadCountResponse,
  PrivateConversationItem,
  SendMessageResponse,
  StartConversationResponse,
  ThreadMessagesResponse,
} from '../models/private-message.model';

export const MAX_ATTACHMENT_BYTES = 3 * 1024 * 1024; // 3 MB exactos
export const ALLOWED_ATTACHMENT_MIMES = ['image/jpeg', 'image/png', 'image/webp'] as const;

export interface StartConversationPayload {
  contextType: ConversationContextType;
  productId?: string;
  orderId?: string;
  body?: string | null;
  attachment?: File | null;
}

/**
 * Cliente HTTP del Storefront para Mensajería Privada Contextual (Etapa 2).
 * Por qué: centraliza el envío de la cookie HttpOnly `vitrina_customer_jwt`, la construcción
 * segura de FormData para adjuntos de 3 MB y el contador reactivo compartido con el App Shell.
 */
@Injectable({
  providedIn: 'root',
})
export class PrivateMessagingClientService {
  private readonly http = inject(HttpClient);

  // Contador global de mensajes sin leer para el badge en header (desktop) y bottom-nav (móvil)
  public readonly unreadCount = signal<number>(0);

  /**
   * Valida formato MIME y tope de 3 MB en cliente antes de subir la imagen al servidor.
   */
  public validateAttachment(file: File | null): string | null {
    if (!file) {
      return null;
    }

    if (!ALLOWED_ATTACHMENT_MIMES.includes(file.type as (typeof ALLOWED_ATTACHMENT_MIMES)[number])) {
      return 'Solo se permiten imágenes en formato JPG, PNG o WebP.';
    }

    if (file.size > MAX_ATTACHMENT_BYTES) {
      return 'La imagen adjunta supera el tamaño máximo permitido de 3 MB.';
    }

    return null;
  }

  public listConversations(page = 1, perPage = 20): Observable<CustomerConversationsListResponse> {
    const params = new HttpParams()
      .set('page', String(page))
      .set('per_page', String(perPage));

    return this.http
      .get<CustomerConversationsListResponse>('/api/v1/conversations', {
        params,
        withCredentials: true,
      })
      .pipe(
        tap((res) => {
          if (typeof res?.unread_total === 'number') {
            this.unreadCount.set(Math.max(0, res.unread_total));
          }
        })
      );
  }

  public refreshUnreadCount(): Observable<CustomerUnreadCountResponse> {
    return this.http
      .get<CustomerUnreadCountResponse>('/api/v1/conversations/unread-count', {
        withCredentials: true,
      })
      .pipe(
        tap((res) => {
          const count = Number(res?.data?.unread_count ?? 0);
          this.unreadCount.set(Number.isFinite(count) ? Math.max(0, count) : 0);
        })
      );
  }

  public resetUnreadCount(): void {
    this.unreadCount.set(0);
  }

  public startConversation(payload: StartConversationPayload): Observable<StartConversationResponse> {
    const formData = new FormData();
    formData.append('context_type', payload.contextType);

    if (payload.productId) {
      formData.append('product_id', payload.productId);
    }

    if (payload.orderId) {
      formData.append('order_id', payload.orderId);
    }

    const cleanBody = (payload.body ?? '').trim();
    if (cleanBody.length > 0) {
      formData.append('body', cleanBody);
    }

    if (payload.attachment) {
      formData.append('attachment', payload.attachment, payload.attachment.name);
    }

    return this.http.post<StartConversationResponse>('/api/v1/conversations/start', formData, {
      withCredentials: true,
    });
  }

  public getMessages(
    conversationId: string,
    afterId?: string | null,
    limit = 50
  ): Observable<ThreadMessagesResponse> {
    let params = new HttpParams().set('limit', String(limit));
    if (afterId && afterId.trim().length > 0) {
      params = params.set('after_id', afterId.trim());
    }

    return this.http.get<ThreadMessagesResponse>(
      `/api/v1/conversations/${encodeURIComponent(conversationId)}/messages`,
      { params, withCredentials: true }
    );
  }

  public sendMessage(
    conversationId: string,
    body: string | null,
    attachment: File | null = null
  ): Observable<SendMessageResponse> {
    const formData = new FormData();
    const cleanBody = (body ?? '').trim();

    if (cleanBody.length > 0) {
      formData.append('body', cleanBody);
    }

    if (attachment) {
      formData.append('attachment', attachment, attachment.name);
    }

    return this.http.post<SendMessageResponse>(
      `/api/v1/conversations/${encodeURIComponent(conversationId)}/messages`,
      formData,
      { withCredentials: true }
    );
  }

  public markRead(conversationId: string): Observable<{ status: 'success'; data: PrivateConversationItem }> {
    return this.http.patch<{ status: 'success'; data: PrivateConversationItem }>(
      `/api/v1/conversations/${encodeURIComponent(conversationId)}/read`,
      {},
      { withCredentials: true }
    );
  }
}
