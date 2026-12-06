import { inject } from '@angular/core';
import { CanActivateFn, Router, UrlTree } from '@angular/router';
import { AuthClientService } from '../services/auth-client.service';
import { NotificationService } from '../services/notification.service';
import { UserRole } from '../models/auth.model';

export const roleGuard: CanActivateFn = (route, state): boolean | UrlTree => {
  const authService = inject(AuthClientService);
  const router = inject(Router);
  const notificationService = inject(NotificationService);

  const allowedRoles = (route.data?.['roles'] as UserRole[]) || [];

  if (allowedRoles.length === 0) {
    return true;
  }

  const currentRole = authService.currentRole();

  if (allowedRoles.includes(currentRole)) {
    return true;
  }

  // Soporte defensivo para showWarning o warning según la implementación del wrapper
  const notify = notificationService as any;
  const warningMsg = 'No posees los privilegios administrativos requeridos para acceder a esta sección.';
  if (typeof notify.showWarning === 'function') {
    notify.showWarning(warningMsg);
  } else if (typeof notify.warning === 'function') {
    notify.warning('Acceso Denegado', warningMsg);
  }

  return router.createUrlTree(['/forbidden']);
};