import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { vi } from 'vitest';
import Swal from 'sweetalert2';
import { CommunicationsInboxComponent } from './communications-inbox.component';
import { AuthClientService } from '../../core/services/auth-client.service';

function buildJwt(role: 'owner' | 'manager' | 'staff'): string {
  const header = btoa(JSON.stringify({ alg: 'HS256', typ: 'JWT' }));
  const payload = btoa(
    JSON.stringify({
      sub: '01950000-0000-7000-8000-000000000010',
      tenant_id: '01a1db8f-854c-735a-aa6d-78a3088e46a0',
      role,
      exp: Math.floor(Date.now() / 1000) + 3600,
    })
  );
  return `${header}.${payload}.mock-sig`;
}

function setRoleSession(authService: AuthClientService, role: 'owner' | 'manager' | 'staff'): void {
  authService.completeSessionFromResponse({
    access_token: buildJwt(role),
    token_type: 'Bearer',
    expires_in: 3600,
    must_change_password: false,
    user: {
      id: '01950000-0000-7000-8000-000000000010',
      name: 'Operador Prueba',
      email: `${role}@tienda.local`,
      role,
      is_active: true,
      can_operate_pos: true,
      must_change_password: false,
      password_changed_at: null,
    },
  });
}

describe('CommunicationsInboxComponent (Bandeja Unificada de Comunicaciones - Etapa 1)', () => {
  let httpMock: HttpTestingController;
  let authService: AuthClientService;

  beforeEach(async () => {
    vi.spyOn(Swal, 'fire').mockResolvedValue({ isConfirmed: true } as any);

    await TestBed.configureTestingModule({
      imports: [CommunicationsInboxComponent],
      providers: [provideRouter([]), provideHttpClient(), provideHttpClientTesting()],
    }).compileComponents();

    httpMock = TestBed.inject(HttpTestingController);
    authService = TestBed.inject(AuthClientService);
  });

  afterEach(() => {
    authService.clearSession();
    httpMock.verify();
    vi.restoreAllMocks();
  });

  it('muestra KPIs, insignia SLA, respuestas rápidas en Plan Crecimiento y acciones de moderación para owner', () => {
    setRoleSession(authService, 'owner');

    const fixture = TestBed.createComponent(CommunicationsInboxComponent);
    const component = fixture.componentInstance;
    fixture.detectChanges();

    const req = httpMock.expectOne('/api/v1/admin/questions?status=all&page=1&per_page=20');
    req.flush({
      status: 'success',
      data: [
        {
          id: 'q-1',
          product_id: 'p-1',
          product: { id: 'p-1', name: 'Zapato Urbano', slug: 'zapato-urbano' },
          customer_display_name: 'María L.',
          customer_email: 'maria@vecinos.test',
          customer_phone: '+584121234567',
          question_text: '¿Tienen talla 40 disponible?',
          answer_text: null,
          answered_by: null,
          answered_at: null,
          response_time_seconds: null,
          status: 'pending',
          is_pinned: false,
          created_at: '2026-12-30T14:00:00Z',
          updated_at: '2026-12-30T14:00:00Z',
        },
        {
          id: 'q-2',
          product_id: 'p-1',
          product: { id: 'p-1', name: 'Zapato Urbano', slug: 'zapato-urbano' },
          customer_display_name: 'Carlos R.',
          customer_email: 'carlos@vecinos.test',
          customer_phone: null,
          question_text: '¿Aceptan Pago Móvil?',
          answer_text: 'Sí, a tasa oficial BCV.',
          answered_by: 'u-1',
          answered_at: '2026-12-30T14:10:00Z',
          response_time_seconds: 600,
          status: 'answered',
          is_pinned: false,
          created_at: '2026-12-30T14:00:00Z',
          updated_at: '2026-12-30T14:10:00Z',
        },
      ],
      counts: { pending: 1, answered: 3, hidden: 0, total: 4 },
      sla: {
        answered_count: 3,
        min_answers_required: 3,
        show_badge: true,
        average_seconds: 600,
        label: 'Responde en ~10 min',
      },
      communications: {
        public_qa_allowed_by_plan: true,
        private_messaging_allowed_by_plan: true,
        quick_replies_allowed_by_plan: true,
        ai_assistant_allowed_by_plan: false,
        public_qa_enabled: true,
        private_messaging_enabled: true,
        ai_assistant_enabled: false,
        public_qa: true,
        private_messaging: true,
        quick_replies: true,
        ai_assistant: false,
      },
      meta: { current_page: 1, last_page: 1, per_page: 20, total: 2 },
    });

    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;

    expect(el.querySelector('[data-testid="inbox-sla-badge"]')?.textContent).toContain(
      'Responde en ~10 min'
    );
    expect(el.querySelectorAll('[data-testid="toggle-pin-btn"]').length).toBe(1);
    expect(el.querySelectorAll('[data-testid="delete-question-btn"]').length).toBe(2);

    // Abrir editor de respuesta y aplicar una Respuesta Rápida
    component.openReplyEditor(component.questionService.questions()[0]);
    fixture.detectChanges();

    const chips = el.querySelectorAll('[data-testid="quick-reply-chip"]');
    expect(chips.length).toBeGreaterThan(0);
    component.applyQuickReply(component.quickReplies[0]);
    expect(component.replyDraft()).toContain('disponibilidad inmediata');
  });

  it('permite responder al rol staff pero oculta controles de moderación y muestra tarjeta de actualización en Plan Emprendedor', () => {
    setRoleSession(authService, 'staff');

    const fixture = TestBed.createComponent(CommunicationsInboxComponent);
    const component = fixture.componentInstance;
    fixture.detectChanges();

    const req = httpMock.expectOne('/api/v1/admin/questions?status=all&page=1&per_page=20');
    req.flush({
      status: 'success',
      data: [
        {
          id: 'q-10',
          product_id: 'p-2',
          product: { id: 'p-2', name: 'Torta de Chocolate', slug: 'torta-chocolate' },
          customer_display_name: 'Ana G.',
          customer_email: null,
          customer_phone: null,
          question_text: '¿Para cuántas porciones rinde?',
          answer_text: null,
          answered_by: null,
          answered_at: null,
          response_time_seconds: null,
          status: 'pending',
          is_pinned: false,
          created_at: '2026-12-30T15:00:00Z',
          updated_at: '2026-12-30T15:00:00Z',
        },
      ],
      counts: { pending: 1, answered: 0, hidden: 0, total: 1 },
      sla: {
        answered_count: 0,
        min_answers_required: 3,
        show_badge: false,
        average_seconds: null,
        label: null,
      },
      communications: {
        public_qa_allowed_by_plan: true,
        private_messaging_allowed_by_plan: false,
        quick_replies_allowed_by_plan: false,
        ai_assistant_allowed_by_plan: false,
        public_qa_enabled: true,
        private_messaging_enabled: false,
        ai_assistant_enabled: false,
        public_qa: true,
        private_messaging: false,
        quick_replies: false,
        ai_assistant: false,
      },
      meta: { current_page: 1, last_page: 1, per_page: 20, total: 1 },
    });

    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;

    // Staff puede abrir el editor de respuesta, pero no ve botones de fijar/ocultar/eliminar
    expect(el.querySelectorAll('[data-testid="open-reply-btn"]').length).toBe(1);
    expect(el.querySelectorAll('[data-testid="toggle-pin-btn"]').length).toBe(0);
    expect(el.querySelectorAll('[data-testid="toggle-visibility-btn"]').length).toBe(0);
    expect(el.querySelectorAll('[data-testid="delete-question-btn"]').length).toBe(0);

    // Cambiar a la pestaña de Mensajes Privados debe exhibir la tarjeta de actualización de plan
    component.setTab('private_messages');
    fixture.detectChanges();

    expect(el.querySelector('[data-testid="private-messaging-upgrade-card"]')).not.toBeNull();
  });
});
