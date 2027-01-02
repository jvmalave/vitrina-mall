import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { CommunicationsAiAdminService } from './communications-ai-admin.service';

describe('CommunicationsAiAdminService', () => {
  let service: CommunicationsAiAdminService;
  let httpMock: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting()],
    });
    service = TestBed.inject(CommunicationsAiAdminService);
    httpMock = TestBed.inject(HttpTestingController);
  });

  afterEach(() => {
    httpMock.verify();
  });

  it('consulta el estado de créditos IA con cookie HttpOnly y actualiza la señal status', () => {
    service.loadStatus().subscribe();

    const req = httpMock.expectOne((r) => r.url.endsWith('/v1/admin/communications/ai-credits'));
    expect(req.request.method).toBe('GET');
    expect(req.request.withCredentials).toBe(true);

    req.flush({
      status: 'success',
      data: {
        allowed_by_plan: true,
        enabled: true,
        available: true,
        credits: {
          tenant_uuid: 't-1',
          period: '2027-01',
          provider: 'vitrina-local-engine',
          monthly_quota: 50,
          quota_source: 'plan',
          plan_name: 'Consolidado',
          plan_level: 3,
          plan_quota: 50,
          used_credits: 2,
          remaining_credits: 48,
          cost_per_action: 1,
        },
      },
    });

    expect(service.status()?.available).toBe(true);
    expect(service.status()?.credits.remaining_credits).toBe(48);
  });

  it('solicita sugerencia para conversación privada y actualiza créditos restantes', () => {
    service.loadStatus().subscribe();
    httpMock
      .expectOne((r) => r.url.endsWith('/v1/admin/communications/ai-credits'))
      .flush({
        status: 'success',
        data: {
          allowed_by_plan: true,
          enabled: true,
          available: true,
          credits: {
            tenant_uuid: 't-1',
            period: '2027-01',
            provider: 'vitrina-local-engine',
            monthly_quota: 10,
            quota_source: 'custom',
            plan_name: 'Consolidado',
            plan_level: 3,
            plan_quota: 50,
            used_credits: 0,
            remaining_credits: 10,
            cost_per_action: 1,
          },
        },
      });

    let suggestedReply = '';
    service.suggestForConversation('conv-123', 'direct').subscribe((res) => {
      suggestedReply = res.data.suggestion.suggested_reply;
    });

    const req = httpMock.expectOne((r) =>
      r.url.endsWith('/v1/admin/conversations/conv-123/ai-suggest')
    );
    expect(req.request.method).toBe('POST');
    expect(req.request.withCredentials).toBe(true);
    expect(req.request.body).toEqual({ tone: 'direct' });

    req.flush({
      status: 'success',
      data: {
        channel: 'private_chat',
        target_id: 'conv-123',
        provider: 'vitrina-local-engine',
        suggestion: {
          suggested_reply: 'Hola, sí tenemos entrega hoy en tu comunidad.',
          tone_applied: 'direct',
          confidence_note: 'Revisa el borrador antes de enviar.',
        },
        credits: {
          tenant_uuid: 't-1',
          period: '2027-01',
          provider: 'vitrina-local-engine',
          monthly_quota: 10,
          quota_source: 'custom',
          plan_name: 'Consolidado',
          plan_level: 3,
          plan_quota: 50,
          used_credits: 1,
          remaining_credits: 9,
          cost_per_action: 1,
        },
      },
    });

    expect(suggestedReply).toContain('entrega hoy');
    expect(service.status()?.credits.remaining_credits).toBe(9);
  });
});
