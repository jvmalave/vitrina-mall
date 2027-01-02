import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import {
  ADMIN_MAX_ATTACHMENT_BYTES,
  PrivateConversationAdminService,
} from './private-conversation-admin.service';

describe('PrivateConversationAdminService', () => {
  let service: PrivateConversationAdminService;
  let httpMock: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting()],
    });
    service = TestBed.inject(PrivateConversationAdminService);
    httpMock = TestBed.inject(HttpTestingController);
  });

  afterEach(() => {
    httpMock.verify();
  });

  it('valida tipo MIME y tope de 3 MB en adjuntos administrativos', () => {
    const valid = new File([new Uint8Array(512)], 'muestra.webp', { type: 'image/webp' });
    expect(service.validateAttachment(valid)).toBeNull();

    const wrongType = new File([new Uint8Array(128)], 'archivo.txt', { type: 'text/plain' });
    expect(service.validateAttachment(wrongType)).toContain('JPG, PNG o WebP');

    const tooBig = new File([new Uint8Array(ADMIN_MAX_ATTACHMENT_BYTES + 1)], 'enorme.png', {
      type: 'image/png',
    });
    expect(service.validateAttachment(tooBig)).toContain('3 MB');
  });

  it('envía FormData con withCredentials=true y actualiza unreadSummary consolidado', () => {
    const img = new File([new Uint8Array(128)], 'foto.png', { type: 'image/png' });
    service.sendMessage('conv-01', 'Confirmado para hoy', img).subscribe();

    const postReq = httpMock.expectOne('/api/v1/admin/conversations/conv-01/messages');
    expect(postReq.request.method).toBe('POST');
    expect(postReq.request.withCredentials).toBe(true);
    expect(postReq.request.body instanceof FormData).toBe(true);
    postReq.flush({ status: 'success', message: 'ok', data: {} });

    service.refreshUnreadSummary().subscribe();
    const summaryReq = httpMock.expectOne('/api/v1/admin/conversations/unread-summary');
    expect(summaryReq.request.withCredentials).toBe(true);
    summaryReq.flush({
      status: 'success',
      data: {
        pending_questions_count: 2,
        unread_conversations_count: 3,
        unread_messages_count: 5,
        total_attention_count: 5,
      },
    });

    expect(service.unreadConversationsCount()).toBe(3);
    expect(service.totalAttentionCount()).toBe(5);
  });

  it('soporta cursor incremental after_id al consultar mensajes de un hilo', () => {
    service.fetchMessages('conv-99', 'msg-005', 30).subscribe();

    const req = httpMock.expectOne(
      (r) =>
        r.url === '/api/v1/admin/conversations/conv-99/messages' &&
        r.params.get('after_id') === 'msg-005' &&
        r.params.get('limit') === '30'
    );
    expect(req.request.withCredentials).toBe(true);
    req.flush({ status: 'success', data: { conversation: {}, messages: [] } });
  });
});
