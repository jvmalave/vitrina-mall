import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { provideRouter } from '@angular/router';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { CustomerMessagesComponent } from './customer-messages.component';

describe('CustomerMessagesComponent', () => {
  let httpMock: HttpTestingController;

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [CustomerMessagesComponent],
      providers: [provideHttpClient(), provideHttpClientTesting(), provideRouter([])],
    }).compileComponents();

    httpMock = TestBed.inject(HttpTestingController);
  });

  afterEach(() => {
    httpMock.verify();
  });

  it('muestra invitación de inicio de sesión cuando el visitante no está autenticado', () => {
    const fixture = TestBed.createComponent(CustomerMessagesComponent);
    fixture.detectChanges();

    const authReq = httpMock.expectOne('/api/v1/auth/me');
    authReq.flush({ authenticated: false, user: null });
    fixture.detectChanges();

    expect(fixture.componentInstance.isAuthenticated()).toBe(false);
    expect(fixture.nativeElement.textContent).toContain('Inicia sesión para ver tus mensajes privados');
  });

  it('carga conversaciones del comprador autenticado y renderiza su contexto', () => {
    const fixture = TestBed.createComponent(CustomerMessagesComponent);
    fixture.detectChanges();

    const authReq = httpMock.expectOne('/api/v1/auth/me');
    authReq.flush({
      authenticated: true,
      user: { id: 'user-1', name: 'María Lobo', email: 'maria@test.local', role: 'customer' },
    });

    const listReq = httpMock.expectOne('/api/v1/conversations?page=1&per_page=30');
    listReq.flush({
      status: 'success',
      unread_total: 1,
      capabilities: { private_messaging_enabled: true, max_attachment_mb: 3 },
      meta: { current_page: 1, last_page: 1, per_page: 30, total: 1 },
      data: [
        {
          id: 'conv-1',
          context_type: 'product',
          product_id: 'prod-1',
          order_id: null,
          context_snapshot: { type: 'product', title: 'Calzado Runner Alpha', slug: 'calzado-runner-alpha' },
          status: 'open',
          unread_merchant_count: 0,
          unread_customer_count: 1,
          unread_count: 1,
          last_message_at: '2027-01-01T20:00:00Z',
          last_message_preview: 'Sí tenemos disponibilidad hoy',
          last_sender_type: 'merchant',
          closed_at: null,
          created_at: '2027-01-01T19:55:00Z',
          updated_at: '2027-01-01T20:00:00Z',
        },
      ],
    });

    // En desktop (>= 768px) puede disparar apertura automática del primer hilo
    const autoThread = httpMock.match('/api/v1/conversations/conv-1/messages?limit=80');
    for (const req of autoThread) {
      req.flush({
        status: 'success',
        data: {
          conversation: fixture.componentInstance.conversations()[0],
          messages: [],
          capabilities: { can_reply: true, max_attachment_mb: 3 },
        },
      });
    }

    fixture.detectChanges();
    expect(fixture.componentInstance.conversations().length).toBe(1);
    expect(fixture.nativeElement.textContent).toContain('Calzado Runner Alpha');
  });
});
