import { TestBed } from '@angular/core/testing';
import { PLATFORM_ID } from '@angular/core';
import { describe, it, expect, beforeEach, vi } from 'vitest';
import { PwaInstallService, BeforeInstallPromptEvent } from './pwa-install.service';

describe('PwaInstallService (US-E06-01 / RN-E06-01.1)', () => {
  let service: PwaInstallService;

  // Asignación directa sin redefinir descriptor de propiedad
  const setMatchMediaMatches = (matches: boolean) => {
    window.matchMedia = vi.fn().mockImplementation((query: string) => ({
      matches,
      media: query,
      onchange: null,
      addListener: vi.fn(),
      removeListener: vi.fn(),
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
      dispatchEvent: vi.fn(),
    }));
  };

  beforeEach(() => {
    // 1. Simular entorno de navegador regular (no-standalone)
    setMatchMediaMatches(false);

    TestBed.configureTestingModule({
      providers: [
        PwaInstallService,
        { provide: PLATFORM_ID, useValue: 'browser' },
      ],
    });

    service = TestBed.inject(PwaInstallService);
  });

  it('1. Debe inicializarse con canInstall en false e isInstalled en false en modo navegador', () => {
    expect(service.canInstall()).toBe(false);
    expect(service.isInstalled()).toBe(false);
  });

  it('2. Debe capturar beforeinstallprompt, prevenir el default y conmutar canInstall a true', () => {
    const mockPromptEvent = new Event('beforeinstallprompt') as BeforeInstallPromptEvent;
    const preventDefaultSpy = vi.spyOn(mockPromptEvent, 'preventDefault');

    Object.defineProperty(mockPromptEvent, 'prompt', { value: vi.fn() });
    Object.defineProperty(mockPromptEvent, 'userChoice', {
      value: Promise.resolve({ outcome: 'accepted', platform: 'web' }),
    });

    window.dispatchEvent(mockPromptEvent);

    expect(preventDefaultSpy).toHaveBeenCalled();
    expect(service.canInstall()).toBe(true);
  });

  it('3. Debe ejecutar promptInstall(), procesar la aceptación y restablecer canInstall a false', async () => {
    const promptSpy = vi.fn().mockResolvedValue(undefined);
    const mockPromptEvent = new Event('beforeinstallprompt') as BeforeInstallPromptEvent;

    vi.spyOn(mockPromptEvent, 'preventDefault');
    Object.defineProperty(mockPromptEvent, 'prompt', { value: promptSpy });
    Object.defineProperty(mockPromptEvent, 'userChoice', {
      value: Promise.resolve({ outcome: 'accepted', platform: 'web' }),
    });

    window.dispatchEvent(mockPromptEvent);
    expect(service.canInstall()).toBe(true);

    const accepted = await service.promptInstall();

    expect(promptSpy).toHaveBeenCalled();
    expect(accepted).toBe(true);
    expect(service.canInstall()).toBe(false);
  });

  it('4. Debe actualizar isInstalled a true y canInstall a false cuando el evento appinstalled es disparado', () => {
    service.canInstall.set(true);

    const appInstalledEvent = new Event('appinstalled');
    window.dispatchEvent(appInstalledEvent);

    expect(service.canInstall()).toBe(false);
    expect(service.isInstalled()).toBe(true);
  });

  it('5. Debe inicializar isInstalled en true si la ventana ya corre en display-mode standalone', () => {
    // Simular que el navegador corre en standalone
    setMatchMediaMatches(true);

    TestBed.resetTestingModule();
    TestBed.configureTestingModule({
      providers: [
        PwaInstallService,
        { provide: PLATFORM_ID, useValue: 'browser' },
      ],
    });

    const standaloneService = TestBed.inject(PwaInstallService);
    expect(standaloneService.isInstalled()).toBe(true);
  });
});