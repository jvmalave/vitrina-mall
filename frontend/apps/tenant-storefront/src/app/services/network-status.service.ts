import { Injectable, signal, PLATFORM_ID, inject } from '@angular/core';
import { isPlatformBrowser } from '@angular/common';

@Injectable({
  providedIn: 'root',
})
export class NetworkStatusService {
  private readonly platformId = inject(PLATFORM_ID);

  // Signal reactivo para el estado de conectividad en tiempo real
  readonly isOnline = signal<boolean>(true);

  constructor() {
    if (isPlatformBrowser(this.platformId)) {
      this.isOnline.set(navigator.onLine);
      this.registerNetworkListeners();
    }
  }

  private registerNetworkListeners(): void {
    window.addEventListener('online', () => {
      this.isOnline.set(true);
    });

    window.addEventListener('offline', () => {
      this.isOnline.set(false);
    });
  }

  /**
   * Fuerza una reevaluación activa de la conexión mediante una comprobación ligera.
   */
  async checkConnection(): Promise<boolean> {
    if (!isPlatformBrowser(this.platformId)) {
      return true;
    }

    if (!navigator.onLine) {
      this.isOnline.set(false);
      return false;
    }

    try {
      // Petición ligera de control con cabecera de prevención de caché
      const response = await fetch('/favicon.ico', {
        method: 'HEAD',
        cache: 'no-store',
      });
      const online = response.ok;
      this.isOnline.set(online);
      return online;
    } catch {
      this.isOnline.set(false);
      return false;
    }
  }
}