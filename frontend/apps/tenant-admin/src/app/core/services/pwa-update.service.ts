import { Injectable, OnDestroy, inject, signal } from '@angular/core';
import { SwUpdate, VersionEvent } from '@angular/service-worker';
import { Subscription } from 'rxjs';

/**
 * Controla el ciclo de vida del Service Worker (SwUpdate) en tenant-admin.
 * Notifica al comerciante cuando existe una nueva versión compilada en producción
 * y permite aplicarla con un toque sin quedar atrapado en caché antigua.
 */
@Injectable({ providedIn: 'root' })
export class PwaUpdateService implements OnDestroy {
  private readonly swUpdate = inject(SwUpdate, { optional: true });
  private readonly subscriptions = new Subscription();
  private checkIntervalId: ReturnType<typeof setInterval> | null = null;
  private visibilityListener: (() => void) | null = null;
  private initialized = false;

  readonly updateAvailable = signal<boolean>(false);
  readonly unrecoverableError = signal<boolean>(false);
  readonly isApplyingUpdate = signal<boolean>(false);

  init(): void {
    if (this.initialized || !this.swUpdate || !this.swUpdate.isEnabled) {
      return;
    }
    this.initialized = true;

    this.subscriptions.add(
      this.swUpdate.versionUpdates.subscribe((event: VersionEvent) => {
        if (event.type === 'VERSION_READY') {
          this.updateAvailable.set(true);
        }
      })
    );

    this.subscriptions.add(
      this.swUpdate.unrecoverable.subscribe(() => {
        this.unrecoverableError.set(true);
      })
    );

    // Verificación periódica cada 30 minutos para sesiones POS prolongadas
    this.checkIntervalId = setInterval(() => {
      void this.checkForUpdate();
    }, 30 * 60 * 1000);

    // Verificar también al volver a enfocar la PWA desde segundo plano en móvil
    if (typeof document !== 'undefined') {
      this.visibilityListener = () => {
        if (document.visibilityState === 'visible') {
          void this.checkForUpdate();
        }
      };
      document.addEventListener('visibilitychange', this.visibilityListener);
    }
  }

  async checkForUpdate(): Promise<boolean> {
    if (!this.swUpdate || !this.swUpdate.isEnabled) {
      return false;
    }
    try {
      return await this.swUpdate.checkForUpdate();
    } catch {
      return false;
    }
  }

  async activateUpdateAndReload(): Promise<void> {
    this.isApplyingUpdate.set(true);
    try {
      if (this.swUpdate && this.swUpdate.isEnabled) {
        await this.swUpdate.activateUpdate();
      }
    } catch {
      // Continuar con recarga para recuperar estado consistente
    } finally {
      this.reloadPage();
    }
  }

  dismissUpdateBanner(): void {
    this.updateAvailable.set(false);
  }

  protected reloadPage(): void {
    if (typeof window !== 'undefined' && window.location) {
      window.location.reload();
    }
  }

  ngOnDestroy(): void {
    this.subscriptions.unsubscribe();
    if (this.checkIntervalId !== null) {
      clearInterval(this.checkIntervalId);
      this.checkIntervalId = null;
    }
    if (this.visibilityListener && typeof document !== 'undefined') {
      document.removeEventListener('visibilitychange', this.visibilityListener);
      this.visibilityListener = null;
    }
  }
}
