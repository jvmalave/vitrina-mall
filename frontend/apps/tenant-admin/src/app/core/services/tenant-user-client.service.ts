import { Injectable, inject, signal } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable, tap } from 'rxjs';

export type TenantTeamRole = 'owner' | 'manager' | 'staff';

export interface TenantTeamMemberDTO {
  id: string;
  name: string;
  email: string;
  role: TenantTeamRole;
  is_active: boolean;
  can_operate_pos?: boolean;
  created_at?: string | null;
  updated_at?: string | null;
}

export interface CreateTenantTeamMemberPayload {
  name: string;
  email: string;
  password: string;
  role: TenantTeamRole;
}

export interface UpdateTenantTeamMemberPayload {
  name: string;
  email: string;
  role: TenantTeamRole;
  password?: string;
  can_operate_pos?: boolean;
}

export interface ApiTeamResponse<T> {
  status: string;
  message?: string;
  data: T;
}

@Injectable({
  providedIn: 'root',
})
export class TenantUserClientService {
  private readonly http = inject(HttpClient);
  private readonly baseUrl = '/api/v1/admin/users';

  readonly teamMembersSignal = signal<TenantTeamMemberDTO[]>([]);
  readonly isLoadingTeamSignal = signal<boolean>(false);

  loadTeamMembers(): Observable<ApiTeamResponse<TenantTeamMemberDTO[]>> {
    this.isLoadingTeamSignal.set(true);
    return this.http.get<ApiTeamResponse<TenantTeamMemberDTO[]>>(this.baseUrl).pipe(
      tap({
        next: (res) => {
          this.teamMembersSignal.set(res.data ?? []);
          this.isLoadingTeamSignal.set(false);
        },
        error: () => {
          this.isLoadingTeamSignal.set(false);
        },
      })
    );
  }

  createTeamMember(
    payload: CreateTenantTeamMemberPayload
  ): Observable<ApiTeamResponse<TenantTeamMemberDTO>> {
    return this.http
      .post<ApiTeamResponse<TenantTeamMemberDTO>>(this.baseUrl, payload)
      .pipe(
        tap((res) => {
          if (res?.data) {
            this.teamMembersSignal.update((list) => [...list, res.data]);
          }
        })
      );
  }

  updateTeamMember(
    userId: string,
    payload: UpdateTenantTeamMemberPayload
  ): Observable<ApiTeamResponse<TenantTeamMemberDTO>> {
    return this.http
      .put<ApiTeamResponse<TenantTeamMemberDTO>>(`${this.baseUrl}/${userId}`, payload)
      .pipe(
        tap((res) => {
          if (res?.data) {
            this.teamMembersSignal.update((list) =>
              list.map((m) => (m.id === userId ? res.data : m))
            );
          }
        })
      );
  }

  toggleMemberStatus(userId: string): Observable<ApiTeamResponse<TenantTeamMemberDTO>> {
    return this.http
      .patch<ApiTeamResponse<TenantTeamMemberDTO>>(
        `${this.baseUrl}/${userId}/toggle-status`,
        {}
      )
      .pipe(
        tap((res) => {
          if (res?.data) {
            this.teamMembersSignal.update((list) =>
              list.map((m) => (m.id === userId ? res.data : m))
            );
          }
        })
      );
  }

  removeTeamMember(userId: string): Observable<ApiTeamResponse<unknown>> {
    return this.http.delete<ApiTeamResponse<unknown>>(`${this.baseUrl}/${userId}`).pipe(
      tap(() => {
        this.teamMembersSignal.update((list) => list.filter((m) => m.id !== userId));
      })
    );
  }
}
