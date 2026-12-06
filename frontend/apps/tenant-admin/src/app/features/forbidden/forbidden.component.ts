import { Component, OnInit, inject, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { HttpClient } from '@angular/common/http';
import { Router } from '@angular/router';
import { AuthClientService } from '../../core/services/auth-client.service';

@Component({
  selector: 'app-forbidden',
  standalone: true,
  imports: [CommonModule],
  templateUrl: './forbidden.component.html',
  styleUrls: ['./forbidden.component.scss'],
})
export class ForbiddenComponent implements OnInit {
  private readonly authService = inject(AuthClientService);
  private readonly http = inject(HttpClient);
  private readonly router = inject(Router);

  readonly isSessionInvalidated = signal<boolean>(false);

  ngOnInit(): void {
    if (!this.authService.isTokenAlive()) {
      this.forceLogoutToLogin();
      return;
    }

    // Validar contra el backend si el usuario fue revocado o desactivado en tiempo real
    this.http.get('/api/v1/products?per_page=1').subscribe({
      error: (err) => {
        if (err?.status === 401 || err?.error?.code === 'ACCOUNT_REVOKED_OR_INACTIVE') {
          this.forceLogoutToLogin();
        }
      },
    });
  }

  onPrimaryAction(): void {
    if (this.isSessionInvalidated() || !this.authService.isTokenAlive()) {
      this.forceLogoutToLogin();
      return;
    }

    this.router.navigate(['/products']);
  }

  forceLogoutToLogin(): void {
    this.isSessionInvalidated.set(true);
    if (typeof window !== 'undefined' && window.localStorage) {
      window.localStorage.removeItem('saas_tenant_admin_jwt');
    }
    const svc = this.authService as any;
    if (typeof svc.logout === 'function') {
      svc.logout();
    } else {
      this.router.navigate(['/login']);
    }
  }
}
