import { Component, computed, inject, OnInit, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, Router } from '@angular/router';
import { AuthClientService } from '../../../core/services/auth-client.service';
import { PwaBiometricService } from '../../../core/services/pwa-biometric.service';
import { NotificationService } from '../../../core/services/notification.service';
import {
  evaluatePasswordPolicy,
  PasswordChecklistComponent,
} from '../../../shared/components/password-checklist/password-checklist.component';

type AuthScreenMode = 'login' | 'forgot_request' | 'forgot_reset';

@Component({
  selector: 'app-login',
  standalone: true,
  imports: [CommonModule, FormsModule, PasswordChecklistComponent],
  templateUrl: './login.component.html',
  styleUrls: ['./login.component.scss'],
})
export class LoginComponent implements OnInit {
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly authService = inject(AuthClientService);
  private readonly notificationService = inject(NotificationService);
  readonly biometricService = inject(PwaBiometricService);

  email = '';
  password = '';
  returnUrl: string | null = null;

  readonly mode = signal<AuthScreenMode>('login');
  readonly showPassword = signal<boolean>(false);
  readonly isLoading = signal<boolean>(false);
  readonly errorMessage = signal<string | null>(null);
  readonly infoMessage = signal<string | null>(null);

  // Estado reactivo para recuperación de contraseña olvidada
  readonly recoveryEmail = signal<string>('');
  readonly recoveryPin = signal<string>('');
  readonly recoveryNewPassword = signal<string>('');
  readonly recoveryConfirmPassword = signal<string>('');
  readonly showRecoveryPassword = signal<boolean>(false);

  readonly recoveryPolicy = computed(() => evaluatePasswordPolicy(this.recoveryNewPassword()));
  readonly isRecoveryPinValid = computed(() => /^[0-9]{6}$/.test(this.recoveryPin()));
  readonly recoveryPasswordsMatch = computed(
    () =>
      this.recoveryNewPassword().length > 0 &&
      this.recoveryNewPassword() === this.recoveryConfirmPassword()
  );
  readonly canSubmitRecovery = computed(
    () =>
      this.recoveryEmail().includes('@') &&
      this.isRecoveryPinValid() &&
      this.recoveryPolicy().isComplete &&
      this.recoveryPasswordsMatch()
  );

  ngOnInit(): void {
    const queryReturnUrl = this.route.snapshot.queryParams['returnUrl'];
    if (queryReturnUrl && typeof queryReturnUrl === 'string' && queryReturnUrl !== '/forbidden') {
      this.returnUrl = queryReturnUrl;
    }
  }

  toggleLoginPassword(): void {
    this.showPassword.update((v) => !v);
  }

  toggleRecoveryPassword(): void {
    this.showRecoveryPassword.update((v) => !v);
  }

  switchToForgotPassword(): void {
    this.errorMessage.set(null);
    this.infoMessage.set(null);
    this.recoveryEmail.set((this.email || '').trim());
    this.recoveryPin.set('');
    this.recoveryNewPassword.set('');
    this.recoveryConfirmPassword.set('');
    this.mode.set('forgot_request');
  }

  switchToLogin(): void {
    this.errorMessage.set(null);
    this.infoMessage.set(null);
    this.mode.set('login');
  }

  onRecoveryPinInput(raw: string): void {
    this.recoveryPin.set((raw || '').replace(/\D/g, '').slice(0, 6));
  }

  onLogin(): void {
    if (!this.email || !this.password) {
      this.notificationService.warning('Atención', 'Por favor ingresa tus credenciales completas.');
      return;
    }

    this.isLoading.set(true);
    this.errorMessage.set(null);

    this.authService.login({ email: this.email.trim(), password: this.password }).subscribe({
      next: (res) => {
        this.isLoading.set(false);
        const role = res?.user?.role || this.authService.currentRole();
        const targetUrl = this.resolveLandingUrlByRole(role);

        this.notificationService.success('Bienvenido', 'Sesión iniciada correctamente.');
        this.router.navigateByUrl(targetUrl);
      },
      error: (err) => {
        this.isLoading.set(false);
        const errorMsg =
          err.error?.error ||
          err.error?.message ||
          'Credenciales inválidas. Verifica tu correo y contraseña.';
        this.errorMessage.set(errorMsg);
        this.notificationService.warning('Error de Autenticación', errorMsg);
      },
    });
  }

  async onBiometricLogin(): Promise<void> {
    if (this.isLoading() || this.biometricService.isBusy()) {
      return;
    }

    this.errorMessage.set(null);

    try {
      const res = await this.biometricService.authenticateWithBiometrics(
        this.email?.trim() || undefined
      );
      this.authService.completeSessionFromResponse(res);
      const role = res?.user?.role || this.authService.currentRole();
      const targetUrl = this.resolveLandingUrlByRole(role);

      this.notificationService.success('Bienvenido', 'Sesión biométrica iniciada correctamente.');
      this.router.navigateByUrl(targetUrl);
    } catch (err: any) {
      const errorMsg =
        err?.error?.error ||
        err?.error?.message ||
        err?.message ||
        'No fue posible verificar tu huella o FaceID.';
      this.errorMessage.set(errorMsg);
      this.notificationService.warning('Acceso Biométrico', errorMsg);
    }
  }

  onRequestRecoveryPin(): void {
    const targetEmail = this.recoveryEmail().trim();
    if (!targetEmail || !targetEmail.includes('@')) {
      this.notificationService.warning('Correo Requerido', 'Ingresa un correo electrónico válido.');
      return;
    }

    this.isLoading.set(true);
    this.errorMessage.set(null);

    this.authService.requestForgotPasswordPin(targetEmail).subscribe({
      next: (res) => {
        this.isLoading.set(false);
        this.infoMessage.set(
          res?.message ||
            'Si el correo corresponde a una cuenta activa, recibirás un PIN de 6 dígitos (válido por 15 minutos).'
        );
        this.mode.set('forgot_reset');
      },
      error: (err) => {
        this.isLoading.set(false);
        const msg =
          err?.error?.message || 'No fue posible procesar la solicitud de recuperación.';
        this.errorMessage.set(msg);
      },
    });
  }

  onConfirmRecoveryReset(): void {
    if (!this.canSubmitRecovery() || this.isLoading()) {
      return;
    }

    this.isLoading.set(true);
    this.errorMessage.set(null);

    this.authService
      .resetForgottenPassword({
        email: this.recoveryEmail().trim(),
        pin: this.recoveryPin(),
        new_password: this.recoveryNewPassword(),
        new_password_confirmation: this.recoveryConfirmPassword(),
      })
      .subscribe({
        next: () => {
          this.isLoading.set(false);
          this.email = this.recoveryEmail().trim();
          this.password = '';
          this.mode.set('login');
          this.notificationService.success(
            'Contraseña Restablecida',
            'Tu clave ha sido actualizada cumpliendo todos los estándares de seguridad. Ya puedes iniciar sesión.'
          );
        },
        error: (err) => {
          this.isLoading.set(false);
          const msg =
            err?.error?.message ||
            'El código PIN ingresado es inválido o ha expirado.';
          this.errorMessage.set(msg);
          this.notificationService.error('Error de Recuperación', msg);
        },
      });
  }

  private resolveLandingUrlByRole(role: string): string {
    if (role === 'staff') {
      if (
        this.returnUrl &&
        (this.returnUrl.startsWith('/products') || this.returnUrl.startsWith('/inventory'))
      ) {
        return this.returnUrl;
      }
      return '/products';
    }

    return this.returnUrl || '/dashboard';
  }
}
