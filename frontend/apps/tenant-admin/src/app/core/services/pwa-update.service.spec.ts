import { TestBed } from '@angular/core/testing';
import { SwUpdate, VersionEvent } from '@angular/service-worker';
import { Subject } from 'rxjs';
import { vi } from 'vitest';
import { PwaUpdateService } from './pwa-update.service';

describe('PwaUpdateService (Gestión de actualizaciones PWA con SwUpdate)', () => {
  it('opera de forma segura sin errores cuando SwUpdate no está habilitado o no se provee', () => {
    TestBed.configureTestingModule({
      providers: [PwaUpdateService],
    });

    const service = TestBed.inject(PwaUpdateService);
    service.init();

    expect(service.updateAvailable()).toBe(false);
    expect(service.unrecoverableError()).toBe(false);
  });

  it('activa el aviso de actualización al recibir VERSION_READY y permite descartarlo o aplicarlo', async () => {
    const versionUpdates$ = new Subject<VersionEvent>();
    const unrecoverable$ = new Subject<unknown>();

    const mockSwUpdate = {
      isEnabled: true,
      versionUpdates: versionUpdates$.asObservable(),
      unrecoverable: unrecoverable$.asObservable(),
      checkForUpdate: vi.fn().mockResolvedValue(true),
      activateUpdate: vi.fn().mockResolvedValue(true),
    };

    TestBed.configureTestingModule({
      providers: [
        PwaUpdateService,
        { provide: SwUpdate, useValue: mockSwUpdate },
      ],
    });

    const service = TestBed.inject(PwaUpdateService);
    const reloadSpy = vi.spyOn(service as unknown as { reloadPage: () => void }, 'reloadPage').mockImplementation(() => undefined);

    service.init();
    expect(service.updateAvailable()).toBe(false);

    versionUpdates$.next({
      type: 'VERSION_READY',
      currentVersion: { hash: 'old-hash' },
      latestVersion: { hash: 'new-hash' },
    } as VersionEvent);

    expect(service.updateAvailable()).toBe(true);

    service.dismissUpdateBanner();
    expect(service.updateAvailable()).toBe(false);

    await service.activateUpdateAndReload();
    expect(mockSwUpdate.activateUpdate).toHaveBeenCalledTimes(1);
    expect(reloadSpy).toHaveBeenCalledTimes(1);
  });
});
