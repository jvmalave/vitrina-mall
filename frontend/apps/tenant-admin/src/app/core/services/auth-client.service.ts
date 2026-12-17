import { inject, Injectable, signal, computed } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable, tap } from 'rxjs';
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

interface StoredUserMeta {
  name: string;
  email: string;
  mustChangePassword: boolean;
  passwordChangedAt: string | null;
  canOperatePos?: boolean;
}

@Injectable({
  providedIn: 'root',
})
export class AuthClientService {
  private readonly http = inject(HttpClient);
  private readonly tokenKey = 'saas_tenant_admin_jwt';
  private readonly metaKey = 'saas_tenant_admin_user_meta';
  private readonly loginEndpoint = '/api/v1/auth/login';

  private readonly sessionStateSignal = signal<UserSessionState>(this.getInitialSessionState());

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
    return s.role === "owner" || s.role === "manager" || !!s.canOperatePos;
  });

  login(credentials: { email: string; password: string }): Observable<LoginResponse> {
    return this.http.post<LoginResponse>(this.loginEndpoint, credentials).pipe(
      tap((response) => {
        const mustChange = Boolean(
          response.must_change_password ?? response.user?.must_change_password ?? false
        );
        this.saveUserMeta({
          name: response.user?.name || '',
          email: response.user?.email || credentials.email,
          mustChangePassword: mustChange,
          passwordChangedAt: response.user?.password_changed_at ?? null,
          canOperatePos: Boolean(response.user?.can_operate_pos ?? false),
        });
        this.setToken(response.access_token);
      })
    );
  }

  completeSessionFromResponse(response: LoginResponse): void {
    const mustChange = Boolean(
      response.must_change_password ?? response.user?.must_change_password ?? false
    );
    this.saveUserMeta({
      name: response.user?.name || '',
      email: response.user?.email || '',
      mustChangePassword: mustChange,
      passwordChangedAt: response.user?.password_changed_at ?? null,
      canOperatePos: Boolean(response.user?.can_operate_pos ?? false),
    });
    this.setToken(response.access_token);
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
      const meta = this.readUserMeta();
      this.saveUserMeta({
        name: meta?.name || current.name,
        email: meta?.email || current.email,
        mustChangePassword: true,
        passwordChangedAt: meta?.passwordChangedAt ?? current.passwordChangedAt,
        canOperatePos: meta?.canOperatePos ?? current.canOperatePos,
      });
      this.sessionStateSignal.update((state) => ({
        ...state,
        mustChangePassword: true,
      }));
    }
  }

  markPasswordChanged(changedAtIso: string): void {
    const current = this.sessionStateSignal();
    const meta = this.readUserMeta();
    this.saveUserMeta({
      name: meta?.name || current.name,
      email: meta?.email || current.email,
      mustChangePassword: false,
      passwordChangedAt: changedAtIso,
    });
    this.sessionStateSignal.update((state) => ({
      ...state,
      mustChangePassword: false,
      passwordChangedAt: changedAtIso,
    }));
  }

  getToken(): string | null {
    if (typeof window !== 'undefined' && window.localStorage) {
      return localStorage.getItem(this.tokenKey);
    }
    return null;
  }

  setToken(token: string): void {
    if (typeof window !== 'undefined' && window.localStorage) {
      localStorage.setItem(this.tokenKey, token);
    }
    this.refreshSessionState();
  }

  clearSession(): void {
    if (typeof window !== 'undefined' && window.localStorage) {
      localStorage.removeItem(this.tokenKey);
      localStorage.removeItem(this.metaKey);
    }
    this.sessionStateSignal.set({
      userId: '',
      tenantId: '',
      role: 'staff',
      name: '',
      email: '',
      isAuthenticated: false,
      mustChangePassword: false,
      passwordChangedAt: null,
    });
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
    const token = this.getToken();
    if (!token) return false;

    const payload = this.decodeToken(token);
    if (!payload || !payload.exp) return false;

    const nowSeconds = Math.floor(Date.now() / 1000);
    return payload.exp > nowSeconds;
  }

  refreshSessionState(): void {
    this.sessionStateSignal.set(this.getInitialSessionState());
  }

  private saveUserMeta(meta: StoredUserMeta): void {
    if (typeof window !== 'undefined' && window.localStorage) {
      window.localStorage.setItem(this.metaKey, JSON.stringify(meta));
    }
  }

  private readUserMeta(): StoredUserMeta | null {
    if (typeof window === 'undefined' || !window.localStorage) {
      return null;
    }
    try {
      const raw = window.localStorage.getItem(this.metaKey);
      return raw ? (JSON.parse(raw) as StoredUserMeta) : null;
    } catch {
      return null;
    }
  }

  private getInitialSessionState(): UserSessionState {
    const token = this.getToken();
    if (!token) {
      return {
        userId: '',
        tenantId: '',
        role: 'staff',
        name: '',
        email: '',
        isAuthenticated: false,
        mustChangePassword: false,
        passwordChangedAt: null,
      };
    }

    const payload = this.decodeToken(token);
    const nowSeconds = Math.floor(Date.now() / 1000);

    if (!payload || !payload.exp || payload.exp <= nowSeconds) {
      return {
        userId: '',
        tenantId: '',
        role: 'staff',
        name: '',
        email: '',
        isAuthenticated: false,
        mustChangePassword: false,
        passwordChangedAt: null,
      };
    }

    const meta = this.readUserMeta();

    return {
      userId: payload.sub,
      tenantId: payload.tenant_id,
      role: (payload.role as UserRole) || 'staff',
      name: meta?.name || '',
      email: meta?.email || '',
      isAuthenticated: true,
      mustChangePassword: Boolean(meta?.mustChangePassword ?? false),
      passwordChangedAt: meta?.passwordChangedAt ?? null,
      canOperatePos: Boolean(meta?.canOperatePos),
    };
  }
}
