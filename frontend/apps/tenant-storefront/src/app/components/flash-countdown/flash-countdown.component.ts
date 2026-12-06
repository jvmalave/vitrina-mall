import {
  ChangeDetectionStrategy,
  Component,
  EventEmitter,
  Input,
  OnChanges,
  OnDestroy,
  Output,
  SimpleChanges,
  effect,
  inject,
} from '@angular/core';
import { CommonModule } from '@angular/common';
import { FlashTimerService } from '../../services/flash-timer.service';

@Component({
  selector: 'vm-flash-countdown',
  standalone: true,
  imports: [CommonModule],
  templateUrl: './flash-countdown.component.html',
  styleUrls: ['./flash-countdown.component.scss'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class FlashCountdownComponent implements OnChanges, OnDestroy {
  public readonly timerService = inject(FlashTimerService);

  @Input() public flashEndsAt: string | null = null;
  @Input() public serverTimeUtc: string | null = null;

  @Output() public readonly expired = new EventEmitter<void>();

  private wasActive = false;

  constructor() {
    effect(() => {
      const active = this.timerService.isFlashActive();
      if (this.wasActive && !active) {
        this.expired.emit();
      }
      this.wasActive = active;
    });
  }

  public ngOnChanges(changes: SimpleChanges): void {
    if (changes['flashEndsAt'] || changes['serverTimeUtc']) {
      this.timerService.initTimer(this.flashEndsAt, this.serverTimeUtc);
    }
  }

  public ngOnDestroy(): void {
    this.timerService.stopTimer();
  }
}