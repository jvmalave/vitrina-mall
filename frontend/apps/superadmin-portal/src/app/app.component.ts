import { Component, OnInit, inject, signal } from '@angular/core';
import { RouterModule } from '@angular/router';
import { SuperAdminApiService } from './services/superadmin-api.service';

@Component({
  imports: [RouterModule],
  selector: 'vitrina-sa-root',
  templateUrl: './app.component.html',
  styleUrl: './app.component.scss',
})
export class AppComponent implements OnInit {
  public readonly api = inject(SuperAdminApiService);
  title = 'superadmin-portal';

  /** Estado reactivo del sidebar en escritorio (expandido 268px vs colapsado 76px) */
  public readonly isSidebarCollapsed = signal<boolean>(false);

  /** Estado reactivo del drawer lateral en pantallas móviles (< 992px) */
  public readonly isMobileDrawerOpen = signal<boolean>(false);

  ngOnInit(): void {
    // Consultar preventivamente si existe una alerta activa de sincronización BCV al abrir el portal
    this.api.loadBcvExchangeRateStatus().subscribe({
      error: () => {
        // Ignorar en entornos de prueba sin mock activo
      },
    });
  }

  public toggleSidebar(): void {
    this.isSidebarCollapsed.update((collapsed) => !collapsed);
  }

  public toggleMobileDrawer(): void {
    this.isMobileDrawerOpen.update((open) => !open);
  }

  public closeMobileDrawer(): void {
    this.isMobileDrawerOpen.set(false);
  }
}
