import { Injectable, inject, signal } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { SwPush } from '@angular/service-worker';
import { firstValueFrom } from 'rxjs';

export interface PushStatusResponse {
  status: string;
  data: {
    enabled: boolean;
    subscribed_devices: number;
  };
}

export interface PushPublicKeyResponse {
  status: string;
  data: {
    enabled: boolean;
    public_key: string | null;
  };
}

@Injectable({ providedIn: 'root' })
export class PwaPushService {
  private readonly http = inject(HttpClient);
  private readonly swPush = inject(SwPush, { optional: true });
  private readonly apiBase = '/api/v1/admin/push';

  readonly isSupported = signal<boolean>(false);
  readonly isSubscribed = signal<boolean>(false);
  readonly isBusy = signal<boolean>(false);
  readonly subscribedDevices = signal<number>(0);
  readonly serverEnabled = signal<boolean>(false);

  constructor() {
    const supported =
      typeof window !== 'undefined' &&
      'Notification' in window &&
      'serviceWorker' in navigator &&
      !!this.swPush?.isEnabled;
    this.isSupported.set(supported);
  }

  async refreshStatus(): Promise<void> {
    try {
      const res = await firstValueFrom(
        this.http.get<PushStatusResponse>(`${this.apiBase}/status`, { withCredentials: true })
      );
      this.serverEnabled.set(!!res?.data?.enabled);
      this.subscribedDevices.set(res?.data?.subscribed_devices ?? 0);

      if (this.swPush?.isEnabled) {
        const currentSub = await firstValueFrom(this.swPush.subscription);
        this.isSubscribed.set(!!currentSub);
      } else {
        this.isSubscribed.set(false);
      }
    } catch {
      this.serverEnabled.set(false);
    }
  }

  async subscribeCurrentDevice(deviceLabel?: string): Promise<boolean> {
    if (!this.swPush?.isEnabled) {
      throw new Error('El Service Worker no está activo en este contexto (requiere HTTPS o localhost).');
    }

    this.isBusy.set(true);
    try {
      const keyRes = await firstValueFrom(
        this.http.get<PushPublicKeyResponse>(`${this.apiBase}/vapid-public-key`, { withCredentials: true })
      );

      const publicKey = keyRes?.data?.public_key;
      if (!keyRes?.data?.enabled || !publicKey) {
        throw new Error('Las notificaciones push no están habilitadas en el servidor.');
      }

      const sub = await this.swPush.requestSubscription({ serverPublicKey: publicKey });
      const json = sub.toJSON();

      await firstValueFrom(
        this.http.post(
          `${this.apiBase}/subscribe`,
          {
            endpoint: json.endpoint,
            keys: {
              p256dh: json.keys?.['p256dh'],
              auth: json.keys?.['auth'],
            },
            device_label: deviceLabel || navigator.userAgent.slice(0, 80),
          },
          { withCredentials: true }
        )
      );

      this.isSubscribed.set(true);
      await this.refreshStatus();
      return true;
    } finally {
      this.isBusy.set(false);
    }
  }

  async unsubscribeCurrentDevice(): Promise<void> {
    if (!this.swPush?.isEnabled) return;

    this.isBusy.set(true);
    try {
      const currentSub = await firstValueFrom(this.swPush.subscription);
      const endpoint = currentSub?.endpoint;

      if (endpoint) {
        await firstValueFrom(
          this.http.post(`${this.apiBase}/unsubscribe`, { endpoint }, { withCredentials: true })
        );
      }

      await this.swPush.unsubscribe();
      this.isSubscribed.set(false);
      await this.refreshStatus();
    } finally {
      this.isBusy.set(false);
    }
  }

  async sendTestNotification(): Promise<{ sent: number; failed: number; expired: number }> {
    const res = await firstValueFrom(
      this.http.post<{ status: string; data: { sent: number; failed: number; expired: number } }>(
        `${this.apiBase}/test`,
        {},
        { withCredentials: true }
      )
    );
    return res.data;
  }
}
