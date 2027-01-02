import { HttpClient } from '@angular/common/http';
import { Component, inject, signal, effect, OnInit, PLATFORM_ID } from '@angular/core';
import { Title } from '@angular/platform-browser';
import { CommonModule, isPlatformBrowser } from '@angular/common';
import { RouterOutlet, RouterLink, RouterLinkActive, Router } from '@angular/router';
import { CartClientService } from './services/cart-client.service';
import { TenantConfigService } from './services/tenant-config.service';
import { PrivateMessagingClientService } from './services/private-messaging-client.service';
import { PwaInstallBannerComponent } from './components/pwa-install-banner/pwa-install-banner.component';
import { CartDrawerComponent } from './components/cart-drawer/cart-drawer.component';
import { LoginModalComponent, LoginResponse } from './components/login-modal/login-modal.component';

@Component({
  selector: 'app-root',
  standalone: true,
  imports: [
    CommonModule,
    RouterOutlet,
    RouterLink,
    RouterLinkActive,
    PwaInstallBannerComponent,
    CartDrawerComponent,
    LoginModalComponent
  ],
  templateUrl: './app.component.html',
  styleUrls: ['./app.component.scss']
})
export class AppComponent implements OnInit {
  private readonly platformId = inject(PLATFORM_ID);
  protected readonly cartService = inject(CartClientService);
  protected readonly tenantConfig = inject(TenantConfigService);
  protected readonly messagingClient = inject(PrivateMessagingClientService);
  private readonly router = inject(Router);
  private readonly titleService = inject(Title);
  private readonly http = inject(HttpClient);

  // Signals reactivos para el control de la interfaz PWA
  readonly isCartDrawerOpen = signal<boolean>(false);
  readonly isLoginModalOpen = signal<boolean>(false);
  readonly isAuthenticated = signal<boolean>(false);
  readonly currentUserEmail = signal<string | null>(null);

  // Signals computados expuestos por carrito y mensajería
  readonly totalItems = this.cartService.totalItems;
  readonly unreadMessagesCount = this.messagingClient.unreadCount;

  // Signals de identidad y gobernanza del inquilino
  readonly storeName = this.tenantConfig.storeName;
  readonly communityName = this.tenantConfig.communityName;
  readonly logoUrl = this.tenantConfig.logoUrl;
  readonly privateMessagingEnabled = this.tenantConfig.privateMessagingEnabled;

  constructor() {
    effect(() => {
      const currentStore = this.storeName()?.trim();
      if (currentStore) {
        this.titleService.setTitle(`${currentStore} | Tienda | Vitrina Mall`);
      } else {
        this.titleService.setTitle('Tienda | Vitrina Mall');
      }
    });

    // Sincronizar badge de mensajes privados solo cuando la sesión y el canal del plan están activos
    effect(() => {
      const auth = this.isAuthenticated();
      const enabled = this.privateMessagingEnabled();
      if (auth && enabled) {
        this.messagingClient.refreshUnreadCount().subscribe({
          error: () => this.messagingClient.resetUnreadCount(),
        });
      } else {
        this.messagingClient.resetUnreadCount();
      }
    });
  }

  ngOnInit(): void {
    // 1. Cargar la configuración de identidad, branding y comunicaciones del tenant activo
    this.tenantConfig.loadTenantSettings().subscribe({
      error: (err) => console.warn('[Storefront PWA] Fallo al cargar configuración del tenant:', err)
    });

    // 2. Verificar la sesión JWT activa y escuchar solicitudes de login desde checkout/comunicaciones
    if (isPlatformBrowser(this.platformId)) {
      this.checkCurrentAuthSession();
      window.addEventListener('vitrina:open-login', () => this.openLogin());
    }
  }

  checkCurrentAuthSession(): void {
    this.http.get<{
      authenticated: boolean;
      user: {
        id: string;
        name?: string;
        email: string;
        id_number?: string | null;
        phone?: string | null;
        address?: string | null;
        role: string;
      } | null;
    }>('/api/v1/auth/me').subscribe({
      next: (res) => {
        const authenticated = Boolean(res?.authenticated && res?.user);
        this.isAuthenticated.set(authenticated);
        this.currentUserEmail.set(authenticated ? (res.user?.email ?? null) : null);
        if (isPlatformBrowser(this.platformId)) {
          localStorage.removeItem('saas_auth_jwt');
          window.dispatchEvent(new CustomEvent('vitrina:auth-changed', {
            detail: { authenticated, user: authenticated ? res.user : null }
          }));
        }
      },
      error: () => {
        this.isAuthenticated.set(false);
        this.currentUserEmail.set(null);
      }
    });
  }

  openCart(): void {
    this.isCartDrawerOpen.set(true);
  }

  closeCart(): void {
    this.isCartDrawerOpen.set(false);
  }

  openLogin(): void {
    this.isLoginModalOpen.set(true);
  }

  closeLogin(): void {
    this.isLoginModalOpen.set(false);
  }

  handleProceedToCheckout(): void {
    this.closeCart();
    this.router.navigate(['/checkout']);
  }

  handleLoginSuccess(response: LoginResponse): void {
    this.isAuthenticated.set(true);
    this.currentUserEmail.set(response.user.email);
    if (isPlatformBrowser(this.platformId)) {
      window.dispatchEvent(new CustomEvent('vitrina:auth-changed', {
        detail: { authenticated: true, user: response.user }
      }));
    }
    this.closeLogin();
  }

  handleLogout(): void {
    this.http.post('/api/v1/auth/customer-logout', {}).subscribe({
      next: () => this.finishLocalLogout(),
      error: () => this.finishLocalLogout(),
    });
  }

  private finishLocalLogout(): void {
    if (isPlatformBrowser(this.platformId)) {
      localStorage.removeItem('saas_auth_jwt');
    }
    this.isAuthenticated.set(false);
    this.currentUserEmail.set(null);
    this.messagingClient.resetUnreadCount();
    if (isPlatformBrowser(this.platformId)) {
      window.dispatchEvent(new CustomEvent('vitrina:auth-changed', {
        detail: { authenticated: false, user: null }
      }));
    }
  }

  getStoreInitials(): string {
    const name = this.storeName();
    if (!name) return 'VM';
    const words = name.trim().split(' ');
    if (words.length === 1) return words[0].substring(0, 2).toUpperCase();
    return (words[0][0] + words[1][0]).toUpperCase();
  }
}
