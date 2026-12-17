import { TestBed } from '@angular/core/testing';
import { vi } from 'vitest';
import { PwaAdminInstallService } from './pwa-admin-install.service';

describe('PwaAdminInstallService (Instalabilidad PWA Backoffice)', () => {
  it('captura beforeinstallprompt, habilita acción de instalación y procesa aceptación', async () => {
    TestBed.configureTestingModule({
      providers: [PwaAdminInstallService],
    });

    const service = TestBed.inject(PwaAdminInstallService);
    service.init();

    expect(service.canPromptInstall()).toBe(false);

    const promptMock = vi.fn().mockResolvedValue(undefined);
    const fakeEvent = new Event('beforeinstallprompt') as Event & {
      prompt: () => Promise<void>;
      userChoice: Promise<{ outcome: 'accepted' | 'dismissed'; platform: string }>;
      platforms: string[];
    };
    fakeEvent.prompt = promptMock;
    fakeEvent.userChoice = Promise.resolve({ outcome: 'accepted', platform: 'web' });
    fakeEvent.platforms = ['web'];

    window.dispatchEvent(fakeEvent);

    expect(service.canPromptInstall()).toBe(true);
    expect(service.canShowInstallAction()).toBe(true);

    const outcome = await service.triggerInstall();
    expect(promptMock).toHaveBeenCalledTimes(1);
    expect(outcome).toBe('accepted');
    expect(service.isStandalone()).toBe(true);
    expect(service.canPromptInstall()).toBe(false);
  });
});
