import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { of } from 'rxjs';
import { SettingsComponent } from './settings.component';
import { TenantSettingsClientService } from '../../core/services/tenant-settings-client.service';
import { NotificationService } from '../../core/services/notification.service';

describe('SettingsComponent (Gobernanza de Tienda, Pagos por Plan, Tasa BCV y Equipo/Roles)', () => {
  let component: SettingsComponent;
  let fixture: ComponentFixture<SettingsComponent>;
  let httpMock: HttpTestingController;
  let settingsServiceMock: any;
  let notificationServiceMock: any;

  const baseSettingsResponse = {
    status: 'success',
    data: {
      name: 'Calzados El Encantado',
      tax_id: 'J-40112233-9',
      community_name: 'El Encantado',
      slug: 'calzados',
      plan: {
        level: 1,
        name: 'Plan Emprendedor',
        slug: 'emprendedor',
        subscription_status: 'active',
        max_products: 100,
        commission_rate: '2.50',
        has_academy_access: true,
        allows_payment_gateways: false,
        payment_tier: 'single',
      },
      contact: {
        email: 'admin@calzados.mall.local',
        whatsapp_phone: '+584122722086',
        address: 'Centro Comercial El Encantado',
      },
      branding: {
        primary_color: '#0F172A',
        secondary_color: '#3B82F6',
        logo_url: null,
      },
      financial: {
        currency: 'USD',
        tax_rate: '16.00',
        exchange_rate: {
          rate_ves: '914.0218',
          operation_date: '2026-11-16',
          value_date: '2026-11-17',
          source: 'BCV_OFFICIAL',
        },
      },
      payment_methods: {
        pago_movil: {
          enabled: true,
          bank_code: '0134',
          phone_number: '04122722086',
          id_number: 'J-401122339',
        },
        gateways: {
          stripe: { enabled: false, public_key: '', secret_key: '' },
          mercadopago: { enabled: false, public_key: '', access_token: '' },
          paypal: { enabled: false, client_id: '', secret_key: '' },
        },
      },
    },
  };

  beforeEach(async () => {
    settingsServiceMock = {
      getAdminSettings: vi.fn().mockReturnValue(of(baseSettingsResponse)),
      updateAdminSettings: vi.fn().mockReturnValue(of(baseSettingsResponse)),
    };

    notificationServiceMock = {
      showSuccess: vi.fn(),
      showWarning: vi.fn(),
      showError: vi.fn(),
      success: vi.fn(),
      warning: vi.fn(),
      error: vi.fn(),
    };

    await TestBed.configureTestingModule({
      imports: [SettingsComponent],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: TenantSettingsClientService, useValue: settingsServiceMock },
        { provide: NotificationService, useValue: notificationServiceMock },
      ],
    }).compileComponents();

    httpMock = TestBed.inject(HttpTestingController);
    fixture = TestBed.createComponent(SettingsComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();

    // Resolver petición inicial de miembros del equipo
    const req = httpMock.expectOne('/api/v1/admin/users');
    req.flush({
      status: 'success',
      data: [
        {
          id: 'owner-1',
          name: 'Propietario Tienda',
          email: 'owner@calzados.mall.local',
          role: 'owner',
        },
      ],
    });
    fixture.detectChanges();
  });

  afterEach(() => {
    httpMock.verify();
  });

  it('debe hidratar los datos de la tienda y bloquear pasarelas cuando el plan es Emprendedor (level = 1)', () => {
    expect(component.name()).toBe('Calzados El Encantado');
    expect(component.allowsPaymentGateways()).toBe(false);
  });

  it('debe desbloquear pasarelas automatizadas cuando el inquilino posee Plan Crecimiento (level = 2)', () => {
    component.planInfo.set({
      ...component.planInfo(),
      level: 2,
      name: 'Plan Crecimiento',
      allows_payment_gateways: true,
    });
    expect(component.allowsPaymentGateways()).toBe(true);
  });

  it('debe exhibir en modo readonly la Tasa Oficial BCV vigente y su Fecha Valor bancaria', () => {
    expect(component.bcvRateVes()).toBe('914.0218');
    expect(component.bcvValueDate()).toBe('2026-11-17');
  });

  it('debe enviar el payload normalizado al guardar la configuración administrativa sin mutar la tasa BCV', () => {
    component.onSaveSettings();
    expect(settingsServiceMock.updateAdminSettings).toHaveBeenCalledTimes(1);
    const payload = settingsServiceMock.updateAdminSettings.mock.calls[0][0];
    expect(payload.name).toBe('Calzados El Encantado');
    expect((payload as any).exchange_rate).toBeUndefined();
  });

  it('Gherkin: debe permitir registrar un nuevo colaborador con rol manager o staff y actualizar la lista reactiva', () => {
    component.newMemberName.set('Carlos Almacén');
    component.newMemberEmail.set('carlos.staff@calzados.mall.local');
    component.newMemberPassword.set('ClaveSegura2026!');
    component.newMemberRole.set('staff');

    expect(component.isNewMemberFormValid()).toBe(true);

    component.onAddTeamMember();

    const postReq = httpMock.expectOne('/api/v1/admin/users');
    expect(postReq.request.method).toBe('POST');
    expect(postReq.request.body).toEqual({
      name: 'Carlos Almacén',
      email: 'carlos.staff@calzados.mall.local',
      password: 'ClaveSegura2026!',
      role: 'staff',
    });

    postReq.flush({
      status: 'success',
      message: 'Colaborador registrado exitosamente en el equipo de la tienda.',
      data: {
        id: 'staff-2',
        name: 'Carlos Almacén',
        email: 'carlos.staff@calzados.mall.local',
        role: 'staff',
      },
    });

    expect(component.teamService.teamMembersSignal().length).toBe(2);
    expect(component.newMemberName()).toBe('');
    expect(notificationServiceMock.showSuccess).toHaveBeenCalled();
  });
});
