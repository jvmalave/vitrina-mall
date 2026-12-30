import { Component, computed, inject, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { Router } from '@angular/router';
import { AuthClientService } from '../../../core/services/auth-client.service';
import { NotificationService } from '../../../core/services/notification.service';
import {
  evaluatePasswordPolicy,
  PasswordChecklistComponent,
} from '../../../shared/components/password-checklist/password-checklist.component';

@Component({
  selector: 'app-force-password-change-modal',
  standalone: true,
  imports: [CommonModule, FormsModule, PasswordChecklistComponent],
  template: `
    <div
      class="position-fixed top-0 start-0 w-100 h-100 d-flex align-items-center justify-content-center p-3"
      style="background: rgba(15, 23, 42, 0.82); backdrop-filter: blur(4px); z-index: 2050;"
      role="dialog"
      aria-modal="true"
      aria-labelledby="forcePwdTitle"
    >
      <div class="card border-0 shadow-lg rounded-4 w-100" style="max-width: 480px;">
        <div class="card-header bg-white border-bottom px-4 pt-4 pb-3 rounded-top-4">
          <div class="d-flex align-items-center gap-2 mb-1">
            <span class="badge bg-warning text-dark">Primer Ingreso · Acción Obligatoria</span>
          </div>
          <h5 id="forcePwdTitle" class="fw-bold text-dark mb-1">Actualiza tu contraseña inicial</h5>
          <p class="text-muted small mb-0">
            Por seguridad, debes reemplazar la contraseña temporal asignada antes de operar en la tienda.
          </p>
        </div>

        <div class="card-body px-4 py-3">
          @if (errorMessage()) {
            <div class="alert alert-danger py-2 px-3 small mb-3">
              {{ errorMessage() }}
            </div>
          }

          <div class="mb-3">
            <label class="form-label small fw-semibold">Nueva Contraseña (6 a 10 caracteres)</label>
            <div class="input-group">
              <input
                [type]="showPassword() ? 'text' : 'password'"
                class="form-control"
                maxlength="10"
                placeholder="Ej. Clave2026_"
                [ngModel]="newPassword()"
                (ngModelChange)="newPassword.set($event)"
                [disabled]="isSubmitting()"
              />
              <button
                type="button"
                class="btn btn-outline-secondary"
                (click)="toggleShowPassword()"
                tabindex="-1"
              >
                {{ showPassword() ? '🙈' : '👁️' }}
              </button>
            </div>
          </div>

          <div class="mb-3">
            <label class="form-label small fw-semibold">Confirmar Nueva Contraseña</label>
            <input
              [type]="showPassword() ? 'text' : 'password'"
              class="form-control"
              maxlength="10"
              placeholder="Repite la nueva contraseña"
              [ngModel]="confirmPassword()"
              (ngModelChange)="confirmPassword.set($event)"
              [disabled]="isSubmitting()"
            />
            @if (confirmPassword().length > 0 && !passwordsMatch()) {
              <small class="text-danger d-block mt-1">Las contraseñas ingresadas no coinciden.</small>
            }
          </div>

          <app-password-checklist [password]="newPassword()" />
        </div>

        <div class="card-footer bg-white border-top px-4 py-3 rounded-bottom-4 d-flex justify-content-between align-items-center gap-2">
          <button
            type="button"
            class="btn btn-outline-secondary btn-sm"
            (click)="onLogout()"
            [disabled]="isSubmitting()"
          >
            Cerrar sesión
          </button>

          <button
            type="button"
            class="btn btn-success text-white fw-semibold px-4"
            [disabled]="!canSubmit() || isSubmitting()"
            (click)="onSubmit()"
          >
            {{ isSubmitting() ? 'Actualizando...' : 'Guardar y Continuar' }}
          </button>
        </div>
      </div>
    </div>
  `,
})
export class ForcePasswordChangeModalComponent {
  private readonly authService = inject(AuthClientService);
  private readonly notificationService = inject(NotificationService);
  private readonly router = inject(Router);

  readonly newPassword = signal<string>('');
  readonly confirmPassword = signal<string>('');
  readonly showPassword = signal<boolean>(false);
  readonly isSubmitting = signal<boolean>(false);
  readonly errorMessage = signal<string | null>(null);

  readonly policyStatus = computed(() => evaluatePasswordPolicy(this.newPassword()));
  readonly passwordsMatch = computed(
    () => this.newPassword().length > 0 && this.newPassword() === this.confirmPassword()
  );
  readonly canSubmit = computed(
    () => this.policyStatus().isComplete && this.passwordsMatch()
  );

  toggleShowPassword(): void {
    this.showPassword.update((v) => !v);
  }

  onSubmit(): void {
    if (!this.canSubmit() || this.isSubmitting()) {
      return;
    }

    this.isSubmitting.set(true);
    this.errorMessage.set(null);

    this.authService
      .forceChangePassword({
        new_password: this.newPassword(),
        new_password_confirmation: this.confirmPassword(),
      })
      .subscribe({
        next: () => {
          this.isSubmitting.set(false);
          this.notificationService.success(
            'Contraseña Actualizada',
            'Tu clave personal quedó configurada. Ya puedes operar con normalidad en la tienda.'
          );
        },
        error: (err) => {
          this.isSubmitting.set(false);
          const msg =
            err?.error?.message ||
            err?.error?.error ||
            'No fue posible actualizar la contraseña. Verifica los requisitos.';
          this.errorMessage.set(msg);
        },
      });
  }

  onLogout(): void {
    this.authService.logout().subscribe({
      complete: () => {
        this.router.navigate(['/login']);
      },
    });
  }
}
