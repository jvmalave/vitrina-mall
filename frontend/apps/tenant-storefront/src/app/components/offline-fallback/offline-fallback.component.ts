import { Component, inject, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { Router } from '@angular/router';
import { NetworkStatusService } from '../../services/network-status.service';

@Component({
  selector: 'app-offline-fallback',
  standalone: true,
  imports: [CommonModule],
  templateUrl: './offline-fallback.component.html',
  styleUrl: './offline-fallback.component.scss',
})
export class OfflineFallbackComponent {
  private readonly router = inject(Router);
  private readonly networkService = inject(NetworkStatusService);

  readonly isChecking = signal<boolean>(false);

  async onRetryClicked(): Promise<void> {
    this.isChecking.set(true);
    try {
      const isConnected = await this.networkService.checkConnection();
      if (isConnected) {
        // Redirige al inicio o recarga la ruta solicitada
        await this.router.navigate(['/']);
      }
    } finally {
      this.isChecking.set(false);
    }
  }

  onBackClicked(): void {
    this.router.navigate(['/']);
  }
}