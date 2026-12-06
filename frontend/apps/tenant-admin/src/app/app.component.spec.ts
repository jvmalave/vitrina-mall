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

describe('AppComponent (Identidad Dinámica Multi-Tenant & Sidebar Segregado por Rol RN-E05-01.1)', () => {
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

  it('Gherkin 1 (owner): debe hidratar el nombre de la tienda, exponer enlaces administrativos (/orders, /settings) y colapsar el sidebar', () => {
    window.localStorage.setItem('saas_tenant_admin_jwt', buildMockJwt('owner'));

    const fixture = TestBed.createComponent(AppComponent);
    const app = fixture.componentInstance;
    fixture.detectChanges();

    const req = httpMock.expectOne('/api/v1/tenant/settings');
    req.flush({
      success: true,
      data: {
        tenant_uuid: '01a1db8f-854c-735a-aa6d-78a3088e46a0',
        name: 'Dulcería Dulce Bocado',
        slug: 'dulceriadulcebocado',
        community_name: 'Sebucán',
        community_slug: 'sebucan',
      },
    });

    fixture.detectChanges();
    expect(app.tenantName()).toBe('Dulcería Dulce Bocado');
    expect(app.communityName()).toBe('Sebucán');
    expect(app.tenantInitials()).toBe('DD');

    const compiled = fixture.nativeElement as HTMLElement;
    expect(compiled.textContent).toContain('Dulcería Dulce Bocado');
    expect(compiled.textContent).toContain('Pedidos y Pagos');
    expect(compiled.textContent).toContain('Ajustes de Tienda');

    // Validar toggle reactivo de la barra lateral
    expect(app.isSidebarCollapsed()).toBe(false);
    app.toggleSidebar();
    fixture.detectChanges();
    expect(app.isSidebarCollapsed()).toBe(true);
  });

  it('Gherkin 2 (staff - RN-E05-01.1): debe ocultar secciones gerenciales (/orders, /settings) y exhibir solo Productos e Inventario Batch', () => {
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
  });
});
