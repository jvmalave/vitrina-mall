import { Injectable, signal, computed, OnDestroy } from '@angular/core';

export interface FlashTimeState {
  isFlashActive: boolean;
  remainingSeconds: number;
  formattedCountdown: string;
}

@Injectable({
  providedIn: 'root',
})
export class FlashTimerService implements OnDestroy {
  private timerIntervalId: ReturnType<typeof setInterval> | null = null;
  private clockOffsetMs = 0;
  private targetEndMs = 0;

  // Signal primitivo mutable interno
  private readonly _remainingSeconds = signal<number>(0);
  private readonly _isFlashActive = signal<boolean>(false);

  // Exposición pública reactiva inmutable (RN-E07-03.1)
  public readonly remainingSeconds = this._remainingSeconds.asReadonly();
  public readonly isFlashActive = this._isFlashActive.asReadonly();

  // Signal computado para formatear el cronómetro reactivamente en HH:MM:SS
  public readonly formattedCountdown = computed<string>(() => {
    const totalSeconds = this._remainingSeconds();
    if (totalSeconds <= 0) {
      return '00:00:00';
    }

    const days = Math.floor(totalSeconds / 86400);
    const hours = Math.floor((totalSeconds % 86400) / 3600);
    const minutes = Math.floor((totalSeconds % 3600) / 60);
    const seconds = totalSeconds % 60;

    const pad = (val: number): string => val.toString().padStart(2, '0');

    if (days > 0) {
      return `${days}d ${pad(hours)}:${pad(minutes)}:${pad(seconds)}`;
    }

    return `${pad(hours)}:${pad(minutes)}:${pad(seconds)}`;
  });

  /**
   * Inicializa el cronómetro calculando la compensación por desfase del servidor (RN-E07-03.1).
   *
   * @param flashEndsAtUtc Fecha y hora de fin en formato ISO 8601 UTC.
   * @param serverTimeUtc Fecha y hora actual del servidor en formato ISO 8601 UTC.
   */
  public initTimer(flashEndsAtUtc: string | null, serverTimeUtc: string | null): void {
    this.stopTimer();

    if (!flashEndsAtUtc || !serverTimeUtc) {
      this._isFlashActive.set(false);
      this._remainingSeconds.set(0);
      return;
    }

    const clientNowMs = Date.now();
    const serverMs = Date.parse(serverTimeUtc);
    this.targetEndMs = Date.parse(flashEndsAtUtc);

    if (isNaN(serverMs) || isNaN(this.targetEndMs)) {
      this._isFlashActive.set(false);
      this._remainingSeconds.set(0);
      return;
    }

    // Compensación por desfase horario entre cliente y clúster
    this.clockOffsetMs = serverMs - clientNowMs;

    this.tick();

    if (this._remainingSeconds() > 0) {
      this._isFlashActive.set(true);
      this.timerIntervalId = setInterval(() => {
        this.tick();
      }, 1000);
    } else {
      this._isFlashActive.set(false);
    }
  }

  /**
   * Ejecuta el cómputo en cada segundo y apaga la oferta al llegar a cero (Zero-Reload UI Switch).
   */
  private tick(): void {
    const synchronizedNowMs = Date.now() + this.clockOffsetMs;
    const diffMs = this.targetEndMs - synchronizedNowMs;

    if (diffMs <= 0) {
      this._remainingSeconds.set(0);
      this._isFlashActive.set(false);
      this.stopTimer();
      return;
    }

    this._remainingSeconds.set(Math.floor(diffMs / 1000));
    this._isFlashActive.set(true);
  }

  public stopTimer(): void {
    if (this.timerIntervalId !== null) {
      clearInterval(this.timerIntervalId);
      this.timerIntervalId = null;
    }
  }

  public ngOnDestroy(): void {
    this.stopTimer();
  }
}