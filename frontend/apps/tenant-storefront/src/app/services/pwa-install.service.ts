import { Injectable, signal, PLATFORM_ID, inject } from '@angular/core';
import { isPlatformBrowser } from '@angular/common';

// Interfaz para el evento beforeinstallprompt nativo de Chromium
export interface BeforeInstallPromptEvent extends Event {
  readonly platforms: string[];
  readonly userChoice: Promise<{
    outcome: 'accepted' | 'dismissed';
    platform: string;
  }>;
  prompt(): Promise<void>;
}

@Injectable({
  providedIn: 'root',
})
export class PwaInstallService {
  private readonly platformId = inject(PLATFORM_ID);
  private deferredPrompt: BeforeInstallPromptEvent | null = null;

  // Signals reactivos para el estado de instalación (RN-E06-01.1)
  readonly canInstall = signal<boolean>(false);
  readonly isInstalled = signal<boolean>(false);

  constructor() {
    if (isPlatformBrowser(this.platformId)) {
      this.checkIfAlreadyInstalled();
      this.listenToBeforeInstallPrompt();
      this.listenToAppInstalled();
    }
  }

  /**
   * Captura el evento beforeinstallprompt previniendo el comportamiento por defecto
   * y exponiendo el estado mediante Angular Signals.
   */
  private listenToBeforeInstallPrompt(): void {
    window.addEventListener('beforeinstallprompt', (event: Event) => {
      event.preventDefault();
      this.deferredPrompt = event as BeforeInstallPromptEvent;
      this.canInstall.set(true);
    });
  }

  /**
   * Detecta cuándo la PWA fue instalada exitosamente en el sistema operativo.
   */
  private listenToAppInstalled(): void {
    window.addEventListener('appinstalled', () => {
      this.deferredPrompt = null;
      this.canInstall.set(false);
      this.isInstalled.set(true);
    });
  }

  /**
   * Comprueba si la ventana actual se ejecuta en modo standalone (App Shell nativo).
   */
  private checkIfAlreadyInstalled(): void {
    const isStandaloneMode =
      window.matchMedia('(display-mode: standalone)').matches ||
      (navigator as unknown as { standalone?: boolean }).standalone === true;

    this.isInstalled.set(isStandaloneMode);
  }

  /**
   * Dispara el diálogo de confirmación de instalación del sistema operativo.
   */
  async promptInstall(): Promise<boolean> {
    if (!this.deferredPrompt) {
      return false;
    }

    try {
      await this.deferredPrompt.prompt();
      const choice = await this.deferredPrompt.userChoice;
      const accepted = choice.outcome === 'accepted';

      if (accepted) {
        this.canInstall.set(false);
        this.deferredPrompt = null;
      }

      return accepted;
    } catch {
      return false;
    }
  }
}