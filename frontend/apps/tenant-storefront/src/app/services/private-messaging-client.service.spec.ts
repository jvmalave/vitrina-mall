import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import {
  MAX_ATTACHMENT_BYTES,
  PrivateMessagingClientService,
} from './private-messaging-client.service';

describe('PrivateMessagingClientService', () => {
  let service: PrivateMessagingClientService;
  let httpMock: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting()],
    });
    service = TestBed.inject(PrivateMessagingClientService);
    httpMock = TestBed.inject(HttpTestingController);
  });

  afterEach(() => {
    httpMock.verify();
  });

  it('valida tipo MIME y tamaño máximo de 3 MB antes de enviar adjuntos', () => {
    const validPng = new File([new Uint8Array(1024)], 'foto.png', { type: 'image/png' });
    expect(service.validateAttachment(validPng)).toBeNull();

    const invalidPdf = new File([new Uint8Array(100)], 'doc.pdf', { type: 'application/pdf' });
    expect(service.validateAttachment(invalidPdf)).toContain('JPG, PNG o WebP');

    const oversized = new File([new Uint8Array(MAX_ATTACHMENT_BYTES + 1)], 'grande.jpg', {
      type: 'image/jpeg',
    });
    expect(service.validateAttachment(oversized)).toContain('3 MB');
  });

  it('envía FormData con withCredentials=true al iniciar conversación contextual', () => {
    const img = new File([new Uint8Array(256)], 'ref.webp', { type: 'image/webp' });

    service
      .startConversation({
        contextType: 'product',
        productId: 'calzado-runner-alpha',
        body: '¿Tienen talla 42?',
        attachment: img,
      })
      .subscribe();

    const req = httpMock.expectOne('/api/v1/conversations/start');
    expect(req.request.method).toBe('POST');
    expect(req.request.withCredentials).toBe(true);
    expect(req.request.body instanceof FormData).toBe(true);

    const fd = req.request.body as FormData;
    expect(fd.get('context_type')).toBe('product');
    expect(fd.get('product_id')).toBe('calzado-runner-alpha');
    expect(fd.get('body')).toBe('¿Tienen talla 42?');
    expect(fd.get('attachment')).toBeTruthy();

    req.flush({ status: 'success', message: 'ok', data: {} });
  });

  it('soporta sondeo incremental con parámetro after_id y actualiza unreadCount', () => {
    service.getMessages('conv-123', 'msg-001', 25).subscribe();

    const msgReq = httpMock.expectOne(
      (r) =>
        r.url === '/api/v1/conversations/conv-123/messages' &&
        r.params.get('after_id') === 'msg-001' &&
        r.params.get('limit') === '25'
    );
    expect(msgReq.request.withCredentials).toBe(true);
    msgReq.flush({ status: 'success', data: { conversation: {}, messages: [], capabilities: {} } });

    service.refreshUnreadCount().subscribe();
    const unreadReq = httpMock.expectOne('/api/v1/conversations/unread-count');
    expect(unreadReq.request.withCredentials).toBe(true);
    unreadReq.flush({ status: 'success', data: { unread_count: 4 } });

    expect(service.unreadCount()).toBe(4);
  });
});
