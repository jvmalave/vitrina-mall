import {
  Component,
  DestroyRef,
  OnInit,
  PLATFORM_ID,
  computed,
  effect,
  inject,
  input,
  output,
  signal,
} from '@angular/core';
import { CommonModule, isPlatformBrowser } from '@angular/common';
import { Router } from '@angular/router';
import { HttpErrorResponse } from '@angular/common/http';
import Swal from 'sweetalert2';
import { PrivateMessagingClientService } from '../../services/private-messaging-client.service';
import { ProductQuestionClientService } from '../../services/product-question-client.service';
import { TenantConfigService } from '../../services/tenant-config.service';

const MAX_BODY_LENGTH = 1500;

@Component({
  selector: 'vm-private-chat-drawer',
  standalone: true,
  imports: [CommonModule],
  templateUrl: './private-chat-drawer.component.html',
  styleUrls: ['./private-chat-drawer.component.scss'],
})
export class PrivateChatDrawerComponent implements OnInit {
  private readonly messagingClient = inject(PrivateMessagingClientService);
  private readonly sessionClient = inject(ProductQuestionClientService);
  private readonly tenantConfig = inject(TenantConfigService, { optional: true });
  private readonly router = inject(Router);
  private readonly platformId = inject(PLATFORM_ID);
  private readonly destroyRef = inject(DestroyRef);

  public readonly isOpen = input<boolean>(false);
  public readonly productIdentifier = input.required<string>();
  public readonly productName = input<string>('');
  public readonly productPrice = input<number | string | null>(null);
  public readonly productImageUrl = input<string | null>(null);

  public readonly closeDrawer = output<void>();

  public readonly maxLength = MAX_BODY_LENGTH;

  public readonly isAuthenticated = signal<boolean>(false);
  public readonly isSubmitting = signal<boolean>(false);
  public readonly draftBody = signal<string>('');
  public readonly selectedFile = signal<File | null>(null);
  public readonly previewUrl = signal<string | null>(null);
  public readonly formError = signal<string | null>(null);
  private readonly pendingAutoSubmit = signal<boolean>(false);

  public readonly storeName = computed(() => this.tenantConfig?.storeName() || 'el comercio');
  public readonly trimmedLength = computed(() => this.draftBody().trim().length);
  public readonly canSubmit = computed(
    () =>
      !this.isSubmitting() &&
      this.trimmedLength() <= MAX_BODY_LENGTH &&
      (this.trimmedLength() > 0 || this.selectedFile() !== null)
  );

  constructor() {
    effect(() => {
      const id = this.productIdentifier();
      if (id) {
        this.restoreDraft(id);
      }
    });

    this.destroyRef.onDestroy(() => {
      this.revokePreviewUrl();
    });
  }

  public ngOnInit(): void {
    this.syncSession();

    if (isPlatformBrowser(this.platformId)) {
      const onAuthChanged = (event: Event): void => {
        const custom = event as CustomEvent<{ authenticated?: boolean }>;
        const authNow = Boolean(custom.detail?.authenticated);
        this.isAuthenticated.set(authNow);

        if (authNow && this.pendingAutoSubmit()) {
          this.pendingAutoSubmit.set(false);
          if (this.trimmedLength() > 0 || this.selectedFile() !== null) {
            this.dispatchStartConversation();
          }
        }
      };

      window.addEventListener('vitrina:auth-changed', onAuthChanged);
      this.destroyRef.onDestroy(() => {
        window.removeEventListener('vitrina:auth-changed', onAuthChanged);
      });
    }
  }

  public onBackdropClick(event: MouseEvent): void {
    if (event.target === event.currentTarget) {
      this.onClose();
    }
  }

  public onClose(): void {
    this.formError.set(null);
    this.closeDrawer.emit();
  }

  public onBodyInput(event: Event): void {
    const val = (event.target as HTMLTextAreaElement).value ?? '';
    this.draftBody.set(val);
    this.formError.set(null);
    this.persistDraft(this.productIdentifier(), val);
  }

  public onFileSelected(event: Event): void {
    const inputEl = event.target as HTMLInputElement;
    const file = inputEl.files?.[0] ?? null;
    inputEl.value = '';

    if (!file) {
      return;
    }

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

  public onSubmit(event?: Event): void {
    event?.preventDefault();
    this.formError.set(null);

    if (this.trimmedLength() === 0 && this.selectedFile() === null) {
      this.formError.set('Escribe tu consulta o adjunta una imagen para continuar.');
      return;
    }

    if (this.trimmedLength() > MAX_BODY_LENGTH) {
      this.formError.set(`El mensaje no puede superar los ${MAX_BODY_LENGTH} caracteres.`);
      return;
    }

    if (!this.isAuthenticated()) {
      this.persistDraft(this.productIdentifier(), this.draftBody());
      this.pendingAutoSubmit.set(true);
      this.openLoginModal();
      return;
    }

    this.dispatchStartConversation();
  }

  private dispatchStartConversation(): void {
    const identifier = this.productIdentifier();
    this.isSubmitting.set(true);
    this.formError.set(null);

    this.messagingClient
      .startConversation({
        contextType: 'product',
        productId: identifier,
        body: this.draftBody().trim() || null,
        attachment: this.selectedFile(),
      })
      .subscribe({
        next: (res) => {
          this.isSubmitting.set(false);
          this.draftBody.set('');
          this.clearDraft(identifier);
          this.onRemoveAttachment();
          this.closeDrawer.emit();

          const convId = res?.data?.conversation?.id;

          void Swal.fire({
            toast: true,
            position: 'top-end',
            icon: 'success',
            title: 'Mensaje enviado al comercio',
            text: 'Abriendo tu conversación privada...',
            showConfirmButton: false,
            timer: 2600,
          });

          if (convId) {
            void this.router.navigate(['/messages', convId]);
          } else {
            void this.router.navigate(['/messages']);
          }
        },
        error: (err: HttpErrorResponse) => {
          this.isSubmitting.set(false);

          if (err.status === 401) {
            this.isAuthenticated.set(false);
            this.persistDraft(identifier, this.draftBody());
            this.pendingAutoSubmit.set(true);
            this.openLoginModal();
            return;
          }

          if (err.status === 403) {
            this.formError.set(
              err.error?.message ||
                'Esta tienda no tiene habilitada la mensajería privada en este momento.'
            );
            return;
          }

          if (err.status === 429) {
            const retryAfter = Number(err.error?.retry_after ?? 60);
            void Swal.fire({
              icon: 'warning',
              title: 'Límite temporal alcanzado',
              text: `Por protección antispam puedes volver a escribir en ${retryAfter} segundos.`,
              confirmButtonText: 'Entendido',
            });
            return;
          }

          const msg =
            err.error?.errors?.attachment?.[0] ||
            err.error?.errors?.body?.[0] ||
            err.error?.message ||
            'No se pudo enviar el mensaje. Intenta nuevamente.';
          this.formError.set(msg);
        },
      });
  }

  private syncSession(): void {
    this.sessionClient.checkCustomerSession().subscribe({
      next: (res) => this.isAuthenticated.set(Boolean(res?.authenticated && res?.user)),
      error: () => this.isAuthenticated.set(false),
    });
  }

  private openLoginModal(): void {
    if (isPlatformBrowser(this.platformId)) {
      window.dispatchEvent(new CustomEvent('vitrina:open-login'));
    }
  }

  private revokePreviewUrl(): void {
    const url = this.previewUrl();
    if (url && isPlatformBrowser(this.platformId)) {
      URL.revokeObjectURL(url);
    }
    this.previewUrl.set(null);
  }

  private draftKey(id: string): string {
    return `vm_pm_draft:${id}`;
  }

  private persistDraft(id: string, text: string): void {
    if (!isPlatformBrowser(this.platformId) || !id) return;
    try {
      if (text.trim().length > 0) {
        sessionStorage.setItem(this.draftKey(id), text);
      } else {
        sessionStorage.removeItem(this.draftKey(id));
      }
    } catch {
      // Ignorar modo privado sin storage
    }
  }

  private restoreDraft(id: string): void {
    if (!isPlatformBrowser(this.platformId) || !id) return;
    try {
      this.draftBody.set(sessionStorage.getItem(this.draftKey(id)) ?? '');
    } catch {
      this.draftBody.set('');
    }
  }

  private clearDraft(id: string): void {
    if (!isPlatformBrowser(this.platformId) || !id) return;
    try {
      sessionStorage.removeItem(this.draftKey(id));
    } catch {
      // Ignorar
    }
  }
}
