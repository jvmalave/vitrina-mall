import { Component, inject } from '@angular/core';
import { CommonModule } from '@angular/common';
import { PwaInstallService } from '../../services/pwa-install.service';

@Component({
  selector: 'app-pwa-install-banner',
  standalone: true,
  imports: [CommonModule],
  templateUrl: './pwa-install-banner.component.html',
  styleUrl: './pwa-install-banner.component.scss',
})
export class PwaInstallBannerComponent {
  readonly pwaService = inject(PwaInstallService);

  async onInstallClicked(): Promise<void> {
    await this.pwaService.promptInstall();
  }

  onDismissClicked(): void {
    this.pwaService.canInstall.set(false);
  }
}