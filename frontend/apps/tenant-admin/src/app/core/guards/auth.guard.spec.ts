import { TestBed } from '@angular/core/testing';
import { Router, RouterStateSnapshot, ActivatedRouteSnapshot, UrlTree } from '@angular/router';
import { authGuard } from './auth.guard';
import { AuthClientService } from '../services/auth-client.service';

describe('authGuard (CanActivateFn)', () => {
  let authServiceMock: { isTokenAlive: ReturnType<typeof vi.fn> };
  let router: Router;

  const dummyRoute = {} as ActivatedRouteSnapshot;
  const dummyState = { url: '/products/create' } as RouterStateSnapshot;

  beforeEach(() => {
    authServiceMock = {
      isTokenAlive: vi.fn(),
    };

    TestBed.configureTestingModule({
      providers: [
        { provide: AuthClientService, useValue: authServiceMock },
      ],
    });

    router = TestBed.inject(Router);
  });

  it('debe permitir la navegación (true) cuando el token JWT es válido y vigente en UTC', () => {
    authServiceMock.isTokenAlive.mockReturnValue(true);

    const result = TestBed.runInInjectionContext(() => authGuard(dummyRoute, dummyState));

    expect(result).toBe(true);
  });

  it('debe bloquear la navegación y redirigir a /login preservando returnUrl cuando el token no existe', () => {
    authServiceMock.isTokenAlive.mockReturnValue(false);

    const result = TestBed.runInInjectionContext(() => authGuard(dummyRoute, dummyState));

    expect(result).toBeInstanceOf(UrlTree);
    const urlTree = result as UrlTree;
    expect(urlTree.toString()).toContain('/login?returnUrl=%2Fproducts%2Fcreate');
  });

  it('debe bloquear la navegación y redirigir a /login cuando el token ha expirado temporalmente', () => {
    authServiceMock.isTokenAlive.mockReturnValue(false);

    const expiredState = { url: '/settings' } as RouterStateSnapshot;
    const result = TestBed.runInInjectionContext(() => authGuard(dummyRoute, expiredState));

    expect(result).toBeInstanceOf(UrlTree);
    const urlTree = result as UrlTree;
    expect(urlTree.toString()).toContain('/login?returnUrl=%2Fsettings');
  });
});