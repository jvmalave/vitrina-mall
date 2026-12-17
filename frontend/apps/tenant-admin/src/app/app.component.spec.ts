import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { AppComponent } from './app.component';

function buildMockJwt(role: 'owner' | 'manager' | 'staff'): string {
  const header = btoa(JSON.stringify({ alg: 'HS256', typ: 'JWT' }));
  const payload = btoa(
    JSON.stringify({
      sub: '01950000-0000-7000-8000-000000000001',
      tenant_id: '01a1db8f-854c-735a-aa6d-78a3088e46a0',
      role,
      exp: Math.floor(Date.now() / 1000) + 3600,
    })
  );
  return `${header}.${payload}.mock-signature`;
}

describe('AppComponent (Identidad Dinámica Multi-Tenant, Sidebar y Shell Móvil PWA RN-E05-01.1)', () => {
  let httpMock: HttpTestingController;

  beforeEach(async () => {
    if (typeof window !== 'undefined' && window.localStorage) {
      window.localStorage.clear();
    }

    await TestBed.configureTestingModule({
      imports: [AppComponent],
      providers: [
        provideRouter([]),
        provideHttpClient(),
        provideHttpClientTesting(),
      ],
    }).compileComponents();

    httpMock = TestBed.inject(HttpTestingController);
  });

  afterEach(() => {
    httpMock.verify();
  });

  it('Gherkin 1 (owner): hidrata tienda, expone navegación gerencial, muestra barra inferior móvil con badge de pedidos y alterna drawer', () => {
    window.localStorage.setItem('saas_tenant_admin_jwt', buildMockJwt('owner'));

    const fixture = TestBed.createComponent(AppComponent);
    const app = fixture.componentInstance;
    fixture.detectChanges();

    const settingsReq = httpMock.expectOne('/api/v1/tenant/settings');
    settingsReq.flush({
      success: true,
      data: {
        tenant_uuid: '01a1db8f-854c-735a-aa6d-78a3088e46a0',
        name: 'Dulcería Dulce Bocado',
        slug: 'dulceriadulcebocado',
        community_name: 'Sebucán',
        community_slug: 'sebucan',
      },
    });

    const pendingReq = httpMock.expectOne('/api/v1/admin/orders?page=1&status=pending');
    pendingReq.flush({
      status: 'success',
      data: [],
      meta: { current_page: 1, last_page: 1, per_page: 15, total: 4 },
    });

    fixture.detectChanges();
    expect(app.tenantName()).toBe('Dulcería Dulce Bocado');
    expect(app.communityName()).toBe('Sebucán');
    expect(app.tenantInitials()).toBe('DD');
    expect(app.pendingOrdersBadge()).toBe('4');

    const compiled = fixture.nativeElement as HTMLElement;
    expect(compiled.textContent).toContain('Dulcería Dulce Bocado');
    expect(compiled.textContent).toContain('Pedidos y Pagos');
    expect(compiled.textContent).toContain('Ajustes de Tienda');

    const bottomNav = compiled.querySelector('.mobile-bottom-nav');
    expect(bottomNav).not.toBeNull();
    expect(bottomNav?.textContent).toContain('Inicio');
    expect(bottomNav?.textContent).toContain('POS');
    expect(bottomNav?.textContent).toContain('Pedidos');
    expect(bottomNav?.textContent).toContain('Productos');
    expect(bottomNav?.textContent).toContain('Más');

    const badge = compiled.querySelector('[data-testid="mobile-orders-badge"]');
    expect(badge?.textContent?.trim()).toBe('4');

    // Validar toggle del cajón móvil desde botón "Más"
    expect(app.isMobileDrawerOpen()).toBe(false);
    const moreBtn = compiled.querySelector('[data-testid="mobile-nav-more"]') as HTMLButtonElement;
    moreBtn.click();
    fixture.detectChanges();
    expect(app.isMobileDrawerOpen()).toBe(true);

    // Validar toggle reactivo de la barra lateral de escritorio
    expect(app.isSidebarCollapsed()).toBe(false);
    app.toggleSidebar();
    fixture.detectChanges();
    expect(app.isSidebarCollapsed()).toBe(true);
  });

  it('Gherkin 2 (staff sin POS - RN-E05-01.1): oculta secciones gerenciales y muestra en barra móvil solo Productos, Inventario, Cuenta y Más', () => {
    window.localStorage.setItem('saas_tenant_admin_jwt', buildMockJwt('staff'));

    const fixture = TestBed.createComponent(AppComponent);
    fixture.detectChanges();

    const req = httpMock.expectOne('/api/v1/tenant/settings');
    req.flush({
      success: true,
      data: {
        tenant_uuid: '01a1db8f-854c-735a-aa6d-78a3088e46a0',
        name: 'Calzados El Encantado',
        slug: 'calzados',
        community_name: 'El Encantado',
        community_slug: 'elencantado',
      },
    });

    fixture.detectChanges();
    const compiled = fixture.nativeElement as HTMLElement;
    expect(compiled.textContent).toContain('Productos');
    expect(compiled.textContent).toContain('Inventario Batch');
    expect(compiled.textContent).not.toContain('Pedidos y Pagos');
    expect(compiled.textContent).not.toContain('Ajustes de Tienda');

    const bottomNav = compiled.querySelector('.mobile-bottom-nav');
    expect(bottomNav).not.toBeNull();
    expect(bottomNav?.textContent).toContain('Productos');
    expect(bottomNav?.textContent).toContain('Inventario');
    expect(bottomNav?.textContent).toContain('Cuenta');
    expect(bottomNav?.textContent).not.toContain('Inicio');
    expect(bottomNav?.textContent).not.toContain('Pedidos');
    expect(bottomNav?.textContent).not.toContain('POS');
  });

  it('Gherkin 3 (staff con permiso canOperatePos): incluye acceso directo POS en la barra inferior móvil', () => {
    window.localStorage.setItem(
      'saas_tenant_admin_user_meta',
      JSON.stringify({
        name: 'Cajero Mostrador',
        email: 'cajero@calzados.local',
        mustChangePassword: false,
        passwordChangedAt: null,
        canOperatePos: true,
      })
    );
    window.localStorage.setItem('saas_tenant_admin_jwt', buildMockJwt('staff'));

    const fixture = TestBed.createComponent(AppComponent);
    fixture.detectChanges();

    const req = httpMock.expectOne('/api/v1/tenant/settings');
    req.flush({
      success: true,
      data: {
        tenant_uuid: '01a1db8f-854c-735a-aa6d-78a3088e46a0',
        name: 'Calzados El Encantado',
        slug: 'calzados',
        community_name: 'El Encantado',
        community_slug: 'elencantado',
      },
    });

    fixture.detectChanges();
    const bottomNav = (fixture.nativeElement as HTMLElement).querySelector('.mobile-bottom-nav');
    expect(bottomNav?.textContent).toContain('POS');
    expect(bottomNav?.textContent).toContain('Productos');
    expect(bottomNav?.textContent).toContain('Inventario');
    expect(bottomNav?.textContent).not.toContain('Pedidos');
  });
});
