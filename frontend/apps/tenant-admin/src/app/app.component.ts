import { Component, computed, inject, OnInit, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { HttpClient } from '@angular/common/http';
import { Router, RouterOutlet, RouterLink, RouterLinkActive } from '@angular/router';
import { effect } from '@angular/core';
import { AuthClientService } from './core/services/auth-client.service';
import { TenantSettingsClientService } from './core/services/tenant-settings-client.service';
import { PwaUpdateService } from './core/services/pwa-update.service';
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
export class AppComponent implements OnInit {
  private readonly http = inject(HttpClient);
  private readonly router = inject(Router);
  readonly authService = inject(AuthClientService);
  readonly pwaUpdate = inject(PwaUpdateService);
  private readonly tenantSettingsClient = inject(TenantSettingsClientService);

  constructor() {
    effect(() => {
      const updated = this.tenantSettingsClient.settingsState();
      if (updated?.name) {
        this.tenantName.set(updated.name);
      }
    });
  }

  private readonly sidebarStorageKey = 'vitrina_admin_sidebar_collapsed';

  // Estado reactivo de la identidad de la tienda activa (Inquilino)
  readonly tenantName = signal<string>('Cargando tienda...');
  readonly communityName = signal<string>('');
  readonly storefrontUrl = signal<string>('http://calzados.elencantado.mall.local');

  // Estado reactivo de la barra lateral (Expandida vs Contraída Mini-Rail)
  readonly isSidebarCollapsed = signal<boolean>(false);
  readonly isMobileDrawerOpen = signal<boolean>(false);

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
    this.restoreSidebarPreference();
    this.resolveFallbackFromHostname();
    this.loadTenantIdentity();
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

  /**
   * Hidrata la identidad comercial real del inquilino desde /api/v1/tenant/settings
   */
  loadTenantIdentity(): void {
    this.http.get<TenantPublicSettingsResponse>('/api/v1/tenant/settings').subscribe({
      next: (res) => {
        if (res?.data?.name) {
          this.tenantName.set(res.data.name);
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
    this.authService.clearSession();
    this.closeMobileDrawer();
    this.router.navigate(['/login']);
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
