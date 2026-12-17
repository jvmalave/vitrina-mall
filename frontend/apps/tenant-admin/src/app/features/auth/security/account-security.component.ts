import { Component, OnInit, computed, inject, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { AuthClientService } from '../../../core/services/auth-client.service';
import { NotificationService } from '../../../core/services/notification.service';
import { PwaPushService } from '../../../core/services/pwa-push.service';
import { PwaBiometricService } from '../../../core/services/pwa-biometric.service';
import {
  evaluatePasswordPolicy,
  PasswordChecklistComponent,
} from '../../../shared/components/password-checklist/password-checklist.component';

@Component({
  selector: 'app-account-security',
  standalone: true,
  imports: [CommonModule, FormsModule, PasswordChecklistComponent],
  template: `
    <div class="container-fluid px-0" style="max-width: 780px;">
      <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
        <div>
          <h4 class="fw-bold text-dark mb-1">Seguridad de la Cuenta</h4>
          <p class="text-muted small mb-0">
            Gestiona tu contraseña administrativa con verificación de PIN numérico de 6 dígitos.
          </p>
        </div>
        <span class="badge bg-light text-dark border px-3 py-2">
          Rol activo: <strong class="text-uppercase">{{ authService.currentRole() }}</strong>
        </span>
      </div>

      <!-- Tarjeta de Notificaciones Push PWA -->
      <div class="card border-0 shadow-sm rounded-4 mb-4">
        <div class="card-body p-3 p-md-4">
          <div class="row g-3 align-items-center">
            <div class="col-12 col-md-7">
              <div class="d-flex align-items-center gap-2 mb-1">
                <h6 class="fw-bold text-dark mb-0">🔔 Notificaciones Push en este Dispositivo</h6>
                <span class="badge" [ngClass]="pushService.isSubscribed() ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-light text-secondary border'">
                  {{ pushService.isSubscribed() ? 'Activas' : 'Inactivas' }}
                </span>
              </div>
              <p class="text-muted small mb-1">
                Recibe alertas en tiempo real cuando entren nuevos pedidos o reportes de Pago Móvil.
              </p>
              <div class="small text-secondary">
                Dispositivos vinculados en tu cuenta: <strong>{{ pushService.subscribedDevices() }}</strong>
                @if (!pushService.isSupported()) {
                  <span class="d-block text-warning-emphasis mt-1">
                    Requiere HTTPS (o localhost) y navegador compatible con Service Worker.
                  </span>
                }
              </div>
            </div>
            <div class="col-12 col-md-5 d-grid d-md-flex justify-content-md-end gap-2">
              @if (pushService.isSubscribed()) {
                <button
                  type="button"
                  class="btn btn-outline-primary btn-sm fw-semibold"
                  [disabled]="pushService.isBusy()"
                  (click)="onTestPush()"
                >
                  Probar Alerta
                </button>
                <button
                  type="button"
                  class="btn btn-outline-danger btn-sm fw-semibold"
                  [disabled]="pushService.isBusy()"
                  (click)="onTogglePush()"
                >
                  Desactivar
                </button>
              } @else {
                <button
                  type="button"
                  class="btn btn-dark btn-sm fw-semibold px-3"
                  [disabled]="pushService.isBusy() || !pushService.isSupported()"
                  (click)="onTogglePush()"
                >
                  {{ pushService.isBusy() ? 'Activando...' : 'Activar Alertas Push' }}
                </button>
              }
            </div>
          </div>
        </div>
      </div>

      <!-- Tarjeta de Acceso Biométrico (Huella / FaceID - WebAuthn) -->
      <div class="card border-0 shadow-sm rounded-4 mb-4">
        <div class="card-body p-3 p-md-4">
          <div class="row g-3 align-items-center">
            <div class="col-12 col-md-7">
              <div class="d-flex align-items-center gap-2 mb-1">
                <h6 class="fw-bold text-dark mb-0">👆 Acceso Biométrico (Huella / FaceID)</h6>
                <span class="badge" [ngClass]="biometricService.credentials().length > 0 ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-light text-secondary border'">
                  {{ biometricService.credentials().length > 0 ? biometricService.credentials().length + ' activo(s)' : 'Sin configurar' }}
                </span>
              </div>
              <p class="text-muted small mb-1">
                Inicia sesión en este dispositivo usando tu huella dactilar o reconocimiento facial sin escribir tu contraseña.
              </p>
              @if (!biometricService.isSupported()) {
                <small class="text-warning-emphasis d-block mt-1">
                  Requiere HTTPS (o localhost) y un dispositivo compatible con WebAuthn / Passkeys.
                </small>
              }
            </div>
            <div class="col-12 col-md-5 d-grid d-md-flex justify-content-md-end">
              <button
                type="button"
                class="btn btn-dark btn-sm fw-semibold px-3"
                [disabled]="biometricService.isBusy() || !biometricService.isSupported()"
                (click)="onRegisterBiometric()"
              >
                {{ biometricService.isBusy() ? 'Registrando...' : '+ Registrar este Dispositivo' }}
              </button>
            </div>
          </div>

          @if (biometricService.credentials().length > 0) {
            <div class="mt-3 pt-3 border-top d-flex flex-column gap-2">
              @for (cred of biometricService.credentials(); track cred.id) {
                <div class="d-flex align-items-center justify-content-between gap-2 p-2 rounded-3 bg-light border small">
                  <div>
                    <div class="fw-semibold text-dark">{{ cred.device_label || 'Dispositivo Biométrico' }}</div>
                    <div class="text-muted" style="font-size: 0.75rem;">
                      Último uso: {{ cred.last_used_at ? (cred.last_used_at | date: 'short') : 'Recién registrado' }}
                    </div>
                  </div>
                  <button
                    type="button"
                    class="btn btn-outline-danger btn-sm"
                    [disabled]="biometricService.isBusy()"
                    (click)="onDeleteBiometric(cred.id)"
                  >
                    Revocar
                  </button>
                </div>
              }
            </div>
          }
        </div>
      </div>

      <!-- Tarjeta de Estado de Vigencia -->
      <div class="card border-0 shadow-sm rounded-4 mb-4">
        <div class="card-body p-3 p-md-4">
          <div class="row g-3 align-items-center">
            <div class="col-md-8">
              <h6 class="fw-bold text-dark mb-1">Política de Rotación y Enfriamiento (24h UTC)</h6>
              <p class="text-muted small mb-2">
                Por seguridad, debe transcurrir un intervalo mínimo de <strong>24 horas (UTC)</strong> entre cambios de contraseña, y cada actualización requiere validar un PIN de 6 dígitos enviado a tu correo registrado.
              </p>
              <div class="small">
                <span class="text-muted">Última actualización registrada:</span>
                <strong class="ms-1 text-dark">
                  {{ authService.passwordChangedAt() ? (authService.passwordChangedAt() | date: 'medium':'UTC') + ' UTC' : 'Sin registro previo' }}
                </strong>
              </div>
            </div>
            <div class="col-12 col-md-4 d-grid d-md-block text-md-end">
              <button
                type="button"
                class="btn btn-primary px-3 fw-semibold"
                [disabled]="isRequestingPin()"
                (click)="onRequestPin()"
              >
                {{ isRequestingPin() ? 'Enviando PIN...' : '📩 Solicitar PIN por Correo' }}
              </button>
            </div>
          </div>

          @if (pinInfoMessage()) {
            <div class="alert alert-info py-2 px-3 small mt-3 mb-0">
              {{ pinInfoMessage() }}
            </div>
          }
        </div>
      </div>

      <!-- Formulario de Confirmación de Cambio de Contraseña con PIN -->
      <div class="card border-0 shadow-sm rounded-4">
        <div class="card-header bg-white border-bottom px-4 py-3 rounded-top-4">
          <h6 class="fw-bold text-dark mb-0">Actualizar Contraseña con PIN de Verificación</h6>
        </div>

        <div class="card-body p-3 p-md-4">
          @if (errorMessage()) {
            <div class="alert alert-danger py-2 px-3 small mb-3">
              {{ errorMessage() }}
            </div>
          }

          <div class="row g-3 mb-3">
            <div class="col-md-4">
              <label class="form-label small fw-semibold">PIN de 6 Dígitos</label>
              <input
                type="text"
                inputmode="numeric"
                maxlength="6"
                class="form-control fw-bold text-center"
                style="letter-spacing: 4px;"
                placeholder="000000"
                [ngModel]="pin()"
                (ngModelChange)="onPinInput($event)"
                [disabled]="isSubmitting()"
              />
              <small class="text-muted">Vigencia: 15 minutos</small>
            </div>

            <div class="col-md-4">
              <label class="form-label small fw-semibold">Nueva Contraseña</label>
              <div class="input-group">
                <input
                  [type]="showPassword() ? 'text' : 'password'"
                  class="form-control"
                  maxlength="10"
                  placeholder="6 a 10 chars"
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

            <div class="col-md-4">
              <label class="form-label small fw-semibold">Confirmar Contraseña</label>
              <input
                [type]="showPassword() ? 'text' : 'password'"
                class="form-control"
                maxlength="10"
                placeholder="Repite contraseña"
                [ngModel]="confirmPassword()"
                (ngModelChange)="confirmPassword.set($event)"
                [disabled]="isSubmitting()"
              />
              @if (confirmPassword().length > 0 && !passwordsMatch()) {
                <small class="text-danger d-block mt-1">No coincide.</small>
              }
            </div>
          </div>

          <app-password-checklist [password]="newPassword()" />

          <div class="d-grid d-md-flex justify-content-md-end mt-4">
            <button
              type="button"
              class="btn btn-warning fw-semibold px-4"
              [disabled]="!canSubmit() || isSubmitting()"
              (click)="onSubmitChange()"
            >
              {{ isSubmitting() ? 'Verificando y Guardando...' : 'Actualizar Contraseña' }}
            </button>
          </div>
        </div>
      </div>
    </div>
  `,
})
export class AccountSecurityComponent implements OnInit {
  readonly pushService = inject(PwaPushService);
  readonly biometricService = inject(PwaBiometricService);
  readonly authService = inject(AuthClientService);
  private readonly notificationService = inject(NotificationService);

  readonly pin = signal<string>('');
  readonly newPassword = signal<string>('');
  readonly confirmPassword = signal<string>('');
  readonly showPassword = signal<boolean>(false);

  readonly isRequestingPin = signal<boolean>(false);
  readonly isSubmitting = signal<boolean>(false);
  readonly pinInfoMessage = signal<string | null>(null);
  readonly errorMessage = signal<string | null>(null);

  readonly policyStatus = computed(() => evaluatePasswordPolicy(this.newPassword()));
  readonly isPinValid = computed(() => /^[0-9]{6}$/.test(this.pin()));
  readonly passwordsMatch = computed(
    () => this.newPassword().length > 0 && this.newPassword() === this.confirmPassword()
  );
  readonly canSubmit = computed(
    () => this.isPinValid() && this.policyStatus().isComplete && this.passwordsMatch()
  );

  ngOnInit(): void {
    if (this.pushService.isSupported()) {
      void this.pushService.refreshStatus();
    }
    if (this.biometricService.isSupported()) {
      void this.biometricService.refreshCredentials();
    }
  }

  async onRegisterBiometric(): Promise<void> {
    try {
      await this.biometricService.registerCurrentDevice();
      this.notificationService.toast('Acceso biométrico activado en este dispositivo', 'success');
    } catch (err: any) {
      this.notificationService.warning('Acceso Biométrico', err?.error?.message || err?.message || 'No se pudo registrar la biometría.');
    }
  }

  async onDeleteBiometric(id: number): Promise<void> {
    try {
      await this.biometricService.deleteCredential(id);
      this.notificationService.toast('Dispositivo biométrico revocado', 'info');
    } catch (err: any) {
      this.notificationService.warning('Acceso Biométrico', err?.error?.message || 'No se pudo revocar el dispositivo.');
    }
  }

  async onTogglePush(): Promise<void> {
    try {
      if (this.pushService.isSubscribed()) {
        await this.pushService.unsubscribeCurrentDevice();
        this.notificationService.toast('Notificaciones push desactivadas en este dispositivo', 'info');
      } else {
        await this.pushService.subscribeCurrentDevice();
        this.notificationService.toast('Notificaciones push activadas correctamente', 'success');
      }
    } catch (err: any) {
      this.notificationService.warning('Notificaciones Push', err?.message || 'No se pudo actualizar la suscripción.');
    }
  }

  async onTestPush(): Promise<void> {
    try {
      const res = await this.pushService.sendTestNotification();
      this.notificationService.toast(`Prueba enviada (${res.sent} entregada/s)`, 'success');
    } catch (err: any) {
      this.notificationService.warning('Prueba Push', err?.error?.message || 'No se pudo enviar la notificación de prueba.');
    }
  }

  toggleShowPassword(): void {
    this.showPassword.update((v) => !v);
  }

  onPinInput(raw: string): void {
    const digitsOnly = (raw || '').replace(/\D/g, '').slice(0, 6);
    this.pin.set(digitsOnly);
  }

  onRequestPin(): void {
    if (this.isRequestingPin()) {
      return;
    }

    this.isRequestingPin.set(true);
    this.errorMessage.set(null);

    this.authService.requestPasswordPin().subscribe({
      next: (res) => {
        this.isRequestingPin.set(false);
        const target = res?.data?.pin_sent_to || 'tu correo registrado';
        this.pinInfoMessage.set(
          `PIN de 6 dígitos enviado a ${target}. Tiene una validez estricta de 15 minutos.`
        );
        this.notificationService.toast('PIN enviado a tu correo electrónico', 'success');
      },
      error: (err) => {
        this.isRequestingPin.set(false);
        const msg =
          err?.error?.message ||
          err?.error?.error ||
          'No se pudo generar el PIN en este momento.';
        this.errorMessage.set(msg);
        this.notificationService.warning('Solicitud No Permitida', msg);
      },
    });
  }

  onSubmitChange(): void {
    if (!this.canSubmit() || this.isSubmitting()) {
      return;
    }

    this.isSubmitting.set(true);
    this.errorMessage.set(null);

    this.authService
      .changePasswordWithPin({
        pin: this.pin(),
        new_password: this.newPassword(),
        new_password_confirmation: this.confirmPassword(),
      })
      .subscribe({
        next: () => {
          this.isSubmitting.set(false);
          this.pin.set('');
          this.newPassword.set('');
          this.confirmPassword.set('');
          this.pinInfoMessage.set(null);
          this.notificationService.success(
            'Contraseña Actualizada',
            'Tu contraseña ha sido cambiada exitosamente. El próximo cambio estará disponible en 24 horas UTC.'
          );
        },
        error: (err) => {
          this.isSubmitting.set(false);
          const msg =
            err?.error?.message ||
            err?.error?.error ||
            'No fue posible validar el PIN o actualizar la contraseña.';
          this.errorMessage.set(msg);
          this.notificationService.error('Error de Verificación', msg);
        },
      });
  }
}
