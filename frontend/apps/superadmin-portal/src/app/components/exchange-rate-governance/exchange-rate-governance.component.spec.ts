import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { describe, it, expect, beforeEach, afterEach } from 'vitest';
import { ExchangeRateGovernanceComponent } from './exchange-rate-governance.component';

describe('ExchangeRateGovernanceComponent (Gobernanza Cambiaria BCV)', () => {
  let component: ExchangeRateGovernanceComponent;
  let fixture: ComponentFixture<ExchangeRateGovernanceComponent>;
  let httpMock: HttpTestingController;

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [ExchangeRateGovernanceComponent],
      providers: [provideHttpClient(), provideHttpClientTesting()],
    }).compileComponents();

    fixture = TestBed.createComponent(ExchangeRateGovernanceComponent);
    component = fixture.componentInstance;
    httpMock = TestBed.inject(HttpTestingController);
  });

  afterEach(() => {
    httpMock.verify();
  });

  it('debe desplegar la alerta crítica cuando existe un fallo de escaneo BCV no resuelto', () => {
    fixture.detectChanges();

    const req = httpMock.expectOne('/api/v1/saas/exchange-rates/status');
    expect(req.request.method).toBe('GET');

    req.flush({
      status: 'success',
      data: {
        current_rate: {
          currency_pair: 'USD_VES',
          rate_ves: '914.0218',
          rate_ves_formatted: '914.02',
          operation_date: '2026-11-16',
          value_date: '2026-11-17',
          source: 'BCV_OFFICIAL',
          updated_at: '2026-11-17T10:00:00Z',
        },
        active_alert: {
          id: 1,
          status: 'unresolved',
          error_message: 'No se pudo extraer la tasa USD del DOM del BCV',
          whatsapp_notified: true,
          created_at_caracas: '2026-11-17 08:05:00',
        },
        recent_rates: [],
      },
    });

    fixture.detectChanges();

    const compiled = fixture.nativeElement as HTMLElement;
    const alertBanner = compiled.querySelector('[data-testid="bcv-sync-failure-alert"]');
    expect(alertBanner).not.toBeNull();
    expect(alertBanner?.textContent).toContain('ALERTA CRÍTICA DE CONTINGENCIA CAMBIARIA');
    expect(alertBanner?.textContent).toContain('WhatsApp Notificado');
  });

  it('debe enviar la carga manual de contingencia y limpiar la alerta activa al recibir respuesta exitosa', () => {
    fixture.detectChanges();

    const initReq = httpMock.expectOne('/api/v1/saas/exchange-rates/status');
    initReq.flush({
      status: 'success',
      data: {
        current_rate: {
          currency_pair: 'USD_VES',
          rate_ves: '914.0218',
          rate_ves_formatted: '914.02',
          operation_date: '2026-11-16',
          value_date: '2026-11-17',
          source: 'BCV_OFFICIAL',
          updated_at: '2026-11-17T10:00:00Z',
        },
        active_alert: {
          id: 2,
          status: 'unresolved',
          error_message: 'Timeout BCV',
          whatsapp_notified: false,
          created_at_caracas: '2026-11-17 08:05:00',
        },
        recent_rates: [],
      },
    });

    fixture.detectChanges();

    component.manualRateForm.setValue({
      rate_ves: '920.5000',
      operation_date: '2026-11-17',
      value_date: '2026-11-18',
    });

    component.onSubmitManualRate();

    const postReq = httpMock.expectOne('/api/v1/saas/exchange-rates/manual');
    expect(postReq.request.method).toBe('POST');
    expect(postReq.request.body).toEqual({
      rate_ves: '920.5000',
      operation_date: '2026-11-17',
      value_date: '2026-11-18',
    });

    postReq.flush({
      status: 'success',
      message: 'Tasa registrada',
      data: {
        current_rate: {
          currency_pair: 'USD_VES',
          rate_ves: '920.5000',
          rate_ves_formatted: '920.50',
          operation_date: '2026-11-17',
          value_date: '2026-11-18',
          source: 'BCV_SUPERADMIN_MANUAL',
          updated_at: '2026-11-17T13:30:00Z',
        },
        active_alert: null,
        recent_rates: [],
      },
    });

    fixture.detectChanges();

    expect(component.api.activeBcvAlertSignal()).toBeNull();
    expect(component.api.currentBcvRateSignal()?.rate_ves).toBe('920.5000');
  });
});
