import { ComponentFixture, TestBed } from '@angular/core/testing';
import { ReactiveFormsModule } from '@angular/forms';
import { Router } from '@angular/router';
import { of } from 'rxjs';
import Swal from 'sweetalert2';
import { vi, describe, beforeEach, it, expect } from 'vitest';
import { signal } from '@angular/core';

import { CheckoutComponent } from './checkout.component';
import { CheckoutClientService } from '../../services/checkout-client.service';
import { CartClientService } from '../../services/cart-client.service';
import { TenantConfigService } from '../../services/tenant-config.service';
import {
  AvailablePaymentMethodsResponse,
  CheckoutOrderResponse,
} from '../../models/checkout.model';

describe('CheckoutComponent (US-E08-01 - Checkout Dual, Conversión BCV y Copy-to-Clipboard)', () => {
  let component: CheckoutComponent;
  let fixture: ComponentFixture<CheckoutComponent>;
  let checkoutServiceMock: {
    checkAuthSession: ReturnType<typeof vi.fn>;
    getAvailablePaymentMethods: ReturnType<typeof vi.fn>;
    submitCheckout: ReturnType<typeof vi.fn>;
    isProcessing: ReturnType<typeof vi.fn>;
    applyCoupon: ReturnType<typeof vi.fn>;
  };
  let cartServiceMock: Partial<CartClientService>;
  let tenantConfigMock: Partial<TenantConfigService>;
  let routerMock: {
    navigate: ReturnType<typeof vi.fn>;
  };

  const mockSingleResponse: AvailablePaymentMethodsResponse = {
    status: 'success',
    data: {
      payment_tier: 'single',
      available_methods: [
        { id: 'pago_movil', name: 'Pago Móvil Interbancario', type: 'manual' },
      ],
      default_method: 'pago_movil',
    },
  };

  const mockProResponse: AvailablePaymentMethodsResponse = {
    status: 'success',
    data: {
      payment_tier: 'pro',
      available_methods: [
        { id: 'stripe', name: 'Tarjeta (Stripe)', type: 'automated' },
        { id: 'pago_movil', name: 'Pago Móvil Interbancario', type: 'manual' },
      ],
      default_method: 'pago_movil',
    },
  };

  beforeEach(async () => {
    checkoutServiceMock = {
      checkAuthSession: vi.fn(() => of({ authenticated: false, user: null })),
      getAvailablePaymentMethods: vi.fn().mockReturnValue(of(mockSingleResponse)),
      submitCheckout: vi.fn(),
      isProcessing: vi.fn().mockReturnValue(false),
      applyCoupon: vi.fn(),
    };

    cartServiceMock = {
      totalItems: signal(1),
      cartSummary: signal({
        cart_token: 'test-token-001',
        total_items: 1,
        subtotal: 20.0,
        items: [
          {
            variant_id: 101,
            product_name: 'Caja Degustación Dulces Criollos',
            sku: 'CONF-CAJA-001',
            price: 20.0,
            quantity: 1,
          },
        ],
      }) as any,
      clearCart: vi.fn(),
    };

    tenantConfigMock = {
      isLoaded: signal(true),
      exchangeRateVes: signal('914.0218'),
      exchangeRateValueDate: signal('2026-11-16'),
      merchantPagoMovil: signal({
        enabled: true,
        bank_code: '0134',
        bank_name: 'Banesco Banco Universal',
        phone_number: '04141234567',
        id_number: 'J-40112233-9',
      }),
      loadTenantSettings: vi.fn().mockReturnValue(of({ success: true })),
    };

    routerMock = {
      navigate: vi.fn(),
    };

    vi.spyOn(Swal, 'fire').mockResolvedValue({ isConfirmed: true } as any);

    await TestBed.configureTestingModule({
      imports: [CheckoutComponent, ReactiveFormsModule],
      providers: [
        { provide: CheckoutClientService, useValue: checkoutServiceMock },
        { provide: CartClientService, useValue: cartServiceMock },
        { provide: TenantConfigService, useValue: tenantConfigMock },
        { provide: Router, useValue: routerMock },
      ],
    }).compileComponents();

    fixture = TestBed.createComponent(CheckoutComponent);
    component = fixture.componentInstance;
  });

  it('debe inicializar el componente configurando la modalidad Single y método Pago Móvil por defecto', () => {
    fixture.detectChanges();

    expect(component.paymentTier()).toBe('single');
    expect(component.selectedMethod()).toBe('pago_movil');
    expect(checkoutServiceMock.getAvailablePaymentMethods).toHaveBeenCalledTimes(1);
    expect(component.checkoutForm).toBeDefined();
    expect(component.checkoutForm.get('pago_movil')).toBeDefined();
  });

  it('debe permitir seleccionar pasarela Stripe si la tienda está suscrita al plan PRO', () => {
    checkoutServiceMock.getAvailablePaymentMethods.mockReturnValue(of(mockProResponse));
    fixture = TestBed.createComponent(CheckoutComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();

    expect(component.paymentTier()).toBe('pro');
    expect(component.availableMethods()).toHaveLength(2);

    // Conmutar a Stripe
    component.onSelectMethod('stripe');
    expect(component.selectedMethod()).toBe('stripe');
    expect(component.checkoutForm.get('pago_movil')?.disabled).toBe(true);
  });

  it('debe calcular con precisión exacta el equivalente en Bolívares (Bs.) según la tasa oficial BCV', () => {
    fixture.detectChanges();

    // Carrito tiene subtotal $20.00 + IVA 16% ($3.20) = $23.20 USD
    // $23.20 USD * 914.0218 Bs/USD = 21205.30576 -> Bs. 21205.31
    expect(component.grandTotal()).toBe(23.2);
    expect(component.grandTotalVes()).toBe(21205.31);
    expect(component.exchangeRateVes()).toBe('914.0218');
    expect(component.exchangeRateValueDate()).toBe('2026-11-16');
  });

  it('debe mostrar los datos bancarios receptores del comercio y copiarlos al portapapeles', async () => {
    const writeTextMock = vi.fn().mockResolvedValue(undefined);
    Object.assign(navigator, {
      clipboard: {
        writeText: writeTextMock,
      },
    });

    fixture.detectChanges();

    const compiled = fixture.nativeElement as HTMLElement;
    expect(compiled.textContent).toContain('0134 - Banesco Banco Universal');
    expect(compiled.textContent).toContain('04141234567');
    expect(compiled.textContent).toContain('J-40112233-9');

    await component.copyAllMerchantBankData();

    expect(writeTextMock).toHaveBeenCalledTimes(1);
    expect(writeTextMock).toHaveBeenCalledWith(
      expect.stringContaining('Banco: 0134 (Banesco Banco Universal) | Teléfono: 04141234567 | RIF/CI: J-40112233-9 | Monto: Bs. 21205.31')
    );
    expect(component.copiedField()).toBe('all');
  });

  it('debe validar que el sub-formulario de Pago Móvil exija campos bancarios en modalidad Single', () => {
    fixture.detectChanges();

    const pagoMovilGroup = component.checkoutForm.get('pago_movil');
    expect(pagoMovilGroup?.get('bank_code')?.valid).toBe(true);

    const idNumberControl = pagoMovilGroup?.get('id_number');
    idNumberControl?.setValue('');
    expect(idNumberControl?.valid).toBe(false);

    // Formato de Cédula válido
    idNumberControl?.setValue('V-12345678');
    expect(idNumberControl?.valid).toBe(true);

    // Formato de Cédula inválido
    idNumberControl?.setValue('12345678');
    expect(idNumberControl?.valid).toBe(false);
  });

  it('debe bloquear el envío del pedido y emitir alerta si falta el capture bancario en Pago Móvil', () => {
    fixture.detectChanges();

    component.checkoutForm.patchValue({
      customer_name: 'Ana López',
      customer_email: 'ana@example.com',
      customer_phone: '+584141234567',
      pago_movil: {
        bank_code: '0102',
        id_number: 'V-18765432',
        phone_number: '04141234567',
        reference: 'REF98765',
        amount: component.grandTotalVes(),
        payment_date: '2026-11-08',
      },
    });

    component.onSubmit();

    expect(Swal.fire).toHaveBeenCalledWith(
      expect.objectContaining({
        icon: 'warning',
        title: 'Capture requerido',
      })
    );
    expect(checkoutServiceMock.submitCheckout).not.toHaveBeenCalled();
  });

  it('debe procesar exitosamente la orden Single despachando el capture y navegando al detalle del pedido', () => {
    fixture.detectChanges();

    const mockOrderResponse: CheckoutOrderResponse = {
      status: 'success',
      message: 'Pedido registrado con éxito',
      data: {
        order_id: 'ord-uuid-001',
        order_number: 'VM-20261108-XYZ123',
        status: 'pending',
        grand_total: '23.20',
        currency: 'USD',
        payment_tier: 'single',
        payment_method: 'pago_movil',
        payment_session: {
          payment_tier: 'single',
          payment_method: 'pago_movil',
          payment_intent_id: 'PM-REF98765',
          client_secret: null,
          redirect_url: null,
          metadata: {},
        },
        items_count: 1,
      },
    };

    checkoutServiceMock.submitCheckout.mockReturnValue(of(mockOrderResponse));

    // Simular selección de archivo
    const fakeFile = new File(['dummy-content'], 'comprobante.png', { type: 'image/png' });
    const event = {
      target: {
        files: [fakeFile],
      },
    } as unknown as Event;
    component.onFileSelected(event);

    component.checkoutForm.patchValue({
      customer_name: 'Ana López',
      customer_email: 'ana@example.com',
      customer_phone: '+584141234567',
      pago_movil: {
        bank_code: '0102',
        id_number: 'V-18765432',
        phone_number: '04141234567',
        reference: 'REF98765',
        amount: component.grandTotalVes(),
        payment_date: '2026-11-08',
      },
    });

    component.onSubmit();

    expect(checkoutServiceMock.submitCheckout).toHaveBeenCalledTimes(1);
    expect(Swal.fire).toHaveBeenCalledWith(
      expect.objectContaining({
        icon: 'success',
        title: '¡Pedido Registrado!',
      })
    );
  });
});
