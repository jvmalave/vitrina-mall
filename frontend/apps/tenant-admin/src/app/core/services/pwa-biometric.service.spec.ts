import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { PwaBiometricService } from './pwa-biometric.service';

describe('PwaBiometricService', () => {
  let service: PwaBiometricService;
  let httpMock: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting()],
    });
    service = TestBed.inject(PwaBiometricService);
    httpMock = TestBed.inject(HttpTestingController);
  });

  afterEach(() => {
    httpMock.verify();
  });

  it('consulta y almacena la lista de credenciales biométricas del usuario', async () => {
    const promise = service.refreshCredentials();
    const req = httpMock.expectOne((r) => r.url.endsWith('/api/v1/auth/webauthn/credentials'));
    expect(req.request.method).toBe('GET');
    expect(req.request.withCredentials).toBe(true);

    req.flush({
      status: 'success',
      data: [{ id: 1, device_label: 'Android (Huella / Biometría)', last_used_at: null, created_at: null }],
    });

    await promise;
    expect(service.credentials().length).toBe(1);
    expect(service.credentials()[0].device_label).toBe('Android (Huella / Biometría)');
  });

  it('elimina una credencial biométrica y refresca el listado', async () => {
    const promise = service.deleteCredential(7);
    const delReq = httpMock.expectOne((r) => r.url.endsWith('/api/v1/auth/webauthn/credentials/7'));
    expect(delReq.request.method).toBe('DELETE');
    delReq.flush({ status: 'success', data: { deleted: 1 } });

    await new Promise((r) => setTimeout(r, 0));
    const listReq = httpMock.expectOne((r) => r.url.endsWith('/api/v1/auth/webauthn/credentials'));
    listReq.flush({ status: 'success', data: [] });

    await promise;
    expect(service.credentials().length).toBe(0);
  });
});
