import { HttpErrorResponse, HttpInterceptorFn } from '@angular/common/http';
import { inject } from '@angular/core';
import { Router } from '@angular/router';
import { catchError, throwError } from 'rxjs';
import { AuthClientService } from '../services/auth-client.service';

export const tenantInterceptor: HttpInterceptorFn = (req, next) => {
  const router = inject(Router);
  const authService = inject(AuthClientService);
  let tenantDomain = 'calzados.elencantado.mall.local';
  let jwtToken: string | null = null;

  if (typeof window !== 'undefined') {
    const host = window.location?.hostname?.toLowerCase().trim() || '';
    if (host && host !== 'localhost' && host !== '127.0.0.1' && host.endsWith('.mall.local')) {
      tenantDomain = host.replace(/^admin\./i, '');
    } else {
      const storedDomain = window.localStorage?.getItem('tenant_domain');
      if (storedDomain) {
        tenantDomain = storedDomain.replace(/^admin\./i, '');
      }
    }

    jwtToken = window.localStorage?.getItem('saas_tenant_admin_jwt') || null;
  }

  const headers: Record<string, string> = {
    'X-Tenant-Domain': tenantDomain,
  };

  if (jwtToken && !req.headers.has('Authorization')) {
    headers['Authorization'] = `Bearer ${jwtToken}`;
  }

  const clonedRequest = req.clone({
    setHeaders: headers,
  });

  return next(clonedRequest).pipe(
    catchError((error: HttpErrorResponse) => {
      if (error.status === 401 && !req.url.includes('/auth/login')) {
        authService.clearSession();
        router.navigate(['/login']);
      } else if (error.status === 403 && error.error?.code === 'MUST_CHANGE_PASSWORD') {
        authService.enforceMustChangePassword();
      }
      return throwError(() => error);
    })
  );
};
