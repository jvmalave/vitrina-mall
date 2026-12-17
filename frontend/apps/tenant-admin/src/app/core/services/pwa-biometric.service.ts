import { Injectable, inject, signal } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { firstValueFrom } from 'rxjs';

export interface BiometricCredentialItem {
  id: number;
  device_label: string | null;
  last_used_at: string | null;
  created_at: string | null;
}

@Injectable({ providedIn: 'root' })
export class PwaBiometricService {
  private readonly http = inject(HttpClient);
  private readonly apiBase = '/api/v1/auth/webauthn';

  readonly isSupported = signal<boolean>(false);
  readonly isBusy = signal<boolean>(false);
  readonly credentials = signal<BiometricCredentialItem[]>([]);

  constructor() {
    const supported =
      typeof window !== 'undefined' &&
      'PublicKeyCredential' in window &&
      !!navigator.credentials &&
      window.isSecureContext;
    this.isSupported.set(supported);
  }

  async refreshCredentials(): Promise<void> {
    try {
      const res = await firstValueFrom(
        this.http.get<{ status: string; data: BiometricCredentialItem[] }>(
          `${this.apiBase}/credentials`,
          { withCredentials: true }
        )
      );
      this.credentials.set(res?.data ?? []);
    } catch {
      this.credentials.set([]);
    }
  }

  async registerCurrentDevice(deviceLabel?: string): Promise<boolean> {
    if (!this.isSupported()) {
      throw new Error('Tu navegador o contexto actual no soporta autenticación biométrica (requiere HTTPS o localhost).');
    }

    this.isBusy.set(true);
    try {
      const optRes = await firstValueFrom(
        this.http.post<{ status: string; data: { publicKey: any } }>(
          `${this.apiBase}/register/options`,
          {},
          { withCredentials: true }
        )
      );

      const pk = optRes.data.publicKey;
      const creationOptions: PublicKeyCredentialCreationOptions = {
        ...pk,
        challenge: this.base64UrlToBuffer(pk.challenge),
        user: {
          ...pk.user,
          id: this.base64UrlToBuffer(pk.user.id),
        },
        excludeCredentials: (pk.excludeCredentials ?? []).map((c: any) => ({
          ...c,
          id: this.base64UrlToBuffer(c.id),
        })),
      };

      const cred = (await navigator.credentials.create({
        publicKey: creationOptions,
      })) as PublicKeyCredential | null;

      if (!cred) {
        throw new Error('Registro biométrico cancelado.');
      }

      const response = cred.response as AuthenticatorAttestationResponse;

      await firstValueFrom(
        this.http.post(
          `${this.apiBase}/register/verify`,
          {
            clientDataJSON: this.bufferToBase64Url(response.clientDataJSON),
            attestationObject: this.bufferToBase64Url(response.attestationObject),
            device_label: deviceLabel || this.detectDeviceLabel(),
          },
          { withCredentials: true }
        )
      );

      await this.refreshCredentials();
      return true;
    } finally {
      this.isBusy.set(false);
    }
  }

  async deleteCredential(id: number): Promise<void> {
    this.isBusy.set(true);
    try {
      await firstValueFrom(
        this.http.delete(`${this.apiBase}/credentials/${id}`, { withCredentials: true })
      );
      await this.refreshCredentials();
    } finally {
      this.isBusy.set(false);
    }
  }

  async authenticateWithBiometrics(email?: string): Promise<any> {
    if (!this.isSupported()) {
      throw new Error('La autenticación biométrica requiere HTTPS (o localhost) y un dispositivo compatible.');
    }

    this.isBusy.set(true);
    try {
      const optRes = await firstValueFrom(
        this.http.post<{ status: string; data: { challenge_token: string; publicKey: any } }>(
          `${this.apiBase}/login/options`,
          email ? { email: email.trim() } : {},
          { withCredentials: true }
        )
      );

      const { challenge_token, publicKey: pk } = optRes.data;
      const requestOptions: PublicKeyCredentialRequestOptions = {
        ...pk,
        challenge: this.base64UrlToBuffer(pk.challenge),
        allowCredentials: (pk.allowCredentials ?? []).map((c: any) => ({
          ...c,
          id: this.base64UrlToBuffer(c.id),
        })),
      };

      const assertion = (await navigator.credentials.get({
        publicKey: requestOptions,
      })) as PublicKeyCredential | null;

      if (!assertion) {
        throw new Error('Verificación biométrica cancelada.');
      }

      const response = assertion.response as AuthenticatorAssertionResponse;

      return await firstValueFrom(
        this.http.post<any>(
          `${this.apiBase}/login/verify`,
          {
            challenge_token,
            id: assertion.id,
            clientDataJSON: this.bufferToBase64Url(response.clientDataJSON),
            authenticatorData: this.bufferToBase64Url(response.authenticatorData),
            signature: this.bufferToBase64Url(response.signature),
          },
          { withCredentials: true }
        )
      );
    } finally {
      this.isBusy.set(false);
    }
  }

  private detectDeviceLabel(): string {
    const ua = navigator.userAgent || '';
    if (/Android/i.test(ua)) return 'Android (Huella / Biometría)';
    if (/iPhone|iPad/i.test(ua)) return 'iOS (FaceID / TouchID)';
    return 'Navegador WebAuthn';
  }

  private base64UrlToBuffer(base64url: string): ArrayBuffer {
    const padding = '='.repeat((4 - (base64url.length % 4)) % 4);
    const base64 = (base64url + padding).replace(/-/g, '+').replace(/_/g, '/');
    const raw = atob(base64);
    const bytes = new Uint8Array(raw.length);
    for (let i = 0; i < raw.length; i++) {
      bytes[i] = raw.charCodeAt(i);
    }
    return bytes.buffer;
  }

  private bufferToBase64Url(buffer: ArrayBuffer): string {
    const bytes = new Uint8Array(buffer);
    let binary = '';
    for (let i = 0; i < bytes.byteLength; i++) {
      binary += String.fromCharCode(bytes[i]);
    }
    return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  }
}
