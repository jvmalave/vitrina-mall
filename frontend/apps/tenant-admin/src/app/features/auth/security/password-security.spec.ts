import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { provideRouter, Router } from '@angular/router';
import { AuthClientService } from '../../../core/services/auth-client.service';
import { NotificationService } from '../../../core/services/notification.service';
import { evaluatePasswordPolicy } from '../../../shared/components/password-checklist/password-checklist.component';
import { ForcePasswordChangeModalComponent } from './force-password-change-modal.component';
import { AccountSecurityComponent } from './account-security.component';

function createFakeJwt(payload: Record<string, unknown>): string {
  const header = btoa(JSON.stringify({ alg: 'HS256', typ: 'JWT' }));
  const body = btoa(JSON.stringify(payload));
  return `${header}.${body}.signature`;
}

describe('Seguridad de Usuarios y Gestión de Contraseñas (US-E01-05)', () => {
  let authService: AuthClientService;
  let httpMock: HttpTestingController;
  let notificationMock: {
    success: ReturnType<typeof vi.fn>;
    error: ReturnType<typeof vi.fn>;
    warning: ReturnType<typeof vi.fn>;
    toast: ReturnType<typeof vi.fn>;
  };

  beforeEach(() => {
    localStorage.clear();

    notificationMock = {
      success: vi.fn().mockResolvedValue({ isConfirmed: true }),
      error: vi.fn().mockResolvedValue({ isConfirmed: true }),
      warning: vi.fn().mockResolvedValue({ isConfirmed: true }),
      toast: vi.fn(),
    };

    TestBed.configureTestingModule({
      imports: [ForcePasswordChangeModalComponent, AccountSecurityComponent],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        { provide: NotificationService, useValue: notificationMock },
      ],
    });

    authService = TestBed.inject(AuthClientService);
    httpMock = TestBed.inject(HttpTestingController);
  });

  afterEach(() => {
    httpMock.verify();
    localStorage.clear();
  });

  it('evalúa reactivamente las 5 reglas estrictas de complejidad (6-10 chars, mayúscula, minúscula, número y *._-)', () => {
    // Inválidas
    expect(evaluatePasswordPolicy('Ab1*x').isComplete).toBe(false); // < 6 chars
    expect(evaluatePasswordPolicy('Abcdef1234*').isComplete).toBe(false); // > 10 chars
    expect(evaluatePasswordPolicy('abcd123*').isComplete).toBe(false); // sin mayúscula
    expect(evaluatePasswordPolicy('ABCD123*').isComplete).toBe(false); // sin minúscula
    expect(evaluatePasswordPolicy('Abcdefg*').isComplete).toBe(false); // sin número
    expect(evaluatePasswordPolicy('Abcd1234').isComplete).toBe(false); // sin símbolo permitido
    expect(evaluatePasswordPolicy('Abcd123!').isComplete).toBe(false); // símbolo ! prohibido

    // Válida (8 caracteres con símbolo permitido '_')
    const valid = evaluatePasswordPolicy('Nova2026_');
    expect(valid.validLength).toBe(true);
    expect(valid.hasUppercase).toBe(true);
    expect(valid.hasLowercase).toBe(true);
    expect(valid.hasNumber).toBe(true);
    expect(valid.hasAllowedSpecial).toBe(true);
    expect(valid.onlyAllowedChars).toBe(true);
    expect(valid.isComplete).toBe(true);
  });

  it('activa mustChangePassword al iniciar sesión con clave temporal y lo libera al completar ForcePasswordChangeModalComponent', () => {
    const exp = Math.floor(Date.now() / 1000) + 3600;
    const token = createFakeJwt({
      sub: 'user-123',
      tenant_id: 'tenant-abc',
      role: 'owner',
      exp,
      iat: exp - 3600,
    });

    authService.login({ email: 'owner@tienda.local', password: 'Temp1234*' }).subscribe();

    const loginReq = httpMock.expectOne('/api/v1/auth/login');
    loginReq.flush({
      access_token: token,
      token_type: 'Bearer',
      expires_in: 3600,
      must_change_password: true,
      user: {
        id: 'user-123',
        name: 'Owner Inicial',
        email: 'owner@tienda.local',
        role: 'owner',
        is_active: true,
        must_change_password: true,
        password_changed_at: null,
      },
    });

    expect(authService.isAuthenticated()).toBe(true);
    expect(authService.mustChangePassword()).toBe(true);

    const fixture = TestBed.createComponent(ForcePasswordChangeModalComponent);
    const modal = fixture.componentInstance;
    fixture.detectChanges();

    expect(modal.canSubmit()).toBe(false);

    modal.newPassword.set('Clave2026_');
    modal.confirmPassword.set('Clave2026_');
    expect(modal.canSubmit()).toBe(true);

    modal.onSubmit();

    const forceReq = httpMock.expectOne('/api/v1/auth/force-change-password');
    expect(forceReq.request.body).toEqual({
      new_password: 'Clave2026_',
      new_password_confirmation: 'Clave2026_',
    });

    forceReq.flush({
      success: true,
      message: 'Contraseña inicial actualizada exitosamente.',
      data: {
        must_change_password: false,
        password_changed_at: '2026-11-26T10:30:00Z',
      },
    });

    expect(authService.mustChangePassword()).toBe(false);
    expect(authService.passwordChangedAt()).toBe('2026-11-26T10:30:00Z');
    expect(notificationMock.success).toHaveBeenCalled();
  });

  it('orquesta la solicitud de PIN de 6 dígitos y confirma el cambio voluntario de contraseña en AccountSecurityComponent', () => {
    const fixture = TestBed.createComponent(AccountSecurityComponent);
    const component = fixture.componentInstance;
    fixture.detectChanges();

    component.onRequestPin();

    const pinReq = httpMock.expectOne('/api/v1/auth/password/request-pin');
    pinReq.flush({
      success: true,
      message: 'PIN enviado.',
      data: {
        pin_sent_to: 'ow***@tienda.local',
        expires_at_utc: '2026-11-26T11:00:00Z',
        ttl_minutes: 15,
      },
    });

    expect(component.pinInfoMessage()).toContain('ow***@tienda.local');
    expect(notificationMock.toast).toHaveBeenCalled();

    // Sanitiza entrada del PIN a 6 dígitos numéricos
    component.onPinInput('48a29b1099');
    expect(component.pin()).toBe('482910');

    component.newPassword.set('Nueva2026.');
    component.confirmPassword.set('Nueva2026.');
    expect(component.canSubmit()).toBe(true);

    component.onSubmitChange();

    const changeReq = httpMock.expectOne('/api/v1/auth/password/change');
    expect(changeReq.request.body).toEqual({
      pin: '482910',
      new_password: 'Nueva2026.',
      new_password_confirmation: 'Nueva2026.',
    });

    changeReq.flush({
      success: true,
      message: 'Contraseña actualizada.',
      data: {
        password_changed_at: '2026-11-26T10:46:00Z',
        next_eligible_at_utc: '2026-11-27T10:46:00Z',
      },
    });

    expect(component.pin()).toBe('');
    expect(component.newPassword()).toBe('');
    expect(notificationMock.success).toHaveBeenCalled();
  });
});
