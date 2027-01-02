import { Component, computed, effect, inject, OnDestroy, OnInit, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { HttpClient } from '@angular/common/http';
import { NavigationEnd, Router, RouterLink, RouterLinkActive, RouterOutlet } from '@angular/router';
import { Subscription } from 'rxjs';
import { filter } from 'rxjs/operators';
import { AuthClientService } from './core/services/auth-client.service';
import { OrderAdminService } from './core/services/order-admin.service';
import { ProductQuestionAdminService } from './core/services/product-question-admin.service';
import { PrivateConversationAdminService } from './core/services/private-conversation-admin.service';
import { PwaAdminInstallService } from './core/services/pwa-admin-install.service';
import { PwaUpdateService } from './core/services/pwa-update.service';
import { TenantSettingsClientService } from './core/services/tenant-settings-client.service';
import { ForcePasswordChangeModalComponent } from './features/auth/security/force-password-change-modal.component';

interface TenantPublicSettingsResponse {
  success: boolean;
  data: {
    tenant_uuid: string;
    name: string;
    slug: string;
    community_name: string;
    community_slug: string;
    branding?: {
      primary_color?: string;
      secondary_color?: string;
      logo_url?: string | null;
    };
  };
}

@Component({
  selector: 'app-root',
  standalone: true,
  imports: [CommonModule, RouterOutlet, RouterLink, RouterLinkActive, ForcePasswordChangeModalComponent],
  templateUrl: './app.component.html',
  styleUrls: ['./app.component.scss'],
})
export class AppComponent implements OnInit, OnDestroy {
  private readonly http = inject(HttpClient);
  private readonly router = inject(Router);
  readonly authService = inject(AuthClientService);
  readonly orderAdminService = inject(OrderAdminService);
  readonly questionAdminService = inject(ProductQuestionAdminService);
  readonly conversationAdminService = inject(PrivateConversationAdminService);
  readonly pwaUpdate = inject(PwaUpdateService);
  readonly pwaInstall = inject(PwaAdminInstallService);
  private readonly tenantSettingsClient = inject(TenantSettingsClientService);
  private readonly subscriptions = new Subscription();
  private lastOrdersSyncUserKey = '';
  private lastQuestionsSyncUserKey = '';

  constructor() {
    effect(() => {
      const updated = this.tenantSettingsClient.settingsState();
      if (updated?.name) {
        this.tenantName.set(updated.name);
      }
      if (updated) {
        const rawLogo =
          (updated as { branding?: { logo_url?: string | null }; logo_url?: string | null }).branding?.logo_url ??
          (updated as { logo_url?: string | null }).logo_url ??
          null;
        this.tenantLogoUrl.set(typeof rawLogo === 'string' && rawLogo.trim() ? rawLogo : null);
      }
    });

    effect(() => {
      const authenticated = this.authService.isAuthenticated();
      const role = this.authService.currentRole();
      const userId = this.authService.currentUserId();

      if (!authenticated) {
        this.lastOrdersSyncUserKey = '';
        this.lastQuestionsSyncUserKey = '';
        this.orderAdminService.resetPendingCount();
        this.questionAdminService.resetPendingCount();
        this.conversationAdminService.resetUnreadSummary();
        return;
      }

      const syncKey = `${userId}:${role}`;

      if (role === 'owner' || role === 'manager') {
        if (this.lastOrdersSyncUserKey !== syncKey) {
          this.lastOrdersSyncUserKey = syncKey;
          this.orderAdminService.refreshPendingCount().subscribe();
        }
      }

      if (role === 'owner' || role === 'manager' || role === 'staff') {
        if (this.lastQuestionsSyncUserKey !== syncKey) {
          this.lastQuestionsSyncUserKey = syncKey;
          this.questionAdminService.refreshPendingCount().subscribe();
          this.conversationAdminService.refreshUnreadSummary().subscribe();
        }
      }
    });
  }

  private readonly sidebarStorageKey = 'vitrina_admin_sidebar_collapsed';

  // Estado reactivo de la identidad de la tienda activa (Inquilino)
  readonly tenantName = signal<string>('Cargando tienda...');
  readonly tenantLogoUrl = signal<string | null>(null);
  readonly communityName = signal<string>('');
  readonly storefrontUrl = signal<string>('http://calzados.elencantado.mall.local');

  // Estado reactivo de la barra lateral (Expandida vs Contraída Mini-Rail) y cajón móvil
  readonly isSidebarCollapsed = signal<boolean>(false);
  readonly isMobileDrawerOpen = signal<boolean>(false);

  // Permisos derivados para navegación inferior móvil
  readonly isManagementRole = computed(
    () => this.authService.currentRole() === 'owner' || this.authService.currentRole() === 'manager'
  );

  readonly showMobileBottomNav = computed(
    () => this.authService.isAuthenticated() && !this.authService.mustChangePassword()
  );

  readonly pendingOrdersBadge = computed(() => {
    const count = this.orderAdminService.pendingOrdersCount();
    if (count <= 0) {
      return '';
    }
    return count > 99 ? '99+' : String(count);
  });

  readonly pendingQuestionsBadge = computed(() => {
    const count =
      this.questionAdminService.pendingQuestionsCount() +
      this.conversationAdminService.unreadConversationsCount();
    if (count <= 0) {
      return '';
    }
    return count > 99 ? '99+' : String(count);
  });

  // Calcula dinámicamente las iniciales del comercio (ej. "Dulcería Dulce Bocado" -> "DD")
  readonly tenantInitials = computed(() => {
    const raw = this.tenantName().trim();
    if (!raw || raw === 'Cargando tienda...') {
      return 'VM';
    }
    const words = raw.split(/\s+/).filter(Boolean);
    if (words.length >= 2) {
      return (words[0][0] + words[1][0]).toUpperCase();
    }
    return raw.slice(0, 2).toUpperCase();
  });

  ngOnInit(): void {
    this.pwaUpdate.init();
    this.pwaInstall.init();
    this.restoreSidebarPreference();
    this.resolveFallbackFromHostname();
    this.loadTenantIdentity();

    this.subscriptions.add(
      this.router.events
        .pipe(filter((event): event is NavigationEnd => event instanceof NavigationEnd))
        .subscribe(() => {
          this.closeMobileDrawer();
        })
    );
  }

  ngOnDestroy(): void {
    this.subscriptions.unsubscribe();
  }

  toggleSidebar(): void {
    const nextState = !this.isSidebarCollapsed();
    this.isSidebarCollapsed.set(nextState);
    if (typeof window !== 'undefined' && window.localStorage) {
      window.localStorage.setItem(this.sidebarStorageKey, String(nextState));
    }
  }

  toggleMobileDrawer(): void {
    this.isMobileDrawerOpen.update((v) => !v);
  }

  closeMobileDrawer(): void {
    this.isMobileDrawerOpen.set(false);
  }

  async installPwaApp(): Promise<void> {
    await this.pwaInstall.triggerInstall();
  }

  /**
   * Hidrata la identidad comercial real del inquilino desde /api/v1/tenant/settings
   */
  loadTenantIdentity(): void {
    this.http.get<TenantPublicSettingsResponse>('/api/v1/tenant/settings').subscribe({
      next: (res) => {
        if (res?.data?.name) {
          this.tenantName.set(res.data.name);
          this.tenantLogoUrl.set(res.data.branding?.logo_url || null);
          this.communityName.set(res.data.community_name || '');
          if (typeof document !== 'undefined') {
            document.title = `${res.data.name} — Backoffice | Vitrina Mall`;
            const appleTitle = document.querySelector('meta[name="apple-mobile-web-app-title"]');
            if (appleTitle) {
              appleTitle.setAttribute('content', res.data.name.slice(0, 20));
            }
          }
        }
      },
      error: () => {
        // Conserva el nombre inferido por subdominio si ocurre error de red
      },
    });
  }

  logout(): void {
    this.closeMobileDrawer();
    this.authService.logout().subscribe({
      complete: () => {
        this.router.navigate(['/login']);
      },
    });
  }

  private restoreSidebarPreference(): void {
    if (typeof window !== 'undefined' && window.localStorage) {
      const saved = window.localStorage.getItem(this.sidebarStorageKey);
      if (saved === 'true') {
        this.isSidebarCollapsed.set(true);
      }
    }
  }

  private resolveFallbackFromHostname(): void {
    if (typeof window === 'undefined' || !window.location?.hostname) {
      return;
    }
    const cleanHost = window.location.hostname.replace(/^admin\./i, '');
    if (cleanHost.endsWith('.mall.local')) {
      const protocol = window.location.protocol || 'http:';
      this.storefrontUrl.set(`${protocol}//${cleanHost}`);
    }
    const parts = cleanHost.split('.');
    if (parts.length >= 3) {
      const slug = parts[0].replace(/-/g, ' ');
      this.tenantName.set(slug.charAt(0).toUpperCase() + slug.slice(1));
    }
  }
}
