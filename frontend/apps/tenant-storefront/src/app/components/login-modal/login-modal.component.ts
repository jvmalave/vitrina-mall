import { Component, inject, signal, input, output } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { HttpClient, HttpHeaders } from '@angular/common/http';
import { CartClientService } from '../../services/cart-client.service';
import { ConsolidatedCartModel } from '../../models/cart.model';

export interface LoginResponse {
  message: string;
  access_token: string;
  token_type: string;
  expires_in: number;
  user: {
    id: string;
    email: string;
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

  readonly isOpen = input<boolean>(false);
  readonly close = output<void>();
  readonly loginSuccess = output<LoginResponse>();

  readonly email = signal<string>('cliente@elencantado.mall.local');
  readonly password = signal<string>('Password123!');
  readonly isLoading = signal<boolean>(false);
  readonly errorMessage = signal<string | null>(null);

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

    this.http.post<LoginResponse>('/api/v1/auth/login', payload, { headers }).subscribe({
      next: (response) => {
        this.isLoading.set(false);
        if (typeof window !== 'undefined') {
          localStorage.setItem('saas_auth_jwt', response.access_token);
        }

        // Si el backend retornó el carrito consolidado, actualizamos el estado reactivo
        if (response.cart) {
          this.cartService.handlePostLoginCart(response.cart);
        }

        this.loginSuccess.emit(response);
        this.onClose();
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