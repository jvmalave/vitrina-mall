import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { provideRouter } from '@angular/router';
import { AppComponent } from './app.component';
import { TenantConfigService } from './services/tenant-config.service';
import { describe, it, expect, beforeEach } from 'vitest';

describe('AppComponent', () => {
  let tenantConfigService: TenantConfigService;

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [AppComponent],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([])
      ]
    }).compileComponents();

    tenantConfigService = TestBed.inject(TenantConfigService);
  });

  it('debe crearse e inicializar el shell del Storefront PWA', () => {
    const fixture = TestBed.createComponent(AppComponent);
    const app = fixture.componentInstance;
    expect(app).toBeTruthy();
  });

  it('debe calcular las iniciales de la tienda de forma determinista', () => {
    const fixture = TestBed.createComponent(AppComponent);
    const app = fixture.componentInstance;

    // Mutar los signals a través del servicio inyectado por TestBed
    tenantConfigService.storeName.set('Calzados El Encantado');
    expect(app.getStoreInitials()).toBe('CE');

    tenantConfigService.storeName.set('Boutique');
    expect(app.getStoreInitials()).toBe('BO');
  });

  it('debe mantener el estado inicial del carrito cerrado', () => {
    const fixture = TestBed.createComponent(AppComponent);
    const app = fixture.componentInstance;
    expect(app.isCartDrawerOpen()).toBe(false);
  });
});