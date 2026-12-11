import { Component, inject, signal, effect, OnInit, PLATFORM_ID } from '@angular/core';
import { Title } from '@angular/platform-browser';
import { CommonModule, isPlatformBrowser } from '@angular/common';
import { RouterOutlet, RouterLink, RouterLinkActive, Router  } from '@angular/router';
import { CartClientService } from './services/cart-client.service';
import { TenantConfigService } from './services/tenant-config.service';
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
  private readonly router = inject(Router);
  private readonly titleService = inject(Title);

  // Signals reactivos para el control de la interfaz PWA
  readonly isCartDrawerOpen = signal<boolean>(false);
  readonly isLoginModalOpen = signal<boolean>(false);
  readonly isAuthenticated = signal<boolean>(false);
  readonly currentUserEmail = signal<string | null>(null);

  // Signals computados expuestos por el servicio de carrito
  readonly totalItems = this.cartService.totalItems;

  // Signals de identidad del inquilino
  readonly storeName = this.tenantConfig.storeName;
  readonly communityName = this.tenantConfig.communityName;
  readonly logoUrl = this.tenantConfig.logoUrl;


  constructor() {
    effect(() => {
      const currentStore = this.storeName()?.trim();
      if (currentStore) {
        this.titleService.setTitle(`${currentStore} | Tienda | Vitrina Mall`);
      } else {
        this.titleService.setTitle('Tienda | Vitrina Mall');
      }
    });
  }

  ngOnInit(): void {
    // 1. Cargar la configuración de identidad y branding del tenant activo
    this.tenantConfig.loadTenantSettings().subscribe({
      error: (err) => console.warn('[Storefront PWA] Fallo al cargar configuración del tenant:', err)
    });

    // 2. Verificar la sesión JWT activa
    if (isPlatformBrowser(this.platformId)) {
      this.checkCurrentAuthSession();
    }
  }

  checkCurrentAuthSession(): void {
    const token = localStorage.getItem('saas_auth_jwt');
    if (token) {
      this.isAuthenticated.set(true);
    }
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
    this.closeLogin();
  }

  handleLogout(): void {
    if (isPlatformBrowser(this.platformId)) {
      localStorage.removeItem('saas_auth_jwt');
    }
    this.isAuthenticated.set(false);
    this.currentUserEmail.set(null);
  }

  getStoreInitials(): string {
    const name = this.storeName();
    if (!name) return 'VM';
    const words = name.trim().split(' ');
    if (words.length === 1) return words[0].substring(0, 2).toUpperCase();
    return (words[0][0] + words[1][0]).toUpperCase();
  }
}