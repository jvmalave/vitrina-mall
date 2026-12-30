import { Component, inject, signal, input, output } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { HttpClient, HttpHeaders } from '@angular/common/http';
import { NotificationService } from '../../services/notification.service';
import { CartClientService } from '../../services/cart-client.service';
import { ConsolidatedCartModel } from '../../models/cart.model';

export interface LoginResponse {
  message: string;
  access_token: string;
  token_type: string;
  expires_in: number;
  user: {
    id: string;
    name?: string;
    email: string;
    id_number?: string | null;
    phone?: string | null;
    address?: string | null;
    role: string;
  };
  cart?: ConsolidatedCartModel;
}

@Component({
  selector: 'app-login-modal',
  standalone: true,
  imports: [CommonModule, FormsModule],
  templateUrl: './login-modal.component.html',
  styleUrls: ['./login-modal.component.scss']
})
export class LoginModalComponent {
  private readonly http = inject(HttpClient);
  private readonly cartService = inject(CartClientService);
  private readonly notification = inject(NotificationService);

  readonly isOpen = input<boolean>(false);
  readonly close = output<void>();
  readonly loginSuccess = output<LoginResponse>();

  readonly mode = signal<'login' | 'register' | 'forgot-request' | 'forgot-reset'>('login');
  readonly resetPin = signal<string>('');
  readonly newPassword = signal<string>('');
  readonly newPasswordConfirmation = signal<string>('');
  readonly resetNotice = signal<string | null>(null);
  readonly name = signal<string>('');
  readonly idNumber = signal<string>('');
  readonly phone = signal<string>('');
  readonly address = signal<string>('');
  readonly passwordConfirmation = signal<string>('');
  readonly email = signal<string>('cliente@elencantado.mall.local');
  readonly password = signal<string>('Password123!');
  readonly isLoading = signal<boolean>(false);
  readonly errorMessage = signal<string | null>(null);

  switchMode(nextMode: 'login' | 'register' | 'forgot-request' | 'forgot-reset'): void {
    this.mode.set(nextMode);
    this.errorMessage.set(null);
    if (nextMode === 'login' || nextMode === 'register') {
      this.resetNotice.set(null);
    }
  }

  requestForgotPin(): void {
    const cleanEmail = this.email().trim().toLowerCase();
    if (!cleanEmail) {
      this.errorMessage.set('Ingresa tu correo electrónico para enviarte el código PIN.');
      return;
    }

    this.isLoading.set(true);
    this.errorMessage.set(null);
    this.resetNotice.set(null);

    this.http.post<{
      success: boolean;
      message: string;
      data?: { pin_sent_to?: string; ttl_minutes?: number };
    }>('/api/v1/auth/forgot-password/request-pin', { email: cleanEmail }).subscribe({
      next: (res) => {
        this.isLoading.set(false);
        const dest = res?.data?.pin_sent_to || cleanEmail;
        const ttl = res?.data?.ttl_minutes ?? 15;
        this.resetNotice.set(`Si el correo existe, enviamos un PIN de 6 dígitos a ${dest} (válido por ${ttl} min).`);
        this.resetPin.set('');
        this.newPassword.set('');
        this.newPasswordConfirmation.set('');
        this.mode.set('forgot-reset');
      },
      error: (err) => {
        this.isLoading.set(false);
        this.errorMessage.set(err.error?.message || 'No fue posible enviar el código de verificación.');
      }
    });
  }

  submitForgotReset(): void {
    const cleanEmail = this.email().trim().toLowerCase();
    const cleanPin = this.resetPin().trim();
    const nextPwd = this.newPassword();
    const confirmPwd = this.newPasswordConfirmation();

    if (!cleanEmail || cleanPin.length !== 6) {
      this.errorMessage.set('Ingresa tu correo y el código PIN de 6 dígitos.');
      return;
    }
    if (nextPwd.length < 8) {
      this.errorMessage.set('La nueva contraseña debe tener al menos 8 caracteres.');
      return;
    }
    if (nextPwd !== confirmPwd) {
      this.errorMessage.set('Las contraseñas no coinciden.');
      return;
    }

    this.isLoading.set(true);
    this.errorMessage.set(null);

    this.http.post<{ success: boolean; message: string }>('/api/v1/auth/forgot-password/reset', {
      email: cleanEmail,
      pin: cleanPin,
      new_password: nextPwd,
      new_password_confirmation: confirmPwd,
    }).subscribe({
      next: (res) => {
        this.isLoading.set(false);
        this.resetPin.set('');
        this.newPassword.set('');
        this.newPasswordConfirmation.set('');
        this.password.set('');
        this.resetNotice.set(null);
        this.mode.set('login');
        void this.notification.success(
          '¡Contraseña restablecida!',
          res?.message || 'Ya puedes iniciar sesión con tu nueva contraseña.'
        );
      },
      error: (err) => {
        this.isLoading.set(false);
        this.errorMessage.set(err.error?.message || 'No fue posible restablecer la contraseña.');
      }
    });
  }

  onClose(): void {
    this.errorMessage.set(null);
    this.close.emit();
  }

  onSubmit(): void {
    if (!this.email() || !this.password()) {
      this.errorMessage.set('Por favor, ingresa correo y contraseña.');
      return;
    }

    this.isLoading.set(true);
    this.errorMessage.set(null);

    const cartToken = this.cartService.getOrCreateCartToken();
    let headers = new HttpHeaders({
      'Content-Type': 'application/json'
    });

    if (cartToken) {
      headers = headers.set('X-Cart-Session', cartToken);
    }

    const payload = {
      email: this.email(),
      password: this.password()
    };

    const isRegister = this.mode() === 'register';
    const endpoint = isRegister ? '/api/v1/auth/register' : '/api/v1/auth/login';
    const requestBody = isRegister
      ? {
          name: this.name().trim(),
          id_number: this.idNumber().trim().toUpperCase(),
          phone: this.phone().trim(),
          address: this.address().trim(),
          email: this.email().trim(),
          password: this.password(),
          password_confirmation: this.passwordConfirmation(),
        }
      : payload;

    this.http.post<LoginResponse>(endpoint, requestBody, { headers }).subscribe({
      next: (response) => {
        this.isLoading.set(false);
        if (typeof window !== 'undefined') {
          localStorage.removeItem('saas_auth_jwt');
        }

        // Si el backend retornó el carrito consolidado, actualizamos el estado reactivo
        if (response.cart) {
          this.cartService.handlePostLoginCart(response.cart);
        }

        this.loginSuccess.emit(response);
        this.onClose();

        if (isRegister) {
          void this.notification.success(
            '¡Cuenta creada con éxito!',
            `Bienvenido(a) a Vitrina Mall, ${response.user.name || response.user.email}. Ya puedes continuar con tu solicitud de crédito.`
          );
        } else {
          void this.notification.success(
            '¡Sesión iniciada!',
            `Hola de nuevo, ${response.user.name || response.user.email}.`
          );
        }
      },
      error: (err) => {
        this.isLoading.set(false);
        if (err.status === 401) {
          this.errorMessage.set('Credenciales inválidas. Revisa tu correo o contraseña.');
        } else {
          this.errorMessage.set(err.error?.message || err.error?.error || 'Error al iniciar sesión.');
        }
      }
    });
  }
}