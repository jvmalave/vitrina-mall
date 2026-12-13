export type UserRole = 'owner' | 'manager' | 'staff';

export interface JwtClaimsPayload {
  sub: string;
  tenant_id: string;
  community_id?: number | string;
  role: UserRole;
  exp: number;
  iat: number;
  iss?: string;
}

export interface UserSessionState {
  userId: string;
  tenantId: string;
  role: UserRole;
  name: string;
  email: string;
  isAuthenticated: boolean;
  mustChangePassword: boolean;
  canOperatePos?: boolean;
  passwordChangedAt: string | null;
}
