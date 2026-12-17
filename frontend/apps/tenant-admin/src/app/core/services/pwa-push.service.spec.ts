import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { SwPush } from '@angular/service-worker';
import { BehaviorSubject } from 'rxjs';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { PwaPushService } from './pwa-push.service';

describe('PwaPushService', () => {
  let service: PwaPushService;
  let httpMock: HttpTestingController;

  const mockSubscription = {
    endpoint: 'https://push.example.test/sub/123',
    toJSON: () => ({
      endpoint: 'https://push.example.test/sub/123',
      keys: { p256dh: 'test-p256dh', auth: 'test-auth' },
    }),
  };

  const subscription$ = new BehaviorSubject<any>(null);
  const mockSwPush = {
    isEnabled: true,
    subscription: subscription$.asObservable(),
    requestSubscription: vi.fn().mockImplementation(async () => {
      subscription$.next(mockSubscription);
      return mockSubscription;
    }),
    unsubscribe: vi.fn().mockImplementation(async () => {
      subscription$.next(null);
    }),
  };

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: SwPush, useValue: mockSwPush },
      ],
    });
    service = TestBed.inject(PwaPushService);
    httpMock = TestBed.inject(HttpTestingController);
  });

  afterEach(() => {
    httpMock.verify();
  });

  it('consulta el estado de suscripciones push del usuario autenticado', async () => {
    const promise = service.refreshStatus();
    const req = httpMock.expectOne((r) => r.url.endsWith('/v1/admin/push/status'));
    expect(req.request.method).toBe('GET');
    expect(req.request.withCredentials).toBe(true);
    req.flush({ status: 'success', data: { enabled: true, subscribed_devices: 2 } });

    await promise;
    expect(service.serverEnabled()).toBe(true);
    expect(service.subscribedDevices()).toBe(2);
  });

  it('registra la suscripción push del dispositivo usando la llave pública VAPID', async () => {
    const promise = service.subscribeCurrentDevice('Pixel 9');

    const keyReq = httpMock.expectOne((r) => r.url.endsWith('/v1/admin/push/vapid-public-key'));
    keyReq.flush({ status: 'success', data: { enabled: true, public_key: 'BTestVapidPublicKey' } });

    await new Promise((r) => setTimeout(r, 0));
    const subReq = httpMock.expectOne((r) => r.url.endsWith('/v1/admin/push/subscribe'));
    expect(subReq.request.method).toBe('POST');
    expect(subReq.request.body.endpoint).toBe('https://push.example.test/sub/123');
    subReq.flush({ status: 'success', data: { id: 1, device_label: 'Pixel 9' } });

    await new Promise((r) => setTimeout(r, 0));
    const statusReq = httpMock.expectOne((r) => r.url.endsWith('/v1/admin/push/status'));
    statusReq.flush({ status: 'success', data: { enabled: true, subscribed_devices: 1 } });

    const ok = await promise;
    expect(ok).toBe(true);
    expect(service.isSubscribed()).toBe(true);
  });
});
