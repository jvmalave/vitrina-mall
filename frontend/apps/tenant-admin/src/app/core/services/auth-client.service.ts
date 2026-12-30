import { inject, Injectable, signal, computed } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable, tap, firstValueFrom, catchError, of, finalize } from 'rxjs';
import { JwtClaimsPayload, UserRole, UserSessionState } from '../models/auth.model';

export interface LoginResponse {
  message?: string;
  access_token: string;
  token_type: string;
  expires_in: number;
  must_change_password?: boolean;
  user?: {
    id: string;
    name: string;
    email: string;
    role: UserRole;
    is_active: boolean;
    can_operate_pos?: boolean;
    must_change_password?: boolean;
    password_changed_at?: string | null;
  };
}

export interface AdminSessionMeResponse {
  authenticated: boolean;
  expires_at?: number;
  tenant_id?: string;
  user: {
    id: string;
    name: string;
    email: string;
    role: UserRole;
    is_active: boolean;
    can_operate_pos?: boolean;
    must_change_password?: boolean;
    password_changed_at?: string | null;
  } | null;
}

export interface ForceChangePasswordResponse {
  success: boolean;
  message: string;
  data: {
    must_change_password: boolean;
    password_changed_at: string;
  };
}

export interface RequestPasswordPinResponse {
  success: boolean;
  message: string;
  data: {
    pin_sent_to: string;
    expires_at_utc: string;
    ttl_minutes: number;
  };
}

export interface ChangePasswordWithPinResponse {
  success: boolean;
  message: string;
  data: {
    password_changed_at: string;
    next_eligible_at_utc: string;
  };
}

const EMPTY_SESSION: UserSessionState = {
  userId: '',
  tenantId: '',
  role: 'staff',
  name: '',
  email: '',
  isAuthenticated: false,
  mustChangePassword: false,
  passwordChangedAt: null,
  canOperatePos: false,
};

@Injectable({
  providedIn: 'root',
})
export class AuthClientService {
  private readonly http = inject(HttpClient);
  private readonly legacyTokenKey = 'saas_tenant_admin_jwt';
  private readonly legacyMetaKey = 'saas_tenant_admin_user_meta';
  private readonly loginEndpoint = '/api/v1/auth/login';

  private sessionExpSeconds = 0;
  private readonly sessionStateSignal = signal<UserSessionState>({ ...EMPTY_SESSION });

  readonly isAuthenticated = computed(() => this.sessionStateSignal().isAuthenticated);
  readonly currentRole = computed(() => this.sessionStateSignal().role);
  readonly currentTenantId = computed(() => this.sessionStateSignal().tenantId);
  readonly currentUserId = computed(() => this.sessionStateSignal().userId);
  readonly currentUserName = computed(() => this.sessionStateSignal().name);
  readonly currentUserEmail = computed(() => this.sessionStateSignal().email);
  readonly mustChangePassword = computed(() => this.sessionStateSignal().mustChangePassword);
  readonly passwordChangedAt = computed(() => this.sessionStateSignal().passwordChangedAt);
  readonly canOperatePos = computed(() => {
    const s = this.sessionStateSignal();
    return s.role === 'owner' || s.role === 'manager' || !!s.canOperatePos;
  });

  constructor() {
    this.purgeLegacyStorage();
  }

  /**
   * Hidrata la sesión administrativa en memoria consultando la cookie HttpOnly al iniciar la app.
   */
  async hydrateSession(): Promise<boolean> {
    this.purgeLegacyStorage();
    try {
      const res = await firstValueFrom(
        this.http.get<AdminSessionMeResponse>('/api/v1/auth/admin/me').pipe(
          catchError(() => of<AdminSessionMeResponse>({ authenticated: false, user: null }))
        )
      );

      if (res?.authenticated && res.user) {
        this.sessionExpSeconds = Number(res.expires_at ?? 0);
        this.sessionStateSignal.set({
          userId: res.user.id,
          tenantId: res.tenant_id || '',
          role: res.user.role || 'staff',
          name: res.user.name || '',
          email: res.user.email || '',
          isAuthenticated: true,
          mustChangePassword: Boolean(res.user.must_change_password ?? false),
          passwordChangedAt: res.user.password_changed_at ?? null,
          canOperatePos: Boolean(res.user.can_operate_pos ?? false),
        });
        return true;
      }

      this.clearSession();
      return false;
    } catch {
      this.clearSession();
      return false;
    }
  }

  login(credentials: { email: string; password: string }): Observable<LoginResponse> {
    return this.http.post<LoginResponse>(this.loginEndpoint, credentials).pipe(
      tap((response) => {
        this.completeSessionFromResponse(response, credentials.email);
      })
    );
  }

  completeSessionFromResponse(response: LoginResponse, fallbackEmail = ''): void {
    this.purgeLegacyStorage();
    const payload = response.access_token ? this.decodeToken(response.access_token) : null;
    const mustChange = Boolean(
      response.must_change_password ?? response.user?.must_change_password ?? false
    );
    const nowSeconds = Math.floor(Date.now() / 1000);
    this.sessionExpSeconds =
      payload?.exp ?? (response.expires_in ? nowSeconds + Number(response.expires_in) : 0);

    this.sessionStateSignal.set({
      userId: response.user?.id || payload?.sub || '',
      tenantId: payload?.tenant_id || '',
      role: (response.user?.role || (payload?.role as UserRole) || 'staff') as UserRole,
      name: response.user?.name || '',
      email: response.user?.email || fallbackEmail,
      isAuthenticated: true,
      mustChangePassword: mustChange,
      passwordChangedAt: response.user?.password_changed_at ?? null,
      canOperatePos: Boolean(response.user?.can_operate_pos ?? false),
    });
  }

  logout(): Observable<{ message?: string }> {
    return this.http.post<{ message?: string }>('/api/v1/auth/admin/logout', {}).pipe(
      catchError(() => of({ message: 'Sesión cerrada localmente.' })),
      finalize(() => this.clearSession())
    );
  }

  forceChangePassword(payload: {
    new_password: string;
    new_password_confirmation: string;
  }): Observable<ForceChangePasswordResponse> {
    return this.http
      .post<ForceChangePasswordResponse>('/api/v1/auth/force-change-password', payload)
      .pipe(
        tap((res) => {
          if (res?.success) {
            this.markPasswordChanged(res.data?.password_changed_at ?? new Date().toISOString());
          }
        })
      );
  }

  requestPasswordPin(): Observable<RequestPasswordPinResponse> {
    return this.http.post<RequestPasswordPinResponse>('/api/v1/auth/password/request-pin', {});
  }

  changePasswordWithPin(payload: {
    pin: string;
    new_password: string;
    new_password_confirmation: string;
  }): Observable<ChangePasswordWithPinResponse> {
    return this.http
      .post<ChangePasswordWithPinResponse>('/api/v1/auth/password/change', payload)
      .pipe(
        tap((res) => {
          if (res?.success) {
            this.markPasswordChanged(res.data?.password_changed_at ?? new Date().toISOString());
          }
        })
      );
  }

  requestForgotPasswordPin(email: string): Observable<RequestPasswordPinResponse> {
    return this.http.post<RequestPasswordPinResponse>('/api/v1/auth/forgot-password/request-pin', {
      email: email.trim().toLowerCase(),
    });
  }

  resetForgottenPassword(payload: {
    email: string;
    pin: string;
    new_password: string;
    new_password_confirmation: string;
  }): Observable<ChangePasswordWithPinResponse> {
    return this.http.post<ChangePasswordWithPinResponse>('/api/v1/auth/forgot-password/reset', {
      ...payload,
      email: payload.email.trim().toLowerCase(),
    });
  }

  enforceMustChangePassword(): void {
    const current = this.sessionStateSignal();
    if (!current.mustChangePassword) {
      this.sessionStateSignal.update((state) => ({
        ...state,
        mustChangePassword: true,
      }));
    }
  }

  markPasswordChanged(changedAtIso: string): void {
    this.sessionStateSignal.update((state) => ({
      ...state,
      mustChangePassword: false,
      passwordChangedAt: changedAtIso,
    }));
  }

  getToken(): string | null {
    return null;
  }

  setToken(token: string): void {
    this.purgeLegacyStorage();
    const payload = this.decodeToken(token);
    if (!payload) return;
    this.sessionExpSeconds = Number(payload.exp ?? 0);
    this.sessionStateSignal.update((state) => ({
      ...state,
      userId: payload.sub || state.userId,
      tenantId: payload.tenant_id || state.tenantId,
      role: (payload.role as UserRole) || state.role,
      isAuthenticated: true,
    }));
  }

  clearSession(): void {
    this.purgeLegacyStorage();
    this.sessionExpSeconds = 0;
    this.sessionStateSignal.set({ ...EMPTY_SESSION });
  }

  decodeToken(token: string): JwtClaimsPayload | null {
    try {
      const parts = token.split('.');
      if (parts.length !== 3) return null;

      const payloadBase64 = parts[1].replace(/-/g, '+').replace(/_/g, '/');
      const decodedJson = decodeURIComponent(
        atob(payloadBase64)
          .split('')
          .map((c) => '%' + ('00' + c.charCodeAt(0).toString(16)).slice(-2))
          .join('')
      );
      return JSON.parse(decodedJson) as JwtClaimsPayload;
    } catch {
      return null;
    }
  }

  isTokenAlive(): boolean {
    if (!this.sessionStateSignal().isAuthenticated) {
      return false;
    }
    if (this.sessionExpSeconds > 0) {
      const nowSeconds = Math.floor(Date.now() / 1000);
      return this.sessionExpSeconds > nowSeconds;
    }
    return true;
  }

  refreshSessionState(): void {
    void this.hydrateSession();
  }

  private purgeLegacyStorage(): void {
    if (typeof window !== 'undefined' && window.localStorage) {
      window.localStorage.removeItem(this.legacyTokenKey);
      window.localStorage.removeItem(this.legacyMetaKey);
    }
  }
}
