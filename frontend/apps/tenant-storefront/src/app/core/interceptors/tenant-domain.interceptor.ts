import { HttpInterceptorFn } from '@angular/common/http';
import { isPlatformBrowser } from '@angular/common';
import { inject, PLATFORM_ID } from '@angular/core';

export const tenantDomainInterceptor: HttpInterceptorFn = (req, next) => {
  const platformId = inject(PLATFORM_ID);

  if (isPlatformBrowser(platformId)) {
    const host = window.location.host;
    const clonedReq = req.clone({
      withCredentials: true,
      ...(host
        ? {
            setHeaders: {
              'X-Tenant-Domain': host,
            },
          }
        : {}),
    });
    return next(clonedReq);
  }

  return next(req);
};
