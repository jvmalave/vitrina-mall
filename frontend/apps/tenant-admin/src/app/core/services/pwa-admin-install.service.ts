import { Injectable, OnDestroy, computed, signal } from '@angular/core';

interface BeforeInstallPromptEvent extends Event {
  readonly platforms: string[];
  readonly userChoice: Promise<{ outcome: 'accepted' | 'dismissed'; platform: string }>;
  prompt(): Promise<void>;
}

/**
 * Gestiona la instalabilidad de la PWA del Backoffice (tenant-admin).
 * Captura beforeinstallprompt en navegadores Chromium/Android y detecta iOS Safari
 * para mostrar instrucciones de "Agregar a pantalla de inicio".
 */
@Injectable({ providedIn: 'root' })
export class PwaAdminInstallService implements OnDestroy {
  private deferredPrompt: BeforeInstallPromptEvent | null = null;
  private initialized = false;

  readonly isStandalone = signal<boolean>(false);
  readonly canPromptInstall = signal<boolean>(false);
  readonly isIosSafari = signal<boolean>(false);
  readonly showIosInstructions = signal<boolean>(false);

  readonly canShowInstallAction = computed(
    () => !this.isStandalone() && (this.canPromptInstall() || this.isIosSafari())
  );

  private readonly onBeforeInstallPrompt = (event: Event): void => {
    event.preventDefault();
    this.deferredPrompt = event as BeforeInstallPromptEvent;
    this.canPromptInstall.set(true);
  };

  private readonly onAppInstalled = (): void => {
    this.deferredPrompt = null;
    this.canPromptInstall.set(false);
    this.isStandalone.set(true);
    this.showIosInstructions.set(false);
  };

  init(): void {
    if (this.initialized || typeof window === 'undefined') {
      return;
    }
    this.initialized = true;

    const standaloneMatch =
      typeof window.matchMedia === 'function' &&
      window.matchMedia('(display-mode: standalone)').matches;
    const iosStandalone = Boolean(
      (window.navigator as Navigator & { standalone?: boolean }).standalone
    );

    this.isStandalone.set(standaloneMatch || iosStandalone);

    const ua = window.navigator?.userAgent || '';
    const isIos = /iPad|iPhone|iPod/.test(ua);
    const isSafari = /Safari/.test(ua) && !/CriOS|FxiOS|EdgiOS|OPiOS|Chrome/.test(ua);
    this.isIosSafari.set(isIos && isSafari && !this.isStandalone());

    window.addEventListener('beforeinstallprompt', this.onBeforeInstallPrompt);
    window.addEventListener('appinstalled', this.onAppInstalled);
  }

  async triggerInstall(): Promise<'accepted' | 'dismissed' | 'ios-guide' | 'unavailable'> {
    if (this.deferredPrompt) {
      await this.deferredPrompt.prompt();
      const choice = await this.deferredPrompt.userChoice;
      this.deferredPrompt = null;
      this.canPromptInstall.set(false);
      if (choice.outcome === 'accepted') {
        this.isStandalone.set(true);
      }
      return choice.outcome;
    }

    if (this.isIosSafari()) {
      this.showIosInstructions.update((v) => !v);
      return 'ios-guide';
    }

    return 'unavailable';
  }

  ngOnDestroy(): void {
    if (typeof window !== 'undefined' && this.initialized) {
      window.removeEventListener('beforeinstallprompt', this.onBeforeInstallPrompt);
      window.removeEventListener('appinstalled', this.onAppInstalled);
    }
  }
}
