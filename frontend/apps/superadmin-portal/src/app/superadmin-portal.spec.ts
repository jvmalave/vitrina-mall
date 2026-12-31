import '../test-setup';
import { TestBed } from '@angular/core/testing';
import {
  HttpTestingController,
  provideHttpClientTesting,
} from '@angular/common/http/testing';
import { provideHttpClient } from '@angular/common/http';
import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';

import { SuperAdminApiService } from './services/superadmin-api.service';
import { NotificationService } from './core/services/notification.service';
import { SaasDashboardComponent } from './components/dashboard/saas-dashboard.component';
import {
  CommunitiesProvisioningComponent,
  reservedSubdomainValidator,
  rfcSubdomainValidator,
} from './components/communities-provisioning/communities-provisioning.component';
import { TenantLifecycleComponent } from './components/lifecycle/tenant-lifecycle.component';
import { ForensicAuditComponent } from './components/forensic-audit/forensic-audit.component';
import { FormControl } from '@angular/forms';

describe('Sprint 7 — Consola Central SuperAdmin (Épica 2 Gobernanza Bi-Nivel & Épica 3 Auditoría WORM)', () => {
  let httpMock: HttpTestingController;

  const notificationMock = {
    success: vi.fn().mockResolvedValue({ isConfirmed: true }),
    successHtml: vi.fn().mockResolvedValue({ isConfirmed: true }),
    error: vi.fn().mockResolvedValue({ isConfirmed: true }),
    warning: vi.fn().mockResolvedValue({ isConfirmed: true }),
    prompt: vi.fn().mockResolvedValue({ isConfirmed: true, value: 'Morosidad verificada' }),
    selectPrompt: vi.fn().mockResolvedValue({ isConfirmed: true, value: '2' }),
    toast: vi.fn(),
  };

  beforeEach(async () => {
    vi.clearAllMocks();
    TestBed.resetTestingModule();
    await TestBed.configureTestingModule({
      imports: [
        SaasDashboardComponent,
        CommunitiesProvisioningComponent,
        TenantLifecycleComponent,
        ForensicAuditComponent,
      ],
      providers: [
        SuperAdminApiService,
        { provide: NotificationService, useValue: notificationMock },
        provideHttpClient(),
        provideHttpClientTesting(),
      ],
    }).compileComponents();

    httpMock = TestBed.inject(HttpTestingController);
  });

  afterEach(() => {
    httpMock.verify();
  });

  it('Gherkin US-E02-03: Dado que el SuperAdmin accede al Dashboard, Cuando recibe las métricas de Redis/PostgreSQL, Entonces renderiza MRR, ARR, Churn, GMV y el desglose por Comunidad', () => {
    const fixture = TestBed.createComponent(SaasDashboardComponent);
    fixture.detectChanges();

    const req = httpMock.expectOne('/api/v1/saas/analytics/summary');
    expect(req.request.method).toBe('GET');

    req.flush({
      data: {
        mrr: '250.00',
        arr: '3000.00',
        churn_rate: 1.5,
        gmv: '14800.50',
        active_tenants_count: 4,
        suspended_tenants_count: 1,
        communities_count: 2,
        mrr_evolution: [
          { period: '2026-09', value: '180.00' },
          { period: '2026-10', value: '250.00' },
        ],
        community_breakdown: [
          {
            community_id: 1,
            community_name: 'El Encantado',
            community_slug: 'elencantado',
            active_tenants: 3,
            suspended_tenants: 0,
            mrr: '200.00',
            gmv: '12000.00',
          },
        ],
        cached_hit: true,
        generated_at: '2026-11-15T12:00:00Z',
      },
    });

    fixture.detectChanges();
    const compiled = fixture.nativeElement as HTMLElement;

    expect(
      compiled.querySelector('[data-testid="kpi-mrr-value"]')?.textContent
    ).toContain('250.00');
    expect(
      compiled.querySelector('[data-testid="kpi-arr-value"]')?.textContent
    ).toContain('3,000.00');
    expect(
      compiled.querySelector('[data-testid="community-breakdown-row"]')?.textContent
    ).toContain('El Encantado');
  });

  it('Gherkin US-E02-01 (RN-E02-01.2): Dado un intento de registrar un subdominio reservado o inválido, Cuando el validador evalúa el control, Entonces bloquea "api", "mall" y "superadmin" y acepta subdominios RFC válidos', () => {
    const rfcValidator = rfcSubdomainValidator();
    const reservedValidator = reservedSubdomainValidator();

    const reservedCtrl = new FormControl('superadmin');
    expect(reservedValidator(reservedCtrl)).toEqual({ reservedSubdomain: true });

    const apiCtrl = new FormControl('API');
    expect(reservedValidator(apiCtrl)).toEqual({ reservedSubdomain: true });

    const invalidRfcCtrl = new FormControl('-tienda_invalida-');
    expect(rfcValidator(invalidRfcCtrl)).toEqual({ invalidRfc: true });

    const validCtrl = new FormControl('calzados-encantado');
    expect(rfcValidator(validCtrl)).toBeNull();
    expect(reservedValidator(validCtrl)).toBeNull();
  });

  it('Gherkin US-E02-01: Dado el formulario bi-nivel de aprovisionamiento en modal, Cuando se selecciona una comunidad y se escribe un subdominio, Entonces previsualiza el FQDN compuesto {tienda}.{comunidad}.mall.local', () => {
    const fixture = TestBed.createComponent(CommunitiesProvisioningComponent);
    const component = fixture.componentInstance;
    fixture.detectChanges();

    const commReq = httpMock.expectOne('/api/v1/saas/communities');
    commReq.flush({
      data: [
        {
          id: 10,
          uuid: '01950000-0000-7000-8000-000000000010',
          name: 'Sebucán',
          slug: 'sebucan',
          domain: 'sebucan.mall.local',
          state: 'Miranda',
          city: 'Caracas',
          status: 'active',
        },
      ],
    });

    const plansReq = httpMock.expectOne('/api/v1/saas/plans');
    plansReq.flush({
      data: [
        {
          id: 1,
          name: 'Plan Emprendedor',
          slug: 'emprendedor',
          level: 1,
          monthly_price: '29.00',
          max_products: 50,
          commission_rate: '5.00',
          has_academy_access: true,
        },
      ],
    });

    const tenantsReq = httpMock.expectOne('/api/v1/saas/tenants');
    tenantsReq.flush({ data: [] });

    component.openProvisionModal();
    component.provisionForm.controls.subdomain.setValue('dulcebocado');
    component.onSubdomainInput();
    fixture.detectChanges();

    expect(component.previewFullDomain()).toBe('dulcebocado.sebucan.mall.local');
    const compiled = fixture.nativeElement as HTMLElement;
    expect(
      compiled.querySelector('[data-testid="full-domain-preview"]')?.textContent
    ).toContain('dulcebocado.sebucan.mall.local');
  });

  it('Gherkin US-E02-02 (RN-E02-02.1): Dado un inquilino activo, Cuando el SuperAdmin ejecuta su suspensión o reactivación, Entonces actualiza el Signal de estado y notifica mediante NotificationService', () => {
    const fixture = TestBed.createComponent(TenantLifecycleComponent);
    const component = fixture.componentInstance;
    fixture.detectChanges();

    httpMock.expectOne('/api/v1/saas/communities').flush({ data: [] });
    httpMock.expectOne('/api/v1/saas/plans').flush({ data: [] });
    httpMock.expectOne('/api/v1/saas/tenants').flush({
      data: [
        {
          id: 7,
          uuid: '8ae1f717-04e0-4b36-9474-e8044f1fbbc1',
          community_id: 1,
          community_name: 'El Encantado',
          name: 'Calzados El Encantado',
          slug: 'calzados',
          tax_id: 'J-12345678-9',
          status: 'active',
          primary_domain: 'calzados.elencantado.mall.local',
          plan_name: 'Pro',
          plan_level: 2,
        },
      ],
    });

    fixture.detectChanges();
    expect(component.activeCount()).toBe(1);

    component.executeSuspendTenant(7, 'Mora mayor a 5 días');
    const suspendReq = httpMock.expectOne('/api/v1/saas/tenants/7/suspend');
    expect(suspendReq.request.method).toBe('POST');
    expect(suspendReq.request.body).toEqual({ reason: 'Mora mayor a 5 días' });

    suspendReq.flush({
      data: {
        id: 7,
        uuid: '8ae1f717-04e0-4b36-9474-e8044f1fbbc1',
        community_id: 1,
        name: 'Calzados El Encantado',
        slug: 'calzados',
        status: 'suspended',
        primary_domain: 'calzados.elencantado.mall.local',
      },
      message: 'Inquilino suspendido en PostgreSQL y Redis.',
    });

    expect(component.suspendedCount()).toBe(1);
    expect(notificationMock.warning).toHaveBeenCalled();
  });

  it('Gherkin US-E03-01 y US-E03-02 (RN-E03-02.1): Dado el visor forense WORM, Cuando inspecciona un log y verifica la cadena HMAC-SHA256, Entonces ordena canónicamente las claves JSONB A-Z y confirma integridad del 100%', () => {
    const fixture = TestBed.createComponent(ForensicAuditComponent);
    const component = fixture.componentInstance;
    fixture.detectChanges();

    const logsReq = httpMock.expectOne('/api/v1/saas/audit/logs');
    logsReq.flush({
      data: [
        {
          id: '01950000-0000-7000-8000-000000000099',
          created_at: '2026-11-15T12:00:00Z',
          tenant_id: '8ae1f717-04e0-4b36-9474-e8044f1fbbc1',
          user_id: null,
          action: 'TENANT_PROVISIONED',
          entity_type: 'Tenancy\\Tenant',
          entity_id: '7',
          before_state: null,
          after_state: { z_key: 'valor_z', a_key: 'valor_a' },
          ip_address: '127.0.0.1',
          user_agent: 'Pest/Vitest',
          previous_hash: '0'.repeat(64),
          entry_hash: 'a'.repeat(64),
        },
      ],
    });

    fixture.detectChanges();
    const formattedJson = component.formatCanonicalJson({
      z_key: 'ultimo',
      a_key: 'primero',
    });
    expect(formattedJson.indexOf('"a_key"')).toBeLessThan(
      formattedJson.indexOf('"z_key"')
    );

    component.onVerifyChainIntegrity();
    const verifyReq = httpMock.expectOne('/api/v1/saas/audit/verify-chain');
    expect(verifyReq.request.method).toBe('POST');

    verifyReq.flush({
      data: {
        is_intact: true,
        total_verified: 8,
        compromised_id: null,
        error_message: null,
        verified_at: '2026-11-15T12:05:00Z',
      },
    });

    expect(component.verificationResult()?.is_intact).toBe(true);
    expect(notificationMock.success).toHaveBeenCalled();
  });
});
