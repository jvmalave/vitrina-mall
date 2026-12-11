import { Injectable, inject, signal, computed } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';
import { Observable, tap } from 'rxjs';
import {
  ApiResponse,
  AuditTrailLogItem,
  BcvGovernanceStatusPayload,
  BcvRateCurrent,
  BcvRateHistoryItem,
  BcvSyncAlert,
  ChainVerificationResult,
  CommunityItem,
  CreateCommunityPayload,
  ProvisionTenantPayload,
  SaasAnalyticsSummary,
  SaasPlan,
  StoreManualBcvRatePayload,
  TenantItem,
  UpdateCommunityPayload,
  UpdateSubscriptionPayload,
  UpdateTenantPayload,
  TaxRateItem,
  TaxRatesGovernancePayload,
  CreateTaxRatePayload,
  UpdateTaxRatePayload,
  AiGovernanceOverviewPayload,
  AiPlanQuotaItem,
} from '../models/superadmin.models';

/**
 * Servicio de Estado Reactivo y Cliente HTTP — Consola Central SuperAdmin.
 */
@Injectable({
  providedIn: 'root',
})
export class SuperAdminApiService {
  private readonly http = inject(HttpClient);

  private readonly apiBaseUrl =
    typeof window !== 'undefined' && window.location?.port === '4202'
      ? 'http://localhost/api/v1/saas'
      : '/api/v1/saas';

  readonly analyticsSignal = signal<SaasAnalyticsSummary | null>(null);
  readonly communitiesSignal = signal<CommunityItem[]>([]);
  readonly plansSignal = signal<SaasPlan[]>([]);
  readonly tenantsSignal = signal<TenantItem[]>([]);
  readonly auditLogsSignal = signal<AuditTrailLogItem[]>([]);
  readonly verificationResultSignal = signal<ChainVerificationResult | null>(null);
  readonly isLoadingSignal = signal<boolean>(false);

  // Signals de Gobernanza Cambiaria BCV y Contingencia
  readonly currentBcvRateSignal = signal<BcvRateCurrent | null>(null);
  readonly activeBcvAlertSignal = signal<BcvSyncAlert | null>(null);
  readonly recentBcvRatesSignal = signal<BcvRateHistoryItem[]>([]);

  // Signals de Gobernanza Tributaria (Alícuotas IVA)
  readonly taxRatesSignal = signal<TaxRateItem[]>([]);
  readonly defaultTaxRateSignal = signal<string>('16.00');

  readonly hasActiveBcvAlert = computed(() => this.activeBcvAlertSignal() !== null);

  readonly activeCommunitiesCount = computed(
    () => this.communitiesSignal().filter((c) => c.status === 'active').length
  );

  readonly activeTenantsCount = computed(
    () => this.tenantsSignal().filter((t) => t.status === 'active').length
  );

  readonly suspendedTenantsCount = computed(
    () => this.tenantsSignal().filter((t) => t.status === 'suspended').length
  );

  loadAnalyticsSummary(forceRefresh = false): Observable<ApiResponse<SaasAnalyticsSummary>> {
    let params = new HttpParams();
    if (forceRefresh) {
      params = params.set('refresh', '1');
    }
    return this.http
      .get<ApiResponse<SaasAnalyticsSummary>>(`${this.apiBaseUrl}/analytics/summary`, { params })
      .pipe(tap((res) => this.analyticsSignal.set(res.data)));
  }

  loadCommunities(): Observable<ApiResponse<CommunityItem[]>> {
    return this.http
      .get<ApiResponse<CommunityItem[]>>(`${this.apiBaseUrl}/communities`)
      .pipe(tap((res) => this.communitiesSignal.set(res.data)));
  }

  createCommunity(payload: CreateCommunityPayload): Observable<ApiResponse<CommunityItem>> {
    return this.http
      .post<ApiResponse<CommunityItem>>(`${this.apiBaseUrl}/communities`, payload)
      .pipe(
        tap((res) => {
          this.communitiesSignal.update((list) => [res.data, ...list]);
        })
      );
  }

  loadPlans(): Observable<ApiResponse<SaasPlan[]>> {
    return this.http
      .get<ApiResponse<SaasPlan[]>>(`${this.apiBaseUrl}/plans`)
      .pipe(tap((res) => this.plansSignal.set(res.data)));
  }

  loadTenants(communityId?: number, status?: string): Observable<ApiResponse<TenantItem[]>> {
    let params = new HttpParams();
    if (communityId) {
      params = params.set('community_id', communityId.toString());
    }
    if (status) {
      params = params.set('status', status);
    }
    return this.http
      .get<ApiResponse<TenantItem[]>>(`${this.apiBaseUrl}/tenants`, { params })
      .pipe(tap((res) => this.tenantsSignal.set(res.data)));
  }

  provisionTenant(payload: ProvisionTenantPayload): Observable<ApiResponse<TenantItem>> {
    return this.http
      .post<ApiResponse<TenantItem>>(`${this.apiBaseUrl}/tenants`, payload)
      .pipe(
        tap((res) => {
          this.tenantsSignal.update((list) => [res.data, ...list]);
        })
      );
  }


  updateCommunity(
    communityId: number,
    payload: UpdateCommunityPayload
  ): Observable<ApiResponse<CommunityItem>> {
    return this.http
      .put<ApiResponse<CommunityItem>>(`${this.apiBaseUrl}/communities/${communityId}`, payload)
      .pipe(
        tap((res) => {
          this.communitiesSignal.update((list) =>
            list.map((c) => (c.id === communityId ? { ...c, ...res.data } : c))
          );
        })
      );
  }

  updateTenant(
    tenantId: number,
    payload: UpdateTenantPayload
  ): Observable<ApiResponse<TenantItem>> {
    return this.http
      .put<ApiResponse<TenantItem>>(`${this.apiBaseUrl}/tenants/${tenantId}`, payload)
      .pipe(
        tap((res) => {
          this.tenantsSignal.update((list) =>
            list.map((t) =>
              t.id === tenantId
                ? {
                    ...t,
                    ...res.data,
                    primary_domain: res.data.domain ?? t.primary_domain,
                  }
                : t
            )
          );
        })
      );
  }

  updateTenantSubscription(
    tenantId: number,
    payload: UpdateSubscriptionPayload
  ): Observable<ApiResponse<TenantItem>> {
    return this.http
      .post<ApiResponse<TenantItem>>(
        `${this.apiBaseUrl}/tenants/${tenantId}/subscription`,
        payload
      )
      .pipe(
        tap((res) => {
          this.tenantsSignal.update((list) =>
            list.map((t) =>
              t.id === tenantId ? { ...t, ...res.data, status: 'active' } : t
            )
          );
        })
      );
  }
  suspendTenant(tenantId: number, reason: string): Observable<ApiResponse<TenantItem>> {
    return this.http
      .post<ApiResponse<TenantItem>>(
        `${this.apiBaseUrl}/tenants/${tenantId}/suspend`,
        { reason }
      )
      .pipe(
        tap((res) => {
          this.tenantsSignal.update((list) =>
            list.map((item) =>
              item.id === tenantId ? { ...item, ...res.data, status: 'suspended' } : item
            )
          );
        })
      );
  }

  reactivateTenant(
    tenantId: number,
    planId?: number,
    months = 1
  ): Observable<ApiResponse<TenantItem>> {
    return this.http
      .post<ApiResponse<TenantItem>>(
        `${this.apiBaseUrl}/tenants/${tenantId}/reactivate`,
        { plan_id: planId, months }
      )
      .pipe(
        tap((res) => {
          this.tenantsSignal.update((list) =>
            list.map((item) =>
              item.id === tenantId ? { ...item, ...res.data, status: 'active' } : item
            )
          );
        })
      );
  }

  loadAuditLogs(
    actionFilter?: string,
    tenantUuid?: string
  ): Observable<ApiResponse<AuditTrailLogItem[]>> {
    let params = new HttpParams();
    if (actionFilter) {
      params = params.set('action', actionFilter);
    }
    if (tenantUuid) {
      params = params.set('tenant_id', tenantUuid);
    }
    return this.http
      .get<ApiResponse<AuditTrailLogItem[]>>(`${this.apiBaseUrl}/audit/logs`, { params })
      .pipe(tap((res) => this.auditLogsSignal.set(res.data)));
  }

  verifyForensicChain(): Observable<ApiResponse<ChainVerificationResult>> {
    return this.http
      .post<ApiResponse<ChainVerificationResult>>(`${this.apiBaseUrl}/audit/verify-chain`, {})
      .pipe(tap((res) => this.verificationResultSignal.set(res.data)));
  }

  loadBcvExchangeRateStatus(): Observable<ApiResponse<BcvGovernanceStatusPayload>> {
    return this.http
      .get<ApiResponse<BcvGovernanceStatusPayload>>(`${this.apiBaseUrl}/exchange-rates/status`)
      .pipe(
        tap((res) => {
          this.currentBcvRateSignal.set(res.data.current_rate);
          this.activeBcvAlertSignal.set(res.data.active_alert);
          this.recentBcvRatesSignal.set(res.data.recent_rates ?? []);
        })
      );
  }

  saveManualBcvRate(
    payload: StoreManualBcvRatePayload
  ): Observable<ApiResponse<BcvGovernanceStatusPayload>> {
    return this.http
      .post<ApiResponse<BcvGovernanceStatusPayload>>(
        `${this.apiBaseUrl}/exchange-rates/manual`,
        payload
      )
      .pipe(
        tap((res) => {
          this.currentBcvRateSignal.set(res.data.current_rate);
          this.activeBcvAlertSignal.set(res.data.active_alert);
          this.recentBcvRatesSignal.set(res.data.recent_rates ?? []);
        })
      );
  }

  triggerBcvAutoSync(): Observable<ApiResponse<BcvGovernanceStatusPayload>> {
    return this.http
      .post<ApiResponse<BcvGovernanceStatusPayload>>(`${this.apiBaseUrl}/exchange-rates/sync`, {})
      .pipe(
        tap((res) => {
          if (res.data?.current_rate) {
            this.currentBcvRateSignal.set(res.data.current_rate);
          }
          this.activeBcvAlertSignal.set(res.data?.active_alert ?? null);
          if (res.data?.recent_rates) {
            this.recentBcvRatesSignal.set(res.data.recent_rates);
          }
        })
      );
  }

  loadTaxRates(): Observable<ApiResponse<TaxRatesGovernancePayload>> {
    return this.http
      .get<ApiResponse<TaxRatesGovernancePayload>>(`${this.apiBaseUrl}/tax-rates`)
      .pipe(
        tap((res) => {
          this.taxRatesSignal.set(res.data.tax_rates ?? []);
          this.defaultTaxRateSignal.set(res.data.default_rate ?? '16.00');
        })
      );
  }

  createTaxRate(payload: CreateTaxRatePayload): Observable<ApiResponse<TaxRateItem>> {
    return this.http
      .post<ApiResponse<TaxRateItem>>(`${this.apiBaseUrl}/tax-rates`, payload)
      .pipe(
        tap((res) => {
          this.taxRatesSignal.update((list) => [...list, res.data]);
          if (res.data.is_default) {
            this.defaultTaxRateSignal.set(res.data.rate);
          }
        })
      );
  }

  updateTaxRate(id: number, payload: UpdateTaxRatePayload): Observable<ApiResponse<TaxRateItem>> {
    return this.http
      .put<ApiResponse<TaxRateItem>>(`${this.apiBaseUrl}/tax-rates/${id}`, payload)
      .pipe(
        tap((res) => {
          this.taxRatesSignal.update((list) =>
            list.map((item) => {
              if (item.id === id) return res.data;
              return res.data.is_default ? { ...item, is_default: false } : item;
            })
          );
          if (res.data.is_default) {
            this.defaultTaxRateSignal.set(res.data.rate);
          }
        })
      );
  }

  toggleTaxRateStatus(id: number, isActive: boolean): Observable<ApiResponse<TaxRateItem>> {
    return this.http
      .patch<ApiResponse<TaxRateItem>>(`${this.apiBaseUrl}/tax-rates/${id}/toggle-status`, {
        is_active: isActive,
      })
      .pipe(
        tap((res) => {
          this.taxRatesSignal.update((list) =>
            list.map((item) => (item.id === id ? res.data : item))
          );
        })
      );
  }

  loadAiGovernanceOverview(): Observable<ApiResponse<AiGovernanceOverviewPayload>> {
    return this.http.get<ApiResponse<AiGovernanceOverviewPayload>>(`${this.apiBaseUrl}/ai/governance`);
  }

  updatePlanAiCredits(planId: number, aiMonthlyCredits: number): Observable<ApiResponse<AiPlanQuotaItem>> {
    return this.http.put<ApiResponse<AiPlanQuotaItem>>(`${this.apiBaseUrl}/plans/${planId}/ai-credits`, {
      ai_monthly_credits: aiMonthlyCredits,
    });
  }

  updateTenantAiCredits(
    tenantId: number,
    payload: { monthly_quota?: number; reset_to_plan?: boolean }
  ): Observable<ApiResponse<unknown>> {
    return this.http.post<ApiResponse<unknown>>(`${this.apiBaseUrl}/tenants/${tenantId}/ai-credits`, payload);
  }
}
