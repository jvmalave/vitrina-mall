import { TestBed } from '@angular/core/testing';
import { Router, RouterStateSnapshot, ActivatedRouteSnapshot, UrlTree } from '@angular/router';
import { roleGuard } from './role.guard';
import { AuthClientService } from '../services/auth-client.service';
import { NotificationService } from '../services/notification.service';
import { signal } from '@angular/core';
import { UserRole } from '../models/auth.model';

describe('roleGuard (CanActivateFn)', () => {
  let currentRoleSignal: ReturnType<typeof signal<UserRole>>;
  let authServiceMock: { currentRole: typeof currentRoleSignal };
  let notificationServiceMock: { showWarning: ReturnType<typeof vi.fn>; warning: ReturnType<typeof vi.fn> };
  let router: Router;

  const dummyState = { url: '/settings' } as RouterStateSnapshot;

  beforeEach(() => {
    currentRoleSignal = signal<UserRole>('staff');

    authServiceMock = {
      currentRole: currentRoleSignal,
    };

    notificationServiceMock = {
      showWarning: vi.fn(),
      warning: vi.fn(),
    };

    TestBed.configureTestingModule({
      providers: [
        { provide: AuthClientService, useValue: authServiceMock },
        { provide: NotificationService, useValue: notificationServiceMock },
      ],
    });

    router = TestBed.inject(Router);
  });

  it('debe conceder acceso (true) cuando la ruta no restringe ningún rol en sus metadatos', () => {
    const routeWithoutRoles = { data: {} } as ActivatedRouteSnapshot;

    const result = TestBed.runInInjectionContext(() => roleGuard(routeWithoutRoles, dummyState));

    expect(result).toBe(true);
    expect(notificationServiceMock.showWarning).not.toHaveBeenCalled();
    expect(notificationServiceMock.warning).not.toHaveBeenCalled();
  });

  it('debe conceder acceso (true) cuando el usuario tiene un rol autorizado (owner)', () => {
    currentRoleSignal.set('owner');
    const protectedRoute = { data: { roles: ['owner', 'manager'] } } as unknown as ActivatedRouteSnapshot;

    const result = TestBed.runInInjectionContext(() => roleGuard(protectedRoute, dummyState));

    expect(result).toBe(true);
    expect(notificationServiceMock.showWarning).not.toHaveBeenCalled();
  });

  it('debe conceder acceso (true) cuando el usuario tiene un rol autorizado (manager)', () => {
    currentRoleSignal.set('manager');
    const protectedRoute = { data: { roles: ['owner', 'manager'] } } as unknown as ActivatedRouteSnapshot;

    const result = TestBed.runInInjectionContext(() => roleGuard(protectedRoute, dummyState));

    expect(result).toBe(true);
    expect(notificationServiceMock.showWarning).not.toHaveBeenCalled();
  });

  it('debe denegar el acceso a staff hacia /settings, notificar advertencia y redirigir a /forbidden', () => {
    currentRoleSignal.set('staff');
    const protectedRoute = { data: { roles: ['owner', 'manager'] } } as unknown as ActivatedRouteSnapshot;

    const result = TestBed.runInInjectionContext(() => roleGuard(protectedRoute, dummyState));

    expect(result).toBeInstanceOf(UrlTree);
    const urlTree = result as UrlTree;
    expect(urlTree.toString()).toBe('/forbidden');
    const wasWarned = notificationServiceMock.showWarning.mock.calls.length > 0 || notificationServiceMock.warning.mock.calls.length > 0;
    expect(wasWarned).toBe(true);
  });
});