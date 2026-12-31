import {
  Component,
  DestroyRef,
  OnInit,
  PLATFORM_ID,
  computed,
  effect,
  inject,
  input,
  signal,
} from '@angular/core';
import { CommonModule, isPlatformBrowser } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import Swal from 'sweetalert2';
import {
  ProductQuestionItem,
  ProductQuestionSla,
} from '../../models/product-question.model';
import { ProductQuestionClientService } from '../../services/product-question-client.service';
import { TenantConfigService } from '../../services/tenant-config.service';

const MIN_QUESTION_LENGTH = 10;
const MAX_QUESTION_LENGTH = 600;

@Component({
  selector: 'vm-product-questions',
  standalone: true,
  imports: [CommonModule],
  templateUrl: './product-questions.component.html',
  styleUrls: ['./product-questions.component.scss'],
})
export class ProductQuestionsComponent implements OnInit {
  private readonly questionClient = inject(ProductQuestionClientService);
  private readonly platformId = inject(PLATFORM_ID);
  private readonly destroyRef = inject(DestroyRef);
  public readonly tenantConfig = inject(TenantConfigService, { optional: true });

  // Identificador del producto (slug o UUID) y nombre comercial para accesibilidad/contexto
  public readonly productIdentifier = input.required<string>();
  public readonly productName = input<string>('');

  public readonly minLength = MIN_QUESTION_LENGTH;
  public readonly maxLength = MAX_QUESTION_LENGTH;

  // Estado reactivo basado en Angular Signals
  public readonly isLoading = signal<boolean>(true);
  public readonly isLoadingMore = signal<boolean>(false);
  public readonly isSubmitting = signal<boolean>(false);
  public readonly loadError = signal<string | null>(null);

  public readonly questions = signal<ProductQuestionItem[]>([]);
  public readonly sla = signal<ProductQuestionSla | null>(null);
  public readonly publicQaEnabled = signal<boolean>(true);

  public readonly currentPage = signal<number>(1);
  public readonly lastPage = signal<number>(1);
  public readonly totalQuestions = signal<number>(0);

  // Estado de sesión del comprador y borrador persistido sin pérdida ante login
  public readonly isAuthenticated = signal<boolean>(false);
  public readonly draftText = signal<string>('');
  public readonly formError = signal<string | null>(null);
  private readonly pendingAutoSubmit = signal<boolean>(false);

  public readonly trimmedLength = computed(() => this.draftText().trim().length);
  public readonly hasMorePages = computed(() => this.currentPage() < this.lastPage());
  public readonly canSubmit = computed(
    () =>
      this.publicQaEnabled() &&
      !this.isSubmitting() &&
      this.trimmedLength() >= MIN_QUESTION_LENGTH &&
      this.trimmedLength() <= MAX_QUESTION_LENGTH
  );

  public readonly showSection = computed(
    () => this.isLoading() || this.publicQaEnabled() || this.questions().length > 0
  );

  public readonly storeName = computed(
    () => this.tenantConfig?.storeName() || 'La tienda'
  );

  constructor() {
    // Recarga preguntas y restaura cualquier borrador guardado al cambiar de producto
    effect(() => {
      const identifier = this.productIdentifier();
      if (!identifier) {
        return;
      }
      this.restoreDraft(identifier);
      this.loadQuestions(identifier, 1, false);
    });
  }

  public ngOnInit(): void {
    this.syncCustomerSession();

    if (isPlatformBrowser(this.platformId)) {
      const onAuthChanged = (event: Event): void => {
        const custom = event as CustomEvent<{ authenticated?: boolean }>;
        const authNow = Boolean(custom.detail?.authenticated);
        this.isAuthenticated.set(authNow);

        const identifier = this.productIdentifier();
        if (identifier) {
          this.loadQuestions(identifier, 1, false);
        }

        // Si el comprador inició sesión tras intentar enviar su consulta, publicarla automáticamente
        if (authNow && this.pendingAutoSubmit()) {
          this.pendingAutoSubmit.set(false);
          const clean = this.draftText().trim();
          if (clean.length >= MIN_QUESTION_LENGTH && clean.length <= MAX_QUESTION_LENGTH) {
            this.submitQuestionPayload(clean);
          }
        }
      };

      window.addEventListener('vitrina:auth-changed', onAuthChanged);
      this.destroyRef.onDestroy(() => {
        window.removeEventListener('vitrina:auth-changed', onAuthChanged);
      });
    }
  }

  public onDraftInput(event: Event): void {
    const value = (event.target as HTMLTextAreaElement).value ?? '';
    this.draftText.set(value);
    this.formError.set(null);
    this.persistDraft(this.productIdentifier(), value);
  }

  public onSubmitQuestion(event?: Event): void {
    event?.preventDefault();
    this.formError.set(null);

    if (!this.publicQaEnabled()) {
      this.formError.set('Esta tienda ha pausado temporalmente la recepción de preguntas.');
      return;
    }

    const clean = this.draftText().trim();
    if (clean.length < MIN_QUESTION_LENGTH) {
      this.formError.set(
        `Escribe al menos ${MIN_QUESTION_LENGTH} caracteres para que el comercio pueda ayudarte mejor.`
      );
      return;
    }

    if (clean.length > MAX_QUESTION_LENGTH) {
      this.formError.set(`La pregunta no puede superar los ${MAX_QUESTION_LENGTH} caracteres.`);
      return;
    }

    // Si el comprador aún no tiene sesión HttpOnly activa, conservar borrador y abrir modal de login
    if (!this.isAuthenticated()) {
      this.persistDraft(this.productIdentifier(), clean);
      this.pendingAutoSubmit.set(true);
      this.openLoginModal();
      return;
    }

    this.submitQuestionPayload(clean);
  }

  public onLoadMore(): void {
    if (this.isLoadingMore() || !this.hasMorePages()) {
      return;
    }
    this.loadQuestions(this.productIdentifier(), this.currentPage() + 1, true);
  }

  public onRetryLoad(): void {
    this.loadQuestions(this.productIdentifier(), 1, false);
  }

  public formatDate(isoDate: string | null): string {
    if (!isoDate) {
      return '';
    }
    const parsed = new Date(isoDate);
    if (Number.isNaN(parsed.getTime())) {
      return '';
    }
    return new Intl.DateTimeFormat('es-VE', {
      day: '2-digit',
      month: 'short',
      year: 'numeric',
    }).format(parsed);
  }

  private syncCustomerSession(): void {
    this.questionClient.checkCustomerSession().subscribe({
      next: (res) => {
        this.isAuthenticated.set(Boolean(res?.authenticated && res?.user));
      },
      error: () => {
        this.isAuthenticated.set(false);
      },
    });
  }

  private loadQuestions(identifier: string, page: number, append: boolean): void {
    if (append) {
      this.isLoadingMore.set(true);
    } else {
      this.isLoading.set(true);
      this.loadError.set(null);
    }

    this.questionClient.getQuestions(identifier, page, 15).subscribe({
      next: (res) => {
        const data = res?.data;
        if (data) {
          this.publicQaEnabled.set(Boolean(data.capabilities?.public_qa_enabled ?? true));
          this.sla.set(data.sla ?? null);
          this.currentPage.set(data.meta?.current_page ?? page);
          this.lastPage.set(data.meta?.last_page ?? 1);
          this.totalQuestions.set(data.meta?.total ?? data.questions.length);

          if (append) {
            const existingIds = new Set(this.questions().map((q) => q.id));
            const nextItems = (data.questions || []).filter((q) => !existingIds.has(q.id));
            this.questions.update((curr) => [...curr, ...nextItems]);
          } else {
            this.questions.set(data.questions || []);
          }
        }

        this.isLoading.set(false);
        this.isLoadingMore.set(false);
        this.scrollToAnchorIfRequested();
      },
      error: () => {
        this.isLoading.set(false);
        this.isLoadingMore.set(false);
        if (!append) {
          this.loadError.set('No pudimos cargar las preguntas en este momento.');
        }
      },
    });
  }

  private submitQuestionPayload(cleanText: string): void {
    const identifier = this.productIdentifier();
    this.isSubmitting.set(true);
    this.formError.set(null);

    this.questionClient.createQuestion(identifier, cleanText).subscribe({
      next: (res) => {
        this.isSubmitting.set(false);
        this.draftText.set('');
        this.clearDraft(identifier);

        if (res?.data) {
          this.questions.update((curr) => [res.data, ...curr]);
          this.totalQuestions.update((n) => n + 1);
        }

        void Swal.fire({
          toast: true,
          position: 'top-end',
          icon: 'success',
          title: 'Pregunta enviada al comercio',
          text: 'Te avisaremos por WhatsApp y correo apenas te respondan.',
          showConfirmButton: false,
          timer: 4000,
          timerProgressBar: true,
        });
      },
      error: (err: HttpErrorResponse) => {
        this.isSubmitting.set(false);

        if (err.status === 401) {
          // Sesión expirada: conservar borrador y solicitar autenticación sin perder texto
          this.isAuthenticated.set(false);
          this.persistDraft(identifier, cleanText);
          this.pendingAutoSubmit.set(true);
          this.openLoginModal();
          return;
        }

        if (err.status === 403) {
          this.publicQaEnabled.set(false);
          this.formError.set(
            err.error?.message ||
              'Esta tienda ha pausado temporalmente la recepción de preguntas.'
          );
          return;
        }

        if (err.status === 429) {
          const retryAfter = Number(err.error?.retry_after ?? 60);
          void Swal.fire({
            icon: 'warning',
            title: 'Límite de preguntas alcanzado',
            text: `Por seguridad antispam puedes intentar nuevamente en ${retryAfter} segundos.`,
            confirmButtonText: 'Entendido',
          });
          return;
        }

        const validationMsg =
          err.error?.errors?.question_text?.[0] ||
          err.error?.message ||
          'No se pudo enviar tu pregunta. Intenta nuevamente.';
        this.formError.set(validationMsg);
      },
    });
  }

  private openLoginModal(): void {
    if (isPlatformBrowser(this.platformId)) {
      window.dispatchEvent(new CustomEvent('vitrina:open-login'));
    }
  }

  private scrollToAnchorIfRequested(): void {
    if (!isPlatformBrowser(this.platformId)) {
      return;
    }
    if (window.location.hash === '#preguntas') {
      setTimeout(() => {
        document.getElementById('preguntas')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
      }, 60);
    }
  }

  private draftStorageKey(identifier: string): string {
    return `vm_qa_draft:${identifier}`;
  }

  private persistDraft(identifier: string, text: string): void {
    if (!isPlatformBrowser(this.platformId) || !identifier) {
      return;
    }
    try {
      if (text.trim().length > 0) {
        sessionStorage.setItem(this.draftStorageKey(identifier), text);
      } else {
        sessionStorage.removeItem(this.draftStorageKey(identifier));
      }
    } catch {
      // Ignorar errores de cuota o modo privado
    }
  }

  private restoreDraft(identifier: string): void {
    if (!isPlatformBrowser(this.platformId) || !identifier) {
      return;
    }
    try {
      const saved = sessionStorage.getItem(this.draftStorageKey(identifier));
      this.draftText.set(saved ?? '');
    } catch {
      this.draftText.set('');
    }
  }

  private clearDraft(identifier: string): void {
    if (!isPlatformBrowser(this.platformId) || !identifier) {
      return;
    }
    try {
      sessionStorage.removeItem(this.draftStorageKey(identifier));
    } catch {
      // Ignorar errores de almacenamiento
    }
  }
}
