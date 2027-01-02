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
import { AuthClientService } from '../../core/services/auth-client.service';
import { ProductQuestionAdminService } from '../../core/services/product-question-admin.service';
import { PrivateConversationAdminService } from '../../core/services/private-conversation-admin.service';
import { QuickReplyTemplateAdminService } from '../../core/services/quick-reply-template-admin.service';
import { AiReplyTone, CommunicationsAiAdminService } from '../../core/services/communications-ai-admin.service';
import {
  AdminProductQuestionItem,
  AdminProductQuestionStatus,
} from '../../core/models/product-question-admin.model';
import {
  AdminConversationStatus,
  AdminPrivateConversationItem,
  AdminPrivateMessageItem,
  AdminQuickReplyTemplate,
} from '../../core/models/private-conversation-admin.model';
import { QuickRepliesModalComponent } from './quick-replies-modal/quick-replies-modal.component';

const ADMIN_POLL_INTERVAL_MS = 8000;
const MAX_MESSAGE_LENGTH = 1500;

@Component({
  selector: 'app-communications-inbox',
  standalone: true,
  imports: [CommonModule, RouterLink, QuickRepliesModalComponent],
  templateUrl: './communications-inbox.component.html',
  styleUrls: ['./communications-inbox.component.scss'],
})
export class CommunicationsInboxComponent implements OnInit {
  public readonly questionService = inject(ProductQuestionAdminService);
  public readonly conversationService = inject(PrivateConversationAdminService);
  public readonly quickReplyService = inject(QuickReplyTemplateAdminService);
  public readonly aiService = inject(CommunicationsAiAdminService);
  public readonly authService = inject(AuthClientService);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly platformId = inject(PLATFORM_ID);
  private readonly destroyRef = inject(DestroyRef);

  public readonly maxMessageLength = MAX_MESSAGE_LENGTH;

  public readonly activeTab = signal<'public_qa' | 'private_messages'>('public_qa');

  // --- Estado Pestaña 1: Preguntas Públicas (Q&A) ---
  public readonly statusFilter = signal<'all' | AdminProductQuestionStatus>('all');
  public readonly searchQuery = signal<string>('');
  public readonly currentPage = signal<number>(1);
  public readonly lastPage = signal<number>(1);
  public readonly totalRecords = signal<number>(0);
  public readonly loadError = signal<string | null>(null);

  public readonly replyingQuestionId = signal<string | null>(null);
  public readonly replyDraft = signal<string>('');
  public readonly isSavingReply = signal<boolean>(false);
  public readonly busyQuestionId = signal<string | null>(null);

  // --- Estado Pestaña 2: Mensajería Privada Contextual (Master-Detail) ---
  public readonly privateStatusFilter = signal<'all' | 'unread' | AdminConversationStatus>('all');
  public readonly privateSearchQuery = signal<string>('');
  public readonly privateLoadError = signal<string | null>(null);
  public readonly selectedConversationId = signal<string | null>(null);
  public readonly activeConversation = signal<AdminPrivateConversationItem | null>(null);
  public readonly threadMessages = signal<AdminPrivateMessageItem[]>([]);
  public readonly isLoadingThread = signal<boolean>(false);
  public readonly threadError = signal<string | null>(null);

  public readonly privateReplyDraft = signal<string>('');
  public readonly privateSelectedFile = signal<File | null>(null);
  public readonly privatePreviewUrl = signal<string | null>(null);
  public readonly privateFormError = signal<string | null>(null);
  public readonly isSendingPrivate = signal<boolean>(false);
  public readonly isUpdatingStatus = signal<boolean>(false);
  public readonly lightboxImageUrl = signal<string | null>(null);

  // --- Estado Etapa 3: Asistente de Respuestas con IA (Plan Consolidado) ---
  public readonly aiTone = signal<AiReplyTone>('friendly');
  public readonly isGeneratingQaAi = signal<boolean>(false);
  public readonly isGeneratingPrivateAi = signal<boolean>(false);
  public readonly qaAiConfidenceNote = signal<string | null>(null);
  public readonly privateAiConfidenceNote = signal<string | null>(null);
  public readonly privateDraftAiAssisted = signal<boolean>(false);
  public readonly aiError = signal<string | null>(null);

  // --- Modal CRUD de Respuestas Rápidas ---
  public readonly isQuickRepliesModalOpen = signal<boolean>(false);

  private pendingThreadIdFromUrl: string | null = null;
  private hasLoadedQuickReplies = false;
  private hasLoadedPrivateList = false;
  private pollTimerId: ReturnType<typeof setInterval> | null = null;
  private isPollingInFlight = false;

  // Roles gerenciales autorizados para moderar, cambiar estado de hilos y administrar plantillas
  public readonly isManagementRole = computed(() => {
    const role = this.authService.currentRole();
    return role === 'owner' || role === 'manager';
  });

  public readonly communications = computed(() => this.questionService.communications());
  public readonly sla = computed(() => this.questionService.sla());
  public readonly counts = computed(() => this.questionService.counts());
  public readonly privateCounts = computed(() => this.conversationService.counts());

  public readonly isPublicQaPaused = computed(() => {
    const comm = this.communications();
    return comm !== null && comm.public_qa_enabled === false;
  });

  public readonly allowsQuickReplies = computed(() =>
    Boolean(
      this.communications()?.quick_replies_allowed_by_plan || this.communications()?.quick_replies
    )
  );

  public readonly allowsPrivateMessagingByPlan = computed(() =>
    Boolean(this.communications()?.private_messaging_allowed_by_plan)
  );

  public readonly isPrivateMessagingEnabled = computed(() =>
    Boolean(this.communications()?.private_messaging_enabled)
  );

  public readonly allowsAiAssistantByPlan = computed(() =>
    Boolean(this.aiService.status()?.allowed_by_plan ?? this.communications()?.ai_assistant_allowed_by_plan)
  );

  public readonly isAiAssistantAvailable = computed(() => {
    const status = this.aiService.status();
    if (status) {
      return status.available;
    }
    const comm = this.communications();
    return Boolean(comm?.ai_assistant_allowed_by_plan && comm?.ai_assistant_enabled);
  });

  public readonly aiRemainingCredits = computed(() =>
    this.aiService.status()?.credits?.remaining_credits ?? null
  );

  // Catálogos dinámicos filtrados por ámbito (Q&A Público vs Chat Privado)
  public readonly publicQaQuickReplies = computed(() =>
    this.quickReplyService
      .templates()
      .filter((t) => t.is_active && (t.channel_scope === 'all' || t.channel_scope === 'public_qa'))
  );

  public readonly privateChatQuickReplies = computed(() =>
    this.quickReplyService
      .templates()
      .filter(
        (t) => t.is_active && (t.channel_scope === 'all' || t.channel_scope === 'private_chat')
      )
  );

  public readonly pendingAnswersForSlaBadge = computed(() => {
    const currentSla = this.sla();
    if (!currentSla || currentSla.show_badge) {
      return 0;
    }
    return Math.max(0, currentSla.min_answers_required - currentSla.answered_count);
  });

  public readonly canSendPrivateReply = computed(() => {
    const conv = this.activeConversation();
    if (!conv || conv.status === 'archived' || this.isSendingPrivate()) {
      return false;
    }
    const len = this.privateReplyDraft().trim().length;
    return len <= MAX_MESSAGE_LENGTH && (len > 0 || this.privateSelectedFile() !== null);
  });

  public ngOnInit(): void {
    this.aiService.loadStatus().subscribe({ error: () => void 0 });
    this.route.queryParamMap.subscribe((params) => {
      const tab = params.get('tab');
      const thread = params.get('thread');

      if (thread) {
        this.pendingThreadIdFromUrl = thread;
      }

      if (tab === 'private' || tab === 'private_messages') {
        this.activeTab.set('private_messages');
        if (this.allowsPrivateMessagingByPlan()) {
          this.loadPrivateConversations();
        }
      }
    });

    this.loadInbox(1);

    if (isPlatformBrowser(this.platformId)) {
      const onVisibilityChange = (): void => {
        if (document.visibilityState === 'visible') {
          if (this.activeTab() === 'private_messages' && this.selectedConversationId()) {
            this.pollIncrementalThreadMessages();
            this.startPollingIfEligible();
          }
        } else {
          this.stopPolling();
        }
      };

      document.addEventListener('visibilitychange', onVisibilityChange);
      this.destroyRef.onDestroy(() => {
        this.stopPolling();
        this.revokePrivatePreviewUrl();
        document.removeEventListener('visibilitychange', onVisibilityChange);
      });
    } else {
      this.destroyRef.onDestroy(() => {
        this.stopPolling();
        this.revokePrivatePreviewUrl();
      });
    }
  }

  public setTab(tab: 'public_qa' | 'private_messages'): void {
    this.activeTab.set(tab);

    if (tab === 'private_messages') {
      if (this.allowsPrivateMessagingByPlan()) {
        this.loadPrivateConversations();
        this.startPollingIfEligible();
      }
    } else {
      this.stopPolling();
    }
  }

  // =========================================================================
  // FLUJO PESTAÑA 1: PREGUNTAS PÚBLICAS (ETAPA 1)
  // =========================================================================

  public setStatusFilter(status: 'all' | AdminProductQuestionStatus): void {
    if (this.statusFilter() === status) {
      return;
    }
    this.statusFilter.set(status);
    this.loadInbox(1);
  }

  public onSearchInput(event: Event): void {
    const value = (event.target as HTMLInputElement).value ?? '';
    this.searchQuery.set(value);
  }

  public onSearchSubmit(event?: Event): void {
    event?.preventDefault();
    this.loadInbox(1);
  }

  public onClearSearch(): void {
    this.searchQuery.set('');
    this.loadInbox(1);
  }

  public loadInbox(page: number = this.currentPage()): void {
    this.loadError.set(null);
    this.questionService
      .fetchQuestions(this.statusFilter(), this.searchQuery(), page, 20)
      .subscribe({
        next: (res) => {
          this.currentPage.set(res?.meta?.current_page ?? page);
          this.lastPage.set(res?.meta?.last_page ?? 1);
          this.totalRecords.set(res?.meta?.total ?? 0);

          // Cargar catálogo configurable de respuestas rápidas si el plan lo soporta
          if (this.allowsQuickReplies() && !this.hasLoadedQuickReplies) {
            this.hasLoadedQuickReplies = true;
            this.refreshQuickReplies();
          }

          // Si el enlace profundo abrió directo en Mensajes Privados, hidratar la bandeja privada
          if (
            this.activeTab() === 'private_messages' &&
            this.allowsPrivateMessagingByPlan() &&
            !this.hasLoadedPrivateList
          ) {
            this.loadPrivateConversations();
          }
        },
        error: () => {
          this.loadError.set(
            'No fue posible cargar la bandeja de consultas. Verifica tu conexión e intenta nuevamente.'
          );
        },
      });
  }

  public openReplyEditor(question: AdminProductQuestionItem): void {
    this.replyingQuestionId.set(question.id);
    this.replyDraft.set(question.answer_text || '');
  }

  public cancelReplyEditor(): void {
    this.replyingQuestionId.set(null);
    this.replyDraft.set('');
  }

  public onReplyInput(event: Event): void {
    const value = (event.target as HTMLTextAreaElement).value ?? '';
    this.replyDraft.set(value);
  }

  public applyQuickReply(template: AdminQuickReplyTemplate): void {
    this.replyDraft.set(template.body);
  }

  public submitReply(question: AdminProductQuestionItem): void {
    const clean = this.replyDraft().trim();
    if (clean.length < 2) {
      void Swal.fire({
        icon: 'warning',
        title: 'Respuesta demasiado corta',
        text: 'Escribe al menos 2 caracteres para responder al cliente.',
      });
      return;
    }

    this.isSavingReply.set(true);
    this.questionService.answerQuestion(question.id, clean).subscribe({
      next: () => {
        this.isSavingReply.set(false);
        this.cancelReplyEditor();
        this.loadInbox(this.currentPage());
        this.conversationService.refreshUnreadSummary().subscribe();

        void Swal.fire({
          toast: true,
          position: 'top-end',
          icon: 'success',
          title: 'Respuesta publicada',
          text:
            question.status === 'pending'
              ? 'Notificaremos al comprador por WhatsApp y correo electrónico.'
              : 'La respuesta en la ficha del producto fue actualizada.',
          showConfirmButton: false,
          timer: 3500,
          timerProgressBar: true,
        });
      },
      error: (err) => {
        this.isSavingReply.set(false);
        const msg =
          err?.error?.errors?.answer_text?.[0] ||
          err?.error?.message ||
          'No se pudo publicar la respuesta.';
        void Swal.fire({
          icon: 'error',
          title: 'Error al responder',
          text: msg,
        });
      },
    });
  }

  public onTogglePin(question: AdminProductQuestionItem): void {
    if (!this.isManagementRole() || this.busyQuestionId()) {
      return;
    }

    this.busyQuestionId.set(question.id);
    this.questionService.togglePin(question.id).subscribe({
      next: (res) => {
        this.busyQuestionId.set(null);
        this.loadInbox(this.currentPage());
        void Swal.fire({
          toast: true,
          position: 'top-end',
          icon: 'success',
          title: res?.message || 'Estado de fijado actualizado.',
          showConfirmButton: false,
          timer: 2600,
        });
      },
      error: (err) => {
        this.busyQuestionId.set(null);
        const msg =
          err?.error?.errors?.is_pinned?.[0] ||
          err?.error?.message ||
          'No fue posible actualizar el fijado de la pregunta.';
        void Swal.fire({ icon: 'warning', title: 'Acción no disponible', text: msg });
      },
    });
  }

  public onToggleVisibility(question: AdminProductQuestionItem): void {
    if (!this.isManagementRole() || this.busyQuestionId()) {
      return;
    }

    const willHide = question.status !== 'hidden';
    this.busyQuestionId.set(question.id);

    this.questionService.updateVisibility(question.id, willHide).subscribe({
      next: (res) => {
        this.busyQuestionId.set(null);
        this.loadInbox(this.currentPage());
        void Swal.fire({
          toast: true,
          position: 'top-end',
          icon: 'info',
          title: res?.message || (willHide ? 'Pregunta ocultada.' : 'Pregunta restaurada.'),
          showConfirmButton: false,
          timer: 2600,
        });
      },
      error: (err) => {
        this.busyQuestionId.set(null);
        void Swal.fire({
          icon: 'error',
          title: 'Error de moderación',
          text: err?.error?.message || 'No fue posible cambiar la visibilidad.',
        });
      },
    });
  }

  public onDeleteQuestion(question: AdminProductQuestionItem): void {
    if (!this.isManagementRole() || this.busyQuestionId()) {
      return;
    }

    void Swal.fire({
      icon: 'warning',
      title: '¿Eliminar esta consulta?',
      text: 'La pregunta dejará de mostrarse en el Storefront y en tu bandeja activa, preservando el registro histórico de auditoría.',
      showCancelButton: true,
      confirmButtonColor: '#dc2626',
      cancelButtonColor: '#64748b',
      confirmButtonText: 'Sí, eliminar',
      cancelButtonText: 'Cancelar',
    }).then((result) => {
      if (!result.isConfirmed) {
        return;
      }

      this.busyQuestionId.set(question.id);
      this.questionService.deleteQuestion(question.id).subscribe({
        next: () => {
          this.busyQuestionId.set(null);
          if (this.replyingQuestionId() === question.id) {
            this.cancelReplyEditor();
          }
          this.loadInbox(this.currentPage());
          this.conversationService.refreshUnreadSummary().subscribe();
          void Swal.fire({
            toast: true,
            position: 'top-end',
            icon: 'success',
            title: 'Consulta eliminada',
            showConfirmButton: false,
            timer: 2500,
          });
        },
        error: (err) => {
          this.busyQuestionId.set(null);
          void Swal.fire({
            icon: 'error',
            title: 'No se pudo eliminar',
            text: err?.error?.message || 'Error al eliminar la consulta.',
          });
        },
      });
    });
  }

  public goToPage(page: number): void {
    if (page < 1 || page > this.lastPage() || page === this.currentPage()) {
      return;
    }
    this.loadInbox(page);
  }

  // =========================================================================
  // FLUJO PESTAÑA 2: MENSAJERÍA PRIVADA CONTEXTUAL (ETAPA 2 - MASTER-DETAIL)
  // =========================================================================

  public setPrivateStatusFilter(filter: 'all' | 'unread' | AdminConversationStatus): void {
    if (this.privateStatusFilter() === filter) {
      return;
    }
    this.privateStatusFilter.set(filter);
    this.loadPrivateConversations();
  }

  public onPrivateSearchInput(event: Event): void {
    this.privateSearchQuery.set((event.target as HTMLInputElement).value ?? '');
  }

  public onPrivateSearchSubmit(event?: Event): void {
    event?.preventDefault();
    this.loadPrivateConversations();
  }

  public onClearPrivateSearch(): void {
    this.privateSearchQuery.set('');
    this.loadPrivateConversations();
  }

  public loadPrivateConversations(): void {
    if (!this.allowsPrivateMessagingByPlan()) {
      return;
    }

    this.hasLoadedPrivateList = true;
    this.privateLoadError.set(null);

    const filterVal = this.privateStatusFilter();
    const onlyUnread = filterVal === 'unread';
    const apiStatus = onlyUnread ? 'all' : filterVal;

    this.conversationService
      .fetchConversations(apiStatus, this.privateSearchQuery(), onlyUnread, 1, 30)
      .subscribe({
        next: (res) => {
          const list = res?.data ?? [];
          const targetId = this.pendingThreadIdFromUrl || this.selectedConversationId();

          if (targetId) {
            this.pendingThreadIdFromUrl = null;
            this.selectConversation(targetId, false);
          } else if (
            list.length > 0 &&
            isPlatformBrowser(this.platformId) &&
            window.innerWidth >= 768
          ) {
            this.selectConversation(list[0].id, false);
          }
        },
        error: (err: HttpErrorResponse) => {
          this.privateLoadError.set(
            err?.error?.message || 'No fue posible cargar las conversaciones privadas.'
          );
        },
      });
  }

  public selectConversation(conversationId: string, syncQueryParam = true): void {
    this.selectedConversationId.set(conversationId);
    this.privateFormError.set(null);
    this.threadError.set(null);

    if (syncQueryParam) {
      void this.router.navigate([], {
        relativeTo: this.route,
        queryParams: { tab: 'private', thread: conversationId },
        queryParamsHandling: 'merge',
        replaceUrl: true,
      });
    }

    this.loadThreadMessages(conversationId);
  }

  public backToPrivateListMobile(): void {
    this.stopPolling();
    this.selectedConversationId.set(null);
    this.activeConversation.set(null);
    this.threadMessages.set([]);
  }

  public onPrivateReplyInput(event: Event): void {
    this.privateReplyDraft.set((event.target as HTMLTextAreaElement).value ?? '');
    this.privateFormError.set(null);
  }

  public applyPrivateQuickReply(template: AdminQuickReplyTemplate): void {
    this.privateReplyDraft.set(template.body);
    this.privateFormError.set(null);
  }

  public onPrivateFileSelected(event: Event): void {
    const inputEl = event.target as HTMLInputElement;
    const file = inputEl.files?.[0] ?? null;
    inputEl.value = '';

    if (!file) return;

    const validationError = this.conversationService.validateAttachment(file);
    if (validationError) {
      this.privateFormError.set(validationError);
      return;
    }

    this.privateFormError.set(null);
    this.revokePrivatePreviewUrl();
    this.privateSelectedFile.set(file);

    if (isPlatformBrowser(this.platformId)) {
      this.privatePreviewUrl.set(URL.createObjectURL(file));
    }
  }

  public onRemovePrivateAttachment(): void {
    this.revokePrivatePreviewUrl();
    this.privateSelectedFile.set(null);
  }

  public onSendPrivateMessage(event?: Event): void {
    event?.preventDefault();
    const convId = this.selectedConversationId();
    if (!convId || !this.canSendPrivateReply()) {
      return;
    }

    this.isSendingPrivate.set(true);
    this.privateFormError.set(null);

    this.conversationService
      .sendMessage(convId, this.privateReplyDraft().trim() || null, this.privateSelectedFile())
      .subscribe({
        next: (res) => {
          this.isSendingPrivate.set(false);
          this.privateReplyDraft.set('');
          this.privateDraftAiAssisted.set(false);
          this.privateAiConfidenceNote.set(null);
          this.onRemovePrivateAttachment();

          if (res?.data?.message) {
            this.appendUniqueThreadMessages([res.data.message]);
          }
          if (res?.data?.conversation) {
            this.activeConversation.set(res.data.conversation);
            this.conversationService.upsertLocalConversation(res.data.conversation);
          }
          this.conversationService.refreshUnreadSummary().subscribe();
          this.scrollPrivateChatToBottom();
        },
        error: (err: HttpErrorResponse) => {
          this.isSendingPrivate.set(false);
          const msg =
            err?.error?.errors?.attachment?.[0] ||
            err?.error?.errors?.body?.[0] ||
            err?.error?.errors?.conversation?.[0] ||
            err?.error?.message ||
            'No se pudo enviar el mensaje al cliente.';
          this.privateFormError.set(msg);
        },
      });
  }

  public onUpdateConversationStatus(status: AdminConversationStatus): void {
    const conv = this.activeConversation();
    if (!conv || !this.isManagementRole() || this.isUpdatingStatus() || conv.status === status) {
      return;
    }

    this.isUpdatingStatus.set(true);
    this.conversationService.updateStatus(conv.id, status).subscribe({
      next: (res) => {
        this.isUpdatingStatus.set(false);
        if (res?.data) {
          this.activeConversation.set(res.data);
          this.conversationService.upsertLocalConversation(res.data);
        }
        this.loadPrivateConversations();

        void Swal.fire({
          toast: true,
          position: 'top-end',
          icon: 'success',
          title: `Conversación marcada como ${this.getConversationStatusLabel(status).toLowerCase()}`,
          showConfirmButton: false,
          timer: 2400,
        });
      },
      error: (err: HttpErrorResponse) => {
        this.isUpdatingStatus.set(false);
        const msg =
          err?.error?.errors?.status?.[0] ||
          err?.error?.message ||
          'No se pudo actualizar el estado de la conversación.';
        void Swal.fire({ icon: 'warning', title: 'Acción no disponible', text: msg });
      },
    });
  }

  public openQuickRepliesModal(): void {
    if (!this.isManagementRole() || !this.allowsQuickReplies()) {
      return;
    }
    this.isQuickRepliesModalOpen.set(true);
  }

  public closeQuickRepliesModal(): void {
    this.isQuickRepliesModalOpen.set(false);
  }

  public refreshQuickReplies(): void {
    if (!this.allowsQuickReplies()) {
      return;
    }
    this.quickReplyService.fetchTemplates('all', false).subscribe({
      error: () => {
        // Silencioso si el plan no lo autoriza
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

  public getConversationStatusLabel(status: AdminConversationStatus): string {
    switch (status) {
      case 'resolved':
        return 'Resuelta';
      case 'archived':
        return 'Archivada';
      default:
        return 'Abierta';
    }
  }

  public getConversationContextLabel(conv: AdminPrivateConversationItem): string {
    if (conv.context_type === 'product') {
      return conv.context_snapshot?.title || 'Producto del catálogo';
    }
    if (conv.context_type === 'order') {
      return conv.context_snapshot?.title || 'Pedido de cliente';
    }
    return conv.context_snapshot?.title || 'Consulta directa';
  }

  private loadThreadMessages(conversationId: string): void {
    this.stopPolling();
    this.isLoadingThread.set(true);
    this.threadError.set(null);

    this.conversationService.fetchMessages(conversationId, null, 80).subscribe({
      next: (res) => {
        this.isLoadingThread.set(false);
        const data = res?.data;
        if (data) {
          this.activeConversation.set(data.conversation);
          this.threadMessages.set(data.messages ?? []);
          this.conversationService.upsertLocalConversation(data.conversation);
          this.conversationService.refreshUnreadSummary().subscribe();
        }
        this.scrollPrivateChatToBottom();
        this.startPollingIfEligible();
      },
      error: (err: HttpErrorResponse) => {
        this.isLoadingThread.set(false);
        this.threadError.set(
          err?.status === 404
            ? 'No se encontró la conversación solicitada.'
            : 'No fue posible cargar el historial del chat.'
        );
      },
    });
  }

  private startPollingIfEligible(): void {
    if (!isPlatformBrowser(this.platformId)) return;
    if (this.pollTimerId !== null) return;
    if (
      this.activeTab() !== 'private_messages' ||
      !this.selectedConversationId() ||
      document.visibilityState !== 'visible'
    ) {
      return;
    }

    this.pollTimerId = setInterval(() => {
      if (
        this.activeTab() === 'private_messages' &&
        document.visibilityState === 'visible'
      ) {
        this.pollIncrementalThreadMessages();
      }
    }, ADMIN_POLL_INTERVAL_MS);
  }

  private stopPolling(): void {
    if (this.pollTimerId !== null) {
      clearInterval(this.pollTimerId);
      this.pollTimerId = null;
    }
  }

  private pollIncrementalThreadMessages(): void {
    const convId = this.selectedConversationId();
    if (!convId || this.isPollingInFlight) {
      return;
    }

    const current = this.threadMessages();
    const lastId = current.length > 0 ? current[current.length - 1].id : null;
    this.isPollingInFlight = true;

    this.conversationService.fetchMessages(convId, lastId, 50).subscribe({
      next: (res) => {
        this.isPollingInFlight = false;
        const data = res?.data;
        if (!data) return;

        this.activeConversation.set(data.conversation);
        this.conversationService.upsertLocalConversation(data.conversation);

        if (Array.isArray(data.messages) && data.messages.length > 0) {
          this.appendUniqueThreadMessages(data.messages);
          this.scrollPrivateChatToBottom();
          this.conversationService.refreshUnreadSummary().subscribe();
        }
      },
      error: () => {
        this.isPollingInFlight = false;
      },
    });
  }

  private appendUniqueThreadMessages(incoming: AdminPrivateMessageItem[]): void {
    const existingIds = new Set(this.threadMessages().map((m) => m.id));
    const unique = incoming.filter((m) => !existingIds.has(m.id));
    if (unique.length > 0) {
      this.threadMessages.update((curr) => [...curr, ...unique]);
    }
  }

  private scrollPrivateChatToBottom(): void {
    if (!isPlatformBrowser(this.platformId)) return;
    setTimeout(() => {
      const el = document.getElementById('admin-private-chat-end');
      el?.scrollIntoView({ behavior: 'smooth', block: 'end' });
    }, 50);
  }

  private revokePrivatePreviewUrl(): void {
    const url = this.privatePreviewUrl();
    if (url && isPlatformBrowser(this.platformId)) {
      URL.revokeObjectURL(url);
    }
    this.privatePreviewUrl.set(null);
  }

  public formatDateTime(iso: string | null): string {
    if (!iso) {
      return '';
    }
    const parsed = new Date(iso);
    if (Number.isNaN(parsed.getTime())) {
      return '';
    }
    return new Intl.DateTimeFormat('es-VE', {
      day: '2-digit',
      month: 'short',
      year: 'numeric',
      hour: '2-digit',
      minute: '2-digit',
    }).format(parsed);
  }

  public formatResponseDuration(seconds: number | null): string {
    if (seconds === null || seconds === undefined) {
      return '';
    }
    if (seconds < 60) {
      return `${Math.max(1, seconds)} seg`;
    }
    if (seconds < 3600) {
      return `${Math.round(seconds / 60)} min`;
    }
    if (seconds < 86400) {
      const h = Math.round(seconds / 3600);
      return h === 1 ? '1 hora' : `${h} horas`;
    }
    const d = Math.round(seconds / 86400);
    return d === 1 ? '1 día' : `${d} días`;
  }

  // =========================================================================
  // Etapa 3: Asistente de Respuestas con IA (Human-in-the-Loop)
  // =========================================================================

  public onAiToneChange(event: Event): void {
    const value = (event.target as HTMLSelectElement).value as AiReplyTone;
    if (value === 'friendly' || value === 'direct' || value === 'persuasive') {
      this.aiTone.set(value);
    }
  }

  public requestQaAiSuggestion(question: AdminProductQuestionItem): void {
    if (!this.isAiAssistantAvailable() || this.isGeneratingQaAi()) {
      return;
    }

    this.aiError.set(null);
    this.qaAiConfidenceNote.set(null);
    this.isGeneratingQaAi.set(true);

    this.aiService.suggestForQuestion(question.id, this.aiTone()).subscribe({
      next: (res) => {
        const draft = res?.data?.suggestion?.suggested_reply ?? '';
        if (draft) {
          this.replyDraft.set(draft);
        }
        this.qaAiConfidenceNote.set(res?.data?.suggestion?.confidence_note ?? null);
        this.isGeneratingQaAi.set(false);
      },
      error: (err: HttpErrorResponse) => {
        this.isGeneratingQaAi.set(false);
        const msg =
          err?.error?.message ??
          (err.status === 402
            ? 'Has agotado tus Créditos IA de este mes.'
            : 'No se pudo generar la sugerencia con IA. Intenta de nuevo.');
        this.aiError.set(msg);
      },
    });
  }

  public requestPrivateAiSuggestion(): void {
    const conv = this.activeConversation();
    if (!conv || !this.isAiAssistantAvailable() || this.isGeneratingPrivateAi()) {
      return;
    }

    this.aiError.set(null);
    this.privateAiConfidenceNote.set(null);
    this.isGeneratingPrivateAi.set(true);

    this.aiService.suggestForConversation(conv.id, this.aiTone()).subscribe({
      next: (res) => {
        const draft = res?.data?.suggestion?.suggested_reply ?? '';
        if (draft) {
          this.privateReplyDraft.set(draft);
          this.privateDraftAiAssisted.set(true);
        }
        this.privateAiConfidenceNote.set(res?.data?.suggestion?.confidence_note ?? null);
        this.isGeneratingPrivateAi.set(false);
      },
      error: (err: HttpErrorResponse) => {
        this.isGeneratingPrivateAi.set(false);
        const msg =
          err?.error?.message ??
          (err.status === 402
            ? 'Has agotado tus Créditos IA de este mes.'
            : 'No se pudo generar la sugerencia con IA. Intenta de nuevo.');
        this.aiError.set(msg);
      },
    });
  }
}
