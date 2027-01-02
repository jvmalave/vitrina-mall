import { Component, OnInit, computed, inject, output, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import Swal from 'sweetalert2';
import {
  AdminQuickReplyScope,
  AdminQuickReplyTemplate,
} from '../../../core/models/private-conversation-admin.model';
import { QuickReplyTemplateAdminService } from '../../../core/services/quick-reply-template-admin.service';

@Component({
  selector: 'app-quick-replies-modal',
  standalone: true,
  imports: [CommonModule],
  templateUrl: './quick-replies-modal.component.html',
  styleUrls: ['./quick-replies-modal.component.scss'],
})
export class QuickRepliesModalComponent implements OnInit {
  private readonly templateService = inject(QuickReplyTemplateAdminService);

  public readonly closeModal = output<void>();
  public readonly templatesChanged = output<void>();

  public readonly items = signal<AdminQuickReplyTemplate[]>([]);
  public readonly maxAllowed = signal<number>(20);
  public readonly isLoading = signal<boolean>(true);
  public readonly isSaving = signal<boolean>(false);
  public readonly busyId = signal<string | null>(null);
  public readonly errorMessage = signal<string | null>(null);

  // Estado del formulario de creación/edición
  public readonly editingId = signal<string | null>(null);
  public readonly formTitle = signal<string>('');
  public readonly formBody = signal<string>('');
  public readonly formScope = signal<AdminQuickReplyScope>('all');
  public readonly formSortOrder = signal<number>(0);
  public readonly formIsActive = signal<boolean>(true);

  public readonly isAtLimit = computed(
    () => this.editingId() === null && this.items().length >= this.maxAllowed()
  );

  public readonly canSave = computed(
    () =>
      !this.isSaving() &&
      !this.isAtLimit() &&
      this.formTitle().trim().length >= 2 &&
      this.formTitle().trim().length <= 60 &&
      this.formBody().trim().length >= 4 &&
      this.formBody().trim().length <= 1500
  );

  public ngOnInit(): void {
    this.loadAllTemplates();
  }

  public onBackdropClick(event: MouseEvent): void {
    if (event.target === event.currentTarget) {
      this.closeModal.emit();
    }
  }

  public loadAllTemplates(): void {
    this.isLoading.set(true);
    this.errorMessage.set(null);
    this.templateService.fetchTemplates(undefined, true).subscribe({
      next: (res) => {
        this.items.set(res?.data ?? []);
        this.maxAllowed.set(res?.meta?.max_allowed ?? 20);
        this.isLoading.set(false);
        if (this.editingId() === null) {
          this.formSortOrder.set((res?.data?.length ?? 0) + 1);
        }
      },
      error: (err) => {
        this.isLoading.set(false);
        this.errorMessage.set(
          err?.error?.message || 'No fue posible cargar las respuestas rápidas de tu tienda.'
        );
      },
    });
  }

  public startNew(): void {
    this.editingId.set(null);
    this.formTitle.set('');
    this.formBody.set('');
    this.formScope.set('all');
    this.formSortOrder.set(this.items().length + 1);
    this.formIsActive.set(true);
    this.errorMessage.set(null);
  }

  public startEdit(tpl: AdminQuickReplyTemplate): void {
    this.editingId.set(tpl.id);
    this.formTitle.set(tpl.title);
    this.formBody.set(tpl.body);
    this.formScope.set(tpl.channel_scope);
    this.formSortOrder.set(tpl.sort_order);
    this.formIsActive.set(tpl.is_active);
    this.errorMessage.set(null);
  }

  public onTitleInput(event: Event): void {
    this.formTitle.set((event.target as HTMLInputElement).value ?? '');
  }

  public onBodyInput(event: Event): void {
    this.formBody.set((event.target as HTMLTextAreaElement).value ?? '');
  }

  public onScopeChange(event: Event): void {
    const val = (event.target as HTMLSelectElement).value as AdminQuickReplyScope;
    this.formScope.set(val);
  }

  public onOrderInput(event: Event): void {
    const parsed = Number((event.target as HTMLInputElement).value);
    this.formSortOrder.set(Number.isFinite(parsed) && parsed >= 0 ? Math.min(999, parsed) : 0);
  }

  public onActiveToggle(event: Event): void {
    this.formIsActive.set(Boolean((event.target as HTMLInputElement).checked));
  }

  public onSubmit(event: Event): void {
    event.preventDefault();
    if (!this.canSave()) {
      return;
    }

    const payload = {
      title: this.formTitle().trim(),
      body: this.formBody().trim(),
      channel_scope: this.formScope(),
      sort_order: this.formSortOrder(),
      is_active: this.formIsActive(),
    };

    const currentEditId = this.editingId();
    this.isSaving.set(true);
    this.errorMessage.set(null);

    const request$ = currentEditId
      ? this.templateService.updateTemplate(currentEditId, payload)
      : this.templateService.createTemplate(payload);

    request$.subscribe({
      next: () => {
        this.isSaving.set(false);
        this.startNew();
        this.loadAllTemplates();
        this.templatesChanged.emit();

        void Swal.fire({
          toast: true,
          position: 'top-end',
          icon: 'success',
          title: currentEditId ? 'Plantilla actualizada' : 'Plantilla creada',
          showConfirmButton: false,
          timer: 2200,
        });
      },
      error: (err) => {
        this.isSaving.set(false);
        const msg =
          err?.error?.errors?.title?.[0] ||
          err?.error?.errors?.body?.[0] ||
          err?.error?.message ||
          'No se pudo guardar la plantilla.';
        this.errorMessage.set(msg);
      },
    });
  }

  public onDelete(tpl: AdminQuickReplyTemplate): void {
    if (this.busyId()) return;

    void Swal.fire({
      icon: 'warning',
      title: `¿Eliminar "${tpl.title}"?`,
      text: 'Dejará de aparecer como chip rápido en tu Bandeja de Comunicaciones.',
      showCancelButton: true,
      confirmButtonColor: '#dc2626',
      cancelButtonColor: '#64748b',
      confirmButtonText: 'Sí, eliminar',
      cancelButtonText: 'Cancelar',
    }).then((result) => {
      if (!result.isConfirmed) return;

      this.busyId.set(tpl.id);
      this.templateService.deleteTemplate(tpl.id).subscribe({
        next: () => {
          this.busyId.set(null);
          if (this.editingId() === tpl.id) {
            this.startNew();
          }
          this.loadAllTemplates();
          this.templatesChanged.emit();
        },
        error: (err) => {
          this.busyId.set(null);
          this.errorMessage.set(err?.error?.message || 'No se pudo eliminar la plantilla.');
        },
      });
    });
  }

  public getScopeLabel(scope: AdminQuickReplyScope): string {
    switch (scope) {
      case 'public_qa':
        return 'Solo Q&A Público';
      case 'private_chat':
        return 'Solo Chat Privado';
      default:
        return 'Todos los canales';
    }
  }
}
