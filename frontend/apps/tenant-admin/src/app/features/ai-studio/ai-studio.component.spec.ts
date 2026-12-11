import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { signal } from '@angular/core';
import { of } from 'rxjs';
import { vi } from 'vitest';
import { AiStudioComponent } from './ai-studio.component';
import { AiStudioClientService } from '../../core/services/ai-studio-client.service';
import { ProductService } from '../../core/services/product.service';
import { CategoryAttributeService } from '../../core/services/category-attribute.service';
import { AuthClientService } from '../../core/services/auth-client.service';
import { TenantSettingsClientService } from '../../core/services/tenant-settings-client.service';
import { NotificationService } from '../../core/services/notification.service';

describe('AiStudioComponent', () => {
  let fixture: ComponentFixture<AiStudioComponent>;
  let component: AiStudioComponent;

  const aiMock = {
    getCreditsStatus: vi.fn().mockReturnValue(
      of({
        status: 'success',
        data: {
          tenant_uuid: 'uuid-test',
          period: '2026-12',
          provider: 'google-gemini-api',
          monthly_quota: 50,
          used_credits: 2,
          remaining_credits: 48,
          cost_per_action: 1,
        },
      })
    ),
    analyzeBusiness: vi.fn().mockReturnValue(
      of({
        status: 'success',
        data: {
          analysis: {
            answer: 'Tu producto líder es Calzado Runner Pro con 42% de margen.',
            key_insights: ['Ventas 30d: $1,250.00 USD'],
            recommended_actions: [
              { title: 'Reponer Stock', action_type: 'purchasing', detail: 'Stock crítico en 2 variantes' },
            ],
          },
          snapshot_summary: {
            sales_last_30d_usd: 1250,
            orders_last_30d_count: 18,
            low_stock_count: 2,
            accounts_payable_usd: 148,
          },
          credits: {
            tenant_uuid: 'uuid-test',
            period: '2026-12',
            provider: 'google-gemini-api',
            monthly_quota: 50,
            used_credits: 3,
            remaining_credits: 47,
            cost_per_action: 1,
          },
        },
      })
    ),
    generateProductCopy: vi.fn().mockReturnValue(
      of({
        status: 'success',
        message: 'Generado',
        data: {
          creative: {
            suggested_title: 'Alpargatas Tejidas',
            description: 'Descripción comercial persuasiva.',
            whatsapp_copy: 'Promo WhatsApp',
            instagram_caption: 'Post Instagram',
            seo_tags: ['alpargatas'],
            suggested_highlights: ['Hecho a mano'],
          },
          credits: {
            tenant_uuid: 'uuid-test',
            period: '2026-12',
            provider: 'google-gemini-api',
            monthly_quota: 50,
            used_credits: 3,
            remaining_credits: 47,
            cost_per_action: 1,
          },
        },
      })
    ),
  };

  const productMock = {
    getProducts: vi.fn().mockReturnValue(of({ status: 'success', data: [] })),
  };

  const categoryMock = {
    loadCategories: vi.fn().mockReturnValue(of({ status: 'success', data: [] })),
  };

  const authMock = {
    currentTenant: signal({ name: 'Calzados El Encantado' }),
  };

  const settingsMock = {
    settings: signal({ store_name: 'Calzados El Encantado' }),
  };

  const notifyMock = {
    success: vi.fn(),
    error: vi.fn(),
    warning: vi.fn(),
    toast: vi.fn(),
  };

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [AiStudioComponent],
      providers: [
        provideRouter([]),
        { provide: AiStudioClientService, useValue: aiMock },
        { provide: ProductService, useValue: productMock },
        { provide: CategoryAttributeService, useValue: categoryMock },
        { provide: AuthClientService, useValue: authMock },
        { provide: TenantSettingsClientService, useValue: settingsMock },
        { provide: NotificationService, useValue: notifyMock },
      ],
    }).compileComponents();

    fixture = TestBed.createComponent(AiStudioComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  });

  it('debe cargar el saldo de Créditos IA al iniciar Vitrina AI Studio', () => {
    expect(component.credits()?.remaining_credits).toBe(48);
    expect(aiMock.getCreditsStatus).toHaveBeenCalled();
  });

  it('debe ejecutar una consulta de inteligencia de negocio y actualizar el balance de créditos', () => {
    component.askQuickQuestion('¿Qué productos me dejan mayor margen?');
    expect(component.analysisResult()?.answer).toContain('Calzado Runner Pro');
    expect(component.credits()?.remaining_credits).toBe(47);
  });
});
