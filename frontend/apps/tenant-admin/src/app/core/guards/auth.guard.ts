import { inject } from '@angular/core';
import { CanActivateFn, Router, UrlTree } from '@angular/router';
import { AuthClientService } from '../services/auth-client.service';

/**
 * Guard funcional que valida la autenticación sincrónica del usuario mediante JWT.
 * Regla de Negocio: RN-E05-01.2 (Invalidación Inmediata por Expiración).
 * Si el token no existe o ha expirado en UTC, cancela la navegación y redirige a /login
 * preservando la ruta solicitada en el parámetro query 'returnUrl'.
 */
export const authGuard: CanActivateFn = (route, state): boolean | UrlTree => {
  const authService = inject(AuthClientService);
  const router = inject(Router);

  // Verificación estricta de presencia física y vigencia (NOW < exp en UTC)
  if (authService.isTokenAlive()) {
    return true;
  }

  // Si la sesión caducó o no existe, redirigir a /login guardando la ruta destino
  return router.createUrlTree(['/login'], {
    queryParams: { returnUrl: state.url },
  });
};