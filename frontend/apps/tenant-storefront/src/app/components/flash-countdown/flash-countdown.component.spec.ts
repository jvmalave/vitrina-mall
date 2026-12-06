import { ComponentFixture, TestBed } from '@angular/core/testing';
import { beforeEach, afterEach, describe, expect, it, vi } from 'vitest';
import { FlashCountdownComponent } from './flash-countdown.component';
import { FlashTimerService } from '../../services/flash-timer.service';

describe('FlashCountdownComponent (UI Switch & Rendering)', () => {
  let component: FlashCountdownComponent;
  let fixture: ComponentFixture<FlashCountdownComponent>;
  let timerService: FlashTimerService;

  beforeEach(async () => {
    vi.useFakeTimers();

    await TestBed.configureTestingModule({
      imports: [FlashCountdownComponent],
      providers: [FlashTimerService],
    }).compileComponents();

    fixture = TestBed.createComponent(FlashCountdownComponent);
    component = fixture.componentInstance;
    timerService = TestBed.inject(FlashTimerService);
  });

  afterEach(() => {
    component.ngOnDestroy();
    vi.useRealTimers();
  });

  it('renderiza la insignia y el cronómetro formateado cuando la oferta flash está activa', () => {
    const baseTime = new Date('2026-11-04T12:00:00Z').getTime();
    vi.setSystemTime(baseTime);

    component.serverTimeUtc = '2026-11-04T12:00:00Z';
    component.flashEndsAt = '2026-11-04T12:05:00Z';

    component.ngOnChanges({
      flashEndsAt: {
        currentValue: component.flashEndsAt,
        previousValue: null,
        firstChange: true,
        isFirstChange: () => true,
      },
    });

    fixture.detectChanges();

    const compiled = fixture.nativeElement as HTMLElement;
    expect(compiled.querySelector('.flash-title')?.textContent).toContain('OFERTA FLASH');
    expect(compiled.querySelector('.flash-digits')?.textContent).toContain('00:05:00');
  });

  it('emite el evento expired y oculta el badge cuando el tiempo se extingue (Zero-Reload UI Switch)', () => {
    const baseTime = new Date('2026-11-04T12:00:00Z').getTime();
    vi.setSystemTime(baseTime);

    component.serverTimeUtc = '2026-11-04T12:00:00Z';
    component.flashEndsAt = '2026-11-04T12:00:02Z'; // 2 segundos restantes

    const expiredSpy = vi.fn();
    component.expired.subscribe(expiredSpy);

    component.ngOnChanges({
      flashEndsAt: {
        currentValue: component.flashEndsAt,
        previousValue: null,
        firstChange: true,
        isFirstChange: () => true,
      },
    });

    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.flash-badge-container')).not.toBeNull();

    // Avanzar el reloj simulado 3 segundos para cruzar a cero
    vi.advanceTimersByTime(3000);
    fixture.detectChanges();

    expect(expiredSpy).toHaveBeenCalledTimes(1);
    expect(fixture.nativeElement.querySelector('.flash-badge-container')).toBeNull();
  });
});