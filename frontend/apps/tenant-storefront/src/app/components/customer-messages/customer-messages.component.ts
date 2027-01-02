import {
  Component,
  DestroyRef,
  OnInit,
  PLATFORM_ID,
  computed,
  inject,
  signal,
} from '@angular/core';
import { CommonModule, isPlatformBrowser } from '@angular/common';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { HttpErrorResponse } from '@angular/common/http';
import Swal from 'sweetalert2';
import {
  PrivateConversationItem,
  PrivateMessageItem,
} from '../../models/private-message.model';
import { PrivateMessagingClientService } from '../../services/private-messaging-client.service';
import { ProductQuestionClientService } from '../../services/product-question-client.service';
import { TenantConfigService } from '../../services/tenant-config.service';

const POLL_INTERVAL_MS = 8000;
const MAX_REPLY_LENGTH = 1500;

/**
 * Vista dedicada de Mensajería Privada para el comprador (/messages y /messages/:conversationId).
 * Por qué: soporta enlaces profundos desde WhatsApp/Correo, adjuntos privados de máx. 3 MB
 * y sondeo incremental por cursor (?after_id) gobernado por Page Visibility API sin WebSockets.
 */
@Component({
  selector: 'vm-customer-messages',
  standalone: true,
  imports: [CommonModule, RouterLink],
  templateUrl: './customer-messages.component.html',
  styleUrls: ['./customer-messages.component.scss'],
})
export class CustomerMessagesComponent implements OnInit {
  private readonly messagingClient = inject(PrivateMessagingClientService);
  private readonly sessionClient = inject(ProductQuestionClientService);
  private readonly tenantConfig = inject(TenantConfigService, { optional: true });
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly platformId = inject(PLATFORM_ID);
  private readonly destroyRef = inject(DestroyRef);

  public readonly maxLength = MAX_REPLY_LENGTH;

  public readonly isCheckingAuth = signal<boolean>(true);
  public readonly isAuthenticated = signal<boolean>(false);
  public readonly isLoadingList = signal<boolean>(false);
  public readonly isLoadingThread = signal<boolean>(false);
  public readonly isSending = signal<boolean>(false);
  public readonly featureBlockedMessage = signal<string | null>(null);
  public readonly loadError = signal<string | null>(null);

  public readonly conversations = signal<PrivateConversationItem[]>([]);
  public readonly selectedConversationId = signal<string | null>(null);
  public readonly activeConversation = signal<PrivateConversationItem | null>(null);
  public readonly messages = signal<PrivateMessageItem[]>([]);
  public readonly canReply = signal<boolean>(true);
  public readonly privateMessagingEnabled = signal<boolean>(true);

  public readonly replyBody = signal<string>('');
  public readonly selectedFile = signal<File | null>(null);
  public readonly previewUrl = signal<string | null>(null);
  public readonly formError = signal<string | null>(null);
  public readonly lightboxImageUrl = signal<string | null>(null);

  // Control del formulario para iniciar consulta general directa cuando el usuario aún no tiene hilos
  public readonly showNewGeneralComposer = signal<boolean>(false);

  private routeConversationId: string | null = null;
  private pollTimerId: ReturnType<typeof setInterval> | null = null;
  private isPollingInFlight = false;

  public readonly storeName = computed(() => this.tenantConfig?.storeName() || 'La tienda');
  public readonly trimmedReplyLength = computed(() => this.replyBody().trim().length);
  public readonly canSendReply = computed(
    () =>
      this.canReply() &&
      !this.isSending() &&
      this.trimmedReplyLength() <= MAX_REPLY_LENGTH &&
      (this.trimmedReplyLength() > 0 || this.selectedFile() !== null)
  );

  public ngOnInit(): void {
    this.route.paramMap.subscribe((params) => {
      const id = params.get('conversationId');
      this.routeConversationId = id;

      if (this.isAuthenticated()) {
        if (id && id !== this.selectedConversationId()) {
          this.selectConversation(id, false);
        } else if (!id) {
          this.selectedConversationId.set(null);
          this.activeConversation.set(null);
          this.messages.set([]);
          this.stopPolling();
        }
      }
    });

    this.verifySessionAndLoad();

    if (isPlatformBrowser(this.platformId)) {
      const onAuthChanged = (event: Event): void => {
        const custom = event as CustomEvent<{ authenticated?: boolean }>;
        const authNow = Boolean(custom.detail?.authenticated);
        this.isAuthenticated.set(authNow);
        this.isCheckingAuth.set(false);

        if (authNow) {
          this.loadConversations();
        } else {
          this.stopPolling();
          this.conversations.set([]);
          this.activeConversation.set(null);
          this.selectedConversationId.set(null);
          this.messages.set([]);
        }
      };

      const onVisibilityChange = (): void => {
        if (document.visibilityState === 'visible') {
          this.pollIncrementalMessages();
          this.startPollingIfEligible();
        } else {
          this.stopPolling();
        }
      };

      window.addEventListener('vitrina:auth-changed', onAuthChanged);
      document.addEventListener('visibilitychange', onVisibilityChange);

      this.destroyRef.onDestroy(() => {
        this.stopPolling();
        this.revokePreviewUrl();
        window.removeEventListener('vitrina:auth-changed', onAuthChanged);
        document.removeEventListener('visibilitychange', onVisibilityChange);
      });
    } else {
      this.destroyRef.onDestroy(() => {
        this.stopPolling();
        this.revokePreviewUrl();
      });
    }
  }

  public openLoginModal(): void {
    if (isPlatformBrowser(this.platformId)) {
      window.dispatchEvent(new CustomEvent('vitrina:open-login'));
    }
  }

  public selectConversation(conversationId: string, updateUrl = true): void {
    this.showNewGeneralComposer.set(false);
    this.selectedConversationId.set(conversationId);
    this.formError.set(null);

    if (updateUrl) {
      void this.router.navigate(['/messages', conversationId]);
    }

    this.loadThreadMessages(conversationId);
  }

  public backToListMobile(): void {
    this.stopPolling();
    this.selectedConversationId.set(null);
    this.activeConversation.set(null);
    this.messages.set([]);
    this.showNewGeneralComposer.set(false);
    void this.router.navigate(['/messages']);
  }

  public openNewGeneralChat(): void {
    this.stopPolling();
    this.selectedConversationId.set(null);
    this.activeConversation.set(null);
    this.messages.set([]);
    this.replyBody.set('');
    this.onRemoveAttachment();
    this.formError.set(null);
    this.showNewGeneralComposer.set(true);
  }

  public onReplyInput(event: Event): void {
    this.replyBody.set((event.target as HTMLTextAreaElement).value ?? '');
    this.formError.set(null);
  }

  public onFileSelected(event: Event): void {
    const inputEl = event.target as HTMLInputElement;
    const file = inputEl.files?.[0] ?? null;
    inputEl.value = '';

    if (!file) return;

    const validationError = this.messagingClient.validateAttachment(file);
    if (validationError) {
      this.formError.set(validationError);
      return;
    }

    this.formError.set(null);
    this.revokePreviewUrl();
    this.selectedFile.set(file);

    if (isPlatformBrowser(this.platformId)) {
      this.previewUrl.set(URL.createObjectURL(file));
    }
  }

  public onRemoveAttachment(): void {
    this.revokePreviewUrl();
    this.selectedFile.set(null);
  }

  public onSendMessage(event?: Event): void {
    event?.preventDefault();
    this.formError.set(null);

    if (this.trimmedReplyLength() === 0 && this.selectedFile() === null) {
      this.formError.set('Escribe un mensaje o adjunta una imagen.');
      return;
    }

    if (this.showNewGeneralComposer()) {
      this.sendNewGeneralMessage();
      return;
    }

    const convId = this.selectedConversationId();
    if (!convId || !this.canReply()) {
      return;
    }

    this.isSending.set(true);
    this.messagingClient
      .sendMessage(convId, this.replyBody().trim() || null, this.selectedFile())
      .subscribe({
        next: (res) => {
          this.isSending.set(false);
          this.replyBody.set('');
          this.onRemoveAttachment();

          if (res?.data?.message) {
            this.appendUniqueMessages([res.data.message]);
          }
          if (res?.data?.conversation) {
            this.upsertConversationInList(res.data.conversation);
            this.activeConversation.set(res.data.conversation);
          }
          this.scrollMessagesToBottom();
        },
        error: (err: HttpErrorResponse) => {
          this.isSending.set(false);
          this.handleSendError(err);
        },
      });
  }

  public openLightbox(url: string | null): void {
    if (url) {
      this.lightboxImageUrl.set(url);
    }
  }

  public closeLightbox(): void {
    this.lightboxImageUrl.set(null);
  }

  public getStatusLabel(status: string): string {
    switch (status) {
      case 'resolved':
        return 'Resuelta';
      case 'archived':
        return 'Archivada';
      default:
        return 'Abierta';
    }
  }

  public getContextLabel(conv: PrivateConversationItem): string {
    if (conv.context_type === 'product') {
      return conv.context_snapshot?.title || 'Consulta de producto';
    }
    if (conv.context_type === 'order') {
      return conv.context_snapshot?.title || 'Consulta sobre pedido';
    }
    return conv.context_snapshot?.title || 'Consulta directa';
  }

  public formatTimestamp(iso: string | null): string {
    if (!iso) return '';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return '';
    return new Intl.DateTimeFormat('es-VE', {
      day: '2-digit',
      month: 'short',
      hour: '2-digit',
      minute: '2-digit',
    }).format(d);
  }

  private sendNewGeneralMessage(): void {
    this.isSending.set(true);
    this.messagingClient
      .startConversation({
        contextType: 'general',
        body: this.replyBody().trim() || null,
        attachment: this.selectedFile(),
      })
      .subscribe({
        next: (res) => {
          this.isSending.set(false);
          this.replyBody.set('');
          this.onRemoveAttachment();
          this.showNewGeneralComposer.set(false);

          if (res?.data?.conversation) {
            this.upsertConversationInList(res.data.conversation);
            this.selectConversation(res.data.conversation.id, true);
          }
        },
        error: (err: HttpErrorResponse) => {
          this.isSending.set(false);
          this.handleSendError(err);
        },
      });
  }

  private verifySessionAndLoad(): void {
    this.isCheckingAuth.set(true);
    this.sessionClient.checkCustomerSession().subscribe({
      next: (res) => {
        const auth = Boolean(res?.authenticated && res?.user);
        this.isAuthenticated.set(auth);
        this.isCheckingAuth.set(false);

        if (auth) {
          this.loadConversations();
        }
      },
      error: () => {
        this.isAuthenticated.set(false);
        this.isCheckingAuth.set(false);
      },
    });
  }

  public loadConversations(): void {
    this.isLoadingList.set(true);
    this.loadError.set(null);
    this.featureBlockedMessage.set(null);

    this.messagingClient.listConversations(1, 30).subscribe({
      next: (res) => {
        this.isLoadingList.set(false);
        const list = res?.data ?? [];
        this.conversations.set(list);
        this.privateMessagingEnabled.set(Boolean(res?.capabilities?.private_messaging_enabled ?? true));

        const targetId = this.routeConversationId;
        if (targetId) {
          this.selectConversation(targetId, false);
        } else if (list.length > 0 && isPlatformBrowser(this.platformId) && window.innerWidth >= 768) {
          this.selectConversation(list[0].id, false);
        }
      },
      error: (err: HttpErrorResponse) => {
        this.isLoadingList.set(false);
        if (err.status === 401) {
          this.isAuthenticated.set(false);
          return;
        }
        if (err.status === 403) {
          this.featureBlockedMessage.set(
            err.error?.message || 'Esta tienda no tiene habilitada la mensajería privada en su plan actual.'
          );
          return;
        }
        this.loadError.set('No pudimos cargar tus conversaciones en este momento.');
      },
    });
  }

  private loadThreadMessages(conversationId: string): void {
    this.stopPolling();
    this.isLoadingThread.set(true);
    this.loadError.set(null);

    this.messagingClient.getMessages(conversationId, null, 80).subscribe({
      next: (res) => {
        this.isLoadingThread.set(false);
        const data = res?.data;
        if (data) {
          this.activeConversation.set(data.conversation);
          this.messages.set(data.messages ?? []);
          this.canReply.set(Boolean(data.capabilities?.can_reply ?? true));
          this.upsertConversationInList(data.conversation);
          this.recalculateGlobalUnread();
        }
        this.scrollMessagesToBottom();
        this.startPollingIfEligible();
      },
      error: (err: HttpErrorResponse) => {
        this.isLoadingThread.set(false);
        if (err.status === 404) {
          this.loadError.set('No encontramos esa conversación en tu cuenta.');
          return;
        }
        this.loadError.set('No fue posible abrir el historial de mensajes.');
      },
    });
  }

  private startPollingIfEligible(): void {
    if (!isPlatformBrowser(this.platformId)) return;
    if (this.pollTimerId !== null) return;
    if (!this.selectedConversationId() || document.visibilityState !== 'visible') return;

    this.pollTimerId = setInterval(() => {
      if (document.visibilityState === 'visible') {
        this.pollIncrementalMessages();
      }
    }, POLL_INTERVAL_MS);
  }

  private stopPolling(): void {
    if (this.pollTimerId !== null) {
      clearInterval(this.pollTimerId);
      this.pollTimerId = null;
    }
  }

  private pollIncrementalMessages(): void {
    const convId = this.selectedConversationId();
    if (!convId || !this.isAuthenticated() || this.isPollingInFlight) {
      return;
    }

    const currentMsgs = this.messages();
    const lastId = currentMsgs.length > 0 ? currentMsgs[currentMsgs.length - 1].id : null;
    this.isPollingInFlight = true;

    this.messagingClient.getMessages(convId, lastId, 50).subscribe({
      next: (res) => {
        this.isPollingInFlight = false;
        const data = res?.data;
        if (!data) return;

        this.activeConversation.set(data.conversation);
        this.canReply.set(Boolean(data.capabilities?.can_reply ?? this.canReply()));
        this.upsertConversationInList(data.conversation);

        if (Array.isArray(data.messages) && data.messages.length > 0) {
          this.appendUniqueMessages(data.messages);
          this.scrollMessagesToBottom();
        }
        this.recalculateGlobalUnread();
      },
      error: () => {
        this.isPollingInFlight = false;
      },
    });
  }

  private appendUniqueMessages(incoming: PrivateMessageItem[]): void {
    const existingIds = new Set(this.messages().map((m) => m.id));
    const unique = incoming.filter((m) => !existingIds.has(m.id));
    if (unique.length > 0) {
      this.messages.update((curr) => [...curr, ...unique]);
    }
  }

  private upsertConversationInList(conv: PrivateConversationItem): void {
    this.conversations.update((list) => {
      const filtered = list.filter((c) => c.id !== conv.id);
      return [conv, ...filtered].sort((a, b) => {
        const ta = a.last_message_at ? Date.parse(a.last_message_at) : 0;
        const tb = b.last_message_at ? Date.parse(b.last_message_at) : 0;
        return tb - ta;
      });
    });
  }

  private recalculateGlobalUnread(): void {
    const total = this.conversations().reduce((acc, c) => acc + (c.unread_customer_count || 0), 0);
    this.messagingClient.unreadCount.set(total);
  }

  private handleSendError(err: HttpErrorResponse): void {
    if (err.status === 401) {
      this.isAuthenticated.set(false);
      this.openLoginModal();
      return;
    }

    if (err.status === 403) {
      this.canReply.set(false);
      this.formError.set(
        err.error?.message || 'El comercio ha pausado temporalmente los mensajes privados.'
      );
      return;
    }

    if (err.status === 429) {
      const retryAfter = Number(err.error?.retry_after ?? 60);
      void Swal.fire({
        icon: 'warning',
        title: 'Demasiados mensajes seguidos',
        text: `Por seguridad antispam espera ${retryAfter} segundos antes de enviar otro mensaje.`,
        confirmButtonText: 'Entendido',
      });
      return;
    }

    const msg =
      err.error?.errors?.attachment?.[0] ||
      err.error?.errors?.body?.[0] ||
      err.error?.errors?.conversation?.[0] ||
      err.error?.message ||
      'No se pudo enviar tu mensaje. Intenta nuevamente.';
    this.formError.set(msg);
  }

  private scrollMessagesToBottom(): void {
    if (!isPlatformBrowser(this.platformId)) return;
    setTimeout(() => {
      const el = document.getElementById('customer-chat-scroll-end');
      el?.scrollIntoView({ behavior: 'smooth', block: 'end' });
    }, 50);
  }

  private revokePreviewUrl(): void {
    const url = this.previewUrl();
    if (url && isPlatformBrowser(this.platformId)) {
      URL.revokeObjectURL(url);
    }
    this.previewUrl.set(null);
  }
}
