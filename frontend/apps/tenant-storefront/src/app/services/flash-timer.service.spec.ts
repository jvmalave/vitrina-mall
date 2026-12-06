import { TestBed } from '@angular/core/testing';
import { beforeEach, afterEach, describe, expect, it, vi } from 'vitest';
import { FlashTimerService } from './flash-timer.service';

describe('FlashTimerService (RN-E07-03.1)', () => {
  let service: FlashTimerService;

  beforeEach(() => {
    vi.useFakeTimers();
    TestBed.configureTestingModule({
      providers: [FlashTimerService],
    });
    service = TestBed.inject(FlashTimerService);
  });

  afterEach(() => {
    service.stopTimer();
    vi.useRealTimers();
  });

  it('calcula correctamente el tiempo restante compensando el desfase del reloj del cliente', () => {
    // Simular que el cliente tiene el reloj atrasado 1 hora respecto al servidor
    const clientTime = new Date('2026-11-04T12:00:00Z').getTime();
    vi.setSystemTime(clientTime);

    const serverTimeUtc = '2026-11-04T13:00:00Z'; // Servidor va 1 hora adelante
    const flashEndsAtUtc = '2026-11-04T13:05:00Z'; // Faltan 5 minutos (300 segundos)

    service.initTimer(flashEndsAtUtc, serverTimeUtc);

    expect(service.isFlashActive()).toBe(true);
    expect(service.remainingSeconds()).toBe(300);
    expect(service.formattedCountdown()).toBe('00:05:00');
  });

  it('decrementa el tiempo en cada tick y formatea en HH:MM:SS', () => {
    const baseTime = new Date('2026-11-04T12:00:00Z').getTime();
    vi.setSystemTime(baseTime);

    const serverTimeUtc = '2026-11-04T12:00:00Z';
    const flashEndsAtUtc = '2026-11-04T12:01:05Z'; // 65 segundos

    service.initTimer(flashEndsAtUtc, serverTimeUtc);

    expect(service.formattedCountdown()).toBe('00:01:05');

    // Avanzar 5 segundos en el tiempo simulado
    vi.advanceTimersByTime(5000);

    expect(service.remainingSeconds()).toBe(60);
    expect(service.formattedCountdown()).toBe('00:01:00');
  });

  it('conmuta isFlashActive a false y detiene el intervalo al llegar a cero (Zero-Reload UI Switch)', () => {
    const baseTime = new Date('2026-11-04T12:00:00Z').getTime();
    vi.setSystemTime(baseTime);

    const serverTimeUtc = '2026-11-04T12:00:00Z';
    const flashEndsAtUtc = '2026-11-04T12:00:02Z'; // 2 segundos restantes

    service.initTimer(flashEndsAtUtc, serverTimeUtc);
    expect(service.isFlashActive()).toBe(true);

    // Avanzar 3 segundos (supera los 2 restantes)
    vi.advanceTimersByTime(3000);

    expect(service.remainingSeconds()).toBe(0);
    expect(service.isFlashActive()).toBe(false);
    expect(service.formattedCountdown()).toBe('00:00:00');
  });

  it('no activa la oferta si la fecha de fin ya caducó respecto a la hora del servidor', () => {
    const baseTime = new Date('2026-11-04T12:00:00Z').getTime();
    vi.setSystemTime(baseTime);

    const serverTimeUtc = '2026-11-04T12:00:00Z';
    const flashEndsAtUtc = '2026-11-04T11:59:00Z'; // Caducó hace 1 minuto

    service.initTimer(flashEndsAtUtc, serverTimeUtc);

    expect(service.isFlashActive()).toBe(false);
    expect(service.remainingSeconds()).toBe(0);
    expect(service.formattedCountdown()).toBe('00:00:00');
  });
});