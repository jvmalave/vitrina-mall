import { Component, OnInit, computed, inject, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { RouterLink } from '@angular/router';
import Swal from 'sweetalert2';
import { AuthClientService } from '../../core/services/auth-client.service';
import { ProductQuestionAdminService } from '../../core/services/product-question-admin.service';
import {
  AdminProductQuestionItem,
  AdminProductQuestionStatus,
} from '../../core/models/product-question-admin.model';

export interface QuickReplyTemplate {
  label: string;
  text: string;
}

const DEFAULT_QUICK_REPLIES: QuickReplyTemplate[] = [
  {
    label: 'Disponible hoy',
    text: '¡Hola! Sí, tenemos disponibilidad inmediata en tienda. Puedes hacer tu pedido directamente por la vitrina.',
  },
  {
    label: 'Entrega comunitaria',
    text: '¡Hola! Realizamos entregas coordinadas dentro de la urbanización el mismo día de tu compra.',
  },
  {
    label: 'Pago Móvil BCV',
    text: '¡Hola! Aceptamos Pago Móvil a tasa oficial BCV del día y también efectivo en divisas al momento de la entrega.',
  },
  {
    label: 'Retiro en tienda',
    text: '¡Hola! Puedes comprar en línea y retirar directamente en nuestro local en horario comercial.',
  },
];

@Component({
  selector: 'app-communications-inbox',
  standalone: true,
  imports: [CommonModule, RouterLink],
  templateUrl: './communications-inbox.component.html',
  styleUrls: ['./communications-inbox.component.scss'],
})
export class CommunicationsInboxComponent implements OnInit {
  public readonly questionService = inject(ProductQuestionAdminService);
  public readonly authService = inject(AuthClientService);

  public readonly activeTab = signal<'public_qa' | 'private_messages'>('public_qa');
  public readonly statusFilter = signal<'all' | AdminProductQuestionStatus>('all');
  public readonly searchQuery = signal<string>('');
  public readonly currentPage = signal<number>(1);
  public readonly lastPage = signal<number>(1);
  public readonly totalRecords = signal<number>(0);
  public readonly loadError = signal<string | null>(null);

  // Estado de respuesta inline por pregunta seleccionada
  public readonly replyingQuestionId = signal<string | null>(null);
  public readonly replyDraft = signal<string>('');
  public readonly isSavingReply = signal<boolean>(false);
  public readonly busyQuestionId = signal<string | null>(null);

  public readonly quickReplies: QuickReplyTemplate[] = DEFAULT_QUICK_REPLIES;

  // Roles gerenciales autorizados para fijar, ocultar o eliminar consultas y abrir Ajustes
  public readonly isManagementRole = computed(() => {
    const role = this.authService.currentRole();
    return role === 'owner' || role === 'manager';
  });

  public readonly communications = computed(() => this.questionService.communications());
  public readonly sla = computed(() => this.questionService.sla());
  public readonly counts = computed(() => this.questionService.counts());

  public readonly isPublicQaPaused = computed(() => {
    const comm = this.communications();
    return comm !== null && comm.public_qa_enabled === false;
  });

  public readonly allowsQuickReplies = computed(() =>
    Boolean(this.communications()?.quick_replies_allowed_by_plan || this.communications()?.quick_replies)
  );

  public readonly allowsPrivateMessagingByPlan = computed(() =>
    Boolean(this.communications()?.private_messaging_allowed_by_plan)
  );

  public readonly isPrivateMessagingEnabled = computed(() =>
    Boolean(this.communications()?.private_messaging_enabled)
  );

  public readonly allowsAiAssistantByPlan = computed(() =>
    Boolean(this.communications()?.ai_assistant_allowed_by_plan)
  );

  public readonly pendingAnswersForSlaBadge = computed(() => {
    const currentSla = this.sla();
    if (!currentSla || currentSla.show_badge) {
      return 0;
    }
    return Math.max(0, currentSla.min_answers_required - currentSla.answered_count);
  });

  public ngOnInit(): void {
    this.loadInbox(1);
  }

  public setTab(tab: 'public_qa' | 'private_messages'): void {
    this.activeTab.set(tab);
  }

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

  public applyQuickReply(template: QuickReplyTemplate): void {
    this.replyDraft.set(template.text);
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
}
