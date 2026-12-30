import {
  ChangeDetectionStrategy,
  Component,
  OnInit,
  computed,
  inject,
  signal,
} from '@angular/core';
import { CommonModule } from '@angular/common';
import {
  FormBuilder,
  FormGroup,
  ReactiveFormsModule,
  Validators,
} from '@angular/forms';
import { Router } from '@angular/router';
import Swal from 'sweetalert2';
import {
  CheckoutClientService,
  CouponApplyResponse,
} from '../../services/checkout-client.service';
import { CartClientService } from '../../services/cart-client.service';
import { TenantConfigService } from '../../services/tenant-config.service';
import { CartItemModel } from '../../models/cart.model';
import {
  AvailablePaymentMethodsResponse,
  MerchantPagoMovilInfo,
  PaymentMethod,
  PaymentMethodOption,
  PaymentTier,
  VENEZUELAN_BANKS,
  VenezuelanBankOption,
} from '../../models/checkout.model';

@Component({
  selector: 'app-checkout',
  standalone: true,
  imports: [CommonModule, ReactiveFormsModule],
  templateUrl: './checkout.component.html',
  styleUrls: ['./checkout.component.scss'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class CheckoutComponent implements OnInit {
  private readonly fb = inject(FormBuilder);
  private readonly router = inject(Router);
  public readonly checkoutService = inject(CheckoutClientService);
  public readonly cartService = inject(CartClientService);
  public readonly tenantConfig = inject(TenantConfigService, { optional: true });

  public checkoutForm!: FormGroup;
  public readonly bankOptions: readonly VenezuelanBankOption[] = VENEZUELAN_BANKS;

  // Estado reactivo de métodos de pago
  public readonly paymentTier = signal<PaymentTier>('single');
  public readonly availableMethods = signal<PaymentMethodOption[]>([]);
  readonly creditConfig = signal<{
    online_mode: 'trusted_only' | 'open_request';
    default_initial_percent: number;
    max_installments: number;
    auto_block_high_risk: boolean;
  } | null>(null);
  public readonly isAuthenticated = signal<boolean>(false);
  readonly selectedMethod = signal<PaymentMethod>('pago_movil');
  public readonly receiptImagePreview = signal<string | null>(null);
  public readonly receiptFileName = signal<string | null>(null);
  public readonly merchantCashUsd = computed(() => this.tenantConfig?.merchantCashUsd() ?? null);
  public readonly merchantZelle = computed(() => this.tenantConfig?.merchantZelle() ?? null);
  public readonly merchantBinance = computed(() => this.tenantConfig?.merchantBinance() ?? null);
  public readonly copiedField = signal<string | null>(null);
  private selectedReceiptFile: File | null = null;

  // Cupones y Descuentos (US-E07-02)
  public readonly appliedCouponCode = signal<string | null>(null);
  public readonly discountAmount = signal<number>(0.0);
  public readonly isApplyingCoupon = signal<boolean>(false);
  public readonly taxRate = 0.16;

  // Tasa Oficial BCV vigente (SSOT) y Datos Bancarios Receptores del Comercio
  public readonly exchangeRateVes = computed<string>(() => {
    return this.tenantConfig?.exchangeRateVes() || '914.0218';
  });

  public readonly exchangeRateValueDate = computed<string>(() => {
    return this.tenantConfig?.exchangeRateValueDate() || '';
  });

  public readonly merchantPagoMovil = computed<MerchantPagoMovilInfo>(() => {
    return (
      this.tenantConfig?.merchantPagoMovil() ?? {
        enabled: true,
        bank_code: '0102',
        bank_name: 'Banco de Venezuela',
        phone_number: '04122722086',
        id_number: 'V-15618001-6',
      }
    );
  });

  // Ítems reales provenientes del Carrito en Redis/Cliente
  public readonly cartItems = computed<readonly CartItemModel[]>(() => {
    return this.cartService.cartSummary()?.items ?? [];
  });

  // Cálculos Financieros Reactivos con Arrastre del Carrito Real
  public readonly subtotal = computed<number>(() => {
    const raw = this.cartService.cartSummary()?.subtotal;
    return typeof raw === 'number' ? raw : parseFloat(String(raw) || '0') || 0;
  });

  public readonly taxBreakdown = computed(() => {
    const grossSub = this.subtotal();
    const disc = this.discountAmount();
    const defaultRatePct = Number((this.taxRate * 100).toFixed(2));
    const includeTax = typeof this.tenantConfig?.pricesIncludeTax === 'function' ? this.tenantConfig.pricesIncludeTax() : false;

    let exempt = 0;
    let taxable = 0;
    let taxTotal = 0;
    const byRate = new Map<number, { rate: number; base: number; tax: number }>();

    for (const item of this.cartItems()) {
      const lineGross = Number(item.price) * Number(item.quantity);
      const lineDisc = grossSub > 0 ? disc * (lineGross / grossSub) : 0;
      const netAmount = Math.max(0, lineGross - lineDisc);
      const rate = item.tax_rate !== undefined && item.tax_rate !== null ? Number(item.tax_rate) : defaultRatePct;

      if (rate <= 0) {
        exempt += netAmount;
      } else if (includeTax) {
        const netBase = netAmount / (1 + rate / 100);
        const lineTax = netAmount - netBase;
        taxable += netBase;
        taxTotal += lineTax;
        const prev = byRate.get(rate) ?? { rate, base: 0, tax: 0 };
        prev.base += netBase;
        prev.tax += lineTax;
        byRate.set(rate, prev);
      } else {
        const lineTax = netAmount * (rate / 100);
        taxable += netAmount;
        taxTotal += lineTax;
        const prev = byRate.get(rate) ?? { rate, base: 0, tax: 0 };
        prev.base += netAmount;
        prev.tax += lineTax;
        byRate.set(rate, prev);
      }
    }

    const rateGroups = Array.from(byRate.values()).map((g) => ({
      rate: g.rate,
      base: Number(g.base.toFixed(2)),
      tax: Number(g.tax.toFixed(2)),
    }));

    return {
      exempt: Number(exempt.toFixed(2)),
      taxable: Number(taxable.toFixed(2)),
      tax: Number(taxTotal.toFixed(2)),
      rateGroups,
    };
  });

  public readonly taxRateGroups = computed(() => this.taxBreakdown().rateGroups);

  public readonly exemptSubtotal = computed<number>(() => this.taxBreakdown().exempt);

  public readonly taxableBase = computed<number>(() => this.taxBreakdown().taxable);

  public readonly taxAmount = computed<number>(() => this.taxBreakdown().tax);

  public readonly grandTotal = computed<number>(() => {
    return Number((this.exemptSubtotal() + this.taxableBase() + this.taxAmount()).toFixed(2));
  });

  /**
   * Conversión Monetaria Exacta a Bolívares (Bs.) equivalente a BCMath (bcmul + round half-up)
   * operando con enteros escalados para evitar errores de punto flotante IEEE 754.
   */
  public readonly grandTotalVes = computed<number>(() => {
    return this.convertUsdToVesExact(this.grandTotal(), this.exchangeRateVes());
  });

  openAuthModalForCredit(): void {
    if (typeof window !== 'undefined') {
      window.dispatchEvent(new CustomEvent('vitrina:open-login'));
    }
  }

  private hydrateAuthSession(): void {
    if (typeof window === 'undefined') return;
    this.checkoutService.checkAuthSession().subscribe({
      next: (res) => {
        const authenticated = Boolean(res?.authenticated && res?.user);
        this.isAuthenticated.set(authenticated);
        if (authenticated && res.user && this.checkoutForm) {
          this.checkoutForm.patchValue({
            customer_email: res.user.email,
            ...(res.user.name ? { customer_name: res.user.name } : {}),
            ...(res.user.phone ? { customer_phone: res.user.phone } : {}),
            ...(res.user.id_number ? { credit_request: { id_number: res.user.id_number } } : {}),
          });
        }
      },
      error: () => {
        this.isAuthenticated.set(false);
      },
    });
  }

  private syncCreditDefaults(): void {
    const minInitial = Number(this.creditConfig()?.default_initial_percent ?? 0);
    const initialCtrl = this.checkoutForm?.get('credit_request.initial_percent');
    if (!initialCtrl) return;

    initialCtrl.setValidators([Validators.required, Validators.min(minInitial), Validators.max(90)]);
    const currentVal = Number(initialCtrl.value ?? 0);
    if (!Number.isFinite(currentVal) || currentVal < minInitial) {
      initialCtrl.setValue(minInitial);
    }
    initialCtrl.updateValueAndValidity({ emitEvent: false });
  }

  public clampCreditInitialPercent(): void {
    const minInitial = Number(this.creditConfig()?.default_initial_percent ?? 0);
    const initialCtrl = this.checkoutForm?.get('credit_request.initial_percent');
    if (!initialCtrl) return;

    const currentVal = Number(initialCtrl.value);
    if (!Number.isFinite(currentVal) || currentVal < minInitial) {
      initialCtrl.setValue(minInitial);
    } else if (currentVal > 90) {
      initialCtrl.setValue(90);
    }
    initialCtrl.updateValueAndValidity({ emitEvent: false });
  }

  ngOnInit(): void {
    this.hydrateAuthSession();
    if (typeof window !== 'undefined') {
      window.addEventListener('vitrina:auth-changed', (ev: Event) => {
        const detail = (ev as CustomEvent)?.detail;
        this.isAuthenticated.set(Boolean(detail?.authenticated));
        if (detail?.authenticated && detail?.user?.email && this.checkoutForm) {
          this.checkoutForm.patchValue({
            customer_email: detail.user.email,
            ...(detail.user.name ? { customer_name: detail.user.name } : {}),
            ...(detail.user.phone ? { customer_phone: detail.user.phone } : {}),
            ...(detail.user.id_number ? { credit_request: { id_number: detail.user.id_number } } : {})
          });
        }
      });
    }
    // Si el carrito está vacío, reorientar al catálogo
    if (this.cartService.totalItems() === 0) {
      setTimeout(() => {
        if (this.cartService.totalItems() === 0) {
          this.router.navigate(['/']);
        }
      }, 300);
    }

    if (this.tenantConfig && !this.tenantConfig.isLoaded()) {
      this.tenantConfig.loadTenantSettings().subscribe({
        next: () => this.syncPagoMovilAmount(),
        error: () => {},
      });
    }

    this.initForm();
    this.loadPaymentConfiguration();
  }

  public convertUsdToVesExact(usdAmount: number, rateVesStr: string): number {
    const usdCents = Math.round((Number(usdAmount) || 0) * 100);
    const rateScaled = Math.round((parseFloat(String(rateVesStr).replace(',', '.')) || 0) * 10000);
    const productScaled = usdCents * rateScaled;
    const vesCents = Math.round(productScaled / 10000);
    return Number((vesCents / 100).toFixed(2));
  }

  private initForm(): void {
    const today = new Date().toISOString().slice(0, 10);
    const initialAmount = this.grandTotalVes() > 0 ? this.grandTotalVes() : this.grandTotal();

    this.checkoutForm = this.fb.group({
      customer_name: ['', [Validators.required, Validators.minLength(3)]],
      customer_email: ['', [Validators.required, Validators.email]],
      customer_phone: ['', [Validators.required, Validators.minLength(7)]],
      coupon_code_input: [''],

      pago_movil: this.fb.group({
        bank_code: ['0102', [Validators.required]],
        id_number: [
          '',
          [Validators.required, Validators.pattern(/^[VEJPGvejpg][0-9-]+$/)],
        ],
        phone_number: ['', [Validators.required, Validators.minLength(10)]],
        reference: ['', [Validators.required, Validators.minLength(4)]],
        amount: [initialAmount, [Validators.required, Validators.min(0.01)]],
        payment_date: [today, [Validators.required]],
      }),
      manual_payment: this.fb.group({
        reference: ['', [Validators.required, Validators.minLength(4)]],
        payer_identifier: [''],
      }),
      credit_request: this.fb.group({
        initial_percent: [0, [Validators.required, Validators.min(0), Validators.max(90)]],
        id_number: ['', [Validators.required, Validators.minLength(5)]],
        installments_count: [1, [Validators.required, Validators.min(1), Validators.max(12)]],
        notes: [''],
      }),
    });
  }

  private loadPaymentConfiguration(): void {
    this.checkoutService.getAvailablePaymentMethods().subscribe({
      next: (res: AvailablePaymentMethodsResponse) => {
        this.paymentTier.set(res.data.payment_tier);
        this.availableMethods.set(res.data.available_methods);
        this.creditConfig.set(res.data.credit_config ?? null);
        this.syncCreditDefaults();
        this.selectedMethod.set(res.data.default_method);

        const firstAvailable = res.data.available_methods?.[0]?.id ?? 'pago_movil';
        this.selectedMethod.set(res.data.default_method || firstAvailable);
        this.syncPagoMovilAmount();
        this.onSelectMethod(this.selectedMethod());
      },
      error: () => {
        this.paymentTier.set('single');
        this.selectedMethod.set('pago_movil');
        this.syncPagoMovilAmount();
      },
    });
  }

  public syncPagoMovilAmount(): void {
    const pmGroup = this.checkoutForm?.get('pago_movil');
    if (pmGroup) {
      const targetAmount = this.grandTotalVes() > 0 ? this.grandTotalVes() : this.grandTotal();
      pmGroup.get('amount')?.setValue(targetAmount);
    }
  }

  public onSelectMethod(method: PaymentMethod): void {
    this.selectedMethod.set(method);
    if (method === 'credit') {
      this.syncCreditDefaults();
    }
    const pmGroup = this.checkoutForm.get('pago_movil');
    const manualGroup = this.checkoutForm.get('manual_payment');
    const creditGroup = this.checkoutForm.get('credit_request');

    if (method === 'pago_movil') {
      pmGroup?.enable();
      manualGroup?.disable();
      creditGroup?.disable();
      this.syncPagoMovilAmount();
    } else if (method === 'zelle' || method === 'binance') {
      pmGroup?.disable();
      manualGroup?.enable();
      creditGroup?.disable();
    } else if (method === 'credit') {
      pmGroup?.disable();
      manualGroup?.disable();
      creditGroup?.enable();
    } else {
      pmGroup?.disable();
      manualGroup?.disable();
      creditGroup?.disable();
    }
  }

  /**
   * Copia robusta al portapapeles con fallback mediante textarea temporal para evitar bloqueos en HTTP local.
   */
  public async copyToClipboard(value: string, fieldKey: string): Promise<void> {
    const cleanValue = String(value).trim();
    try {
      if (typeof navigator !== 'undefined' && navigator.clipboard?.writeText) {
        await navigator.clipboard.writeText(cleanValue);
      } else {
        this.fallbackCopyTextToClipboard(cleanValue);
      }
    } catch {
      this.fallbackCopyTextToClipboard(cleanValue);
    }

    this.copiedField.set(fieldKey);
    setTimeout(() => {
      if (this.copiedField() === fieldKey) {
        this.copiedField.set(null);
      }
    }, 2000);
  }

  private fallbackCopyTextToClipboard(text: string): void {
    const textArea = document.createElement('textarea');
    textArea.value = text;
    textArea.style.position = 'fixed';
    textArea.style.top = '0';
    textArea.style.left = '0';
    textArea.style.opacity = '0';
    document.body.appendChild(textArea);
    textArea.focus();
    textArea.select();
    try {
      document.execCommand('copy');
    } catch {
      // Ignorar
    }
    document.body.removeChild(textArea);
  }

  public async copyAllMerchantBankData(): Promise<void> {
    const pm = this.merchantPagoMovil();
    const amountBs = this.grandTotalVes().toFixed(2);
    const summaryText = `Banco: ${pm.bank_code} (${pm.bank_name}) | Teléfono: ${pm.phone_number} | RIF/CI: ${pm.id_number} | Monto: Bs. ${amountBs}`;
    await this.copyToClipboard(summaryText, 'all');
  }

  public onFileSelected(event: Event): void {
    const input = event.target as HTMLInputElement;
    if (input.files && input.files[0]) {
      const file = input.files[0];

      if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) {
        Swal.fire({
          icon: 'error',
          title: 'Formato inválido',
          text: 'Solo se admiten comprobantes en formato JPG, PNG o WebP.',
        });
        return;
      }

      if (file.size > 5 * 1024 * 1024) {
        Swal.fire({
          icon: 'error',
          title: 'Archivo muy pesado',
          text: 'La imagen del comprobante no debe superar los 5 MB.',
        });
        return;
      }

      this.selectedReceiptFile = file;
      this.receiptFileName.set(file.name);

      const reader = new FileReader();
      reader.onload = () => this.receiptImagePreview.set(reader.result as string);
      reader.readAsDataURL(file);
    }
  }

  public applyCoupon(): void {
    const code = this.checkoutForm.get('coupon_code_input')?.value;
    if (!code || !code.trim()) {
      Swal.fire({
        icon: 'warning',
        title: 'Código requerido',
        text: 'Por favor, ingrese un código de cupón.',
      });
      return;
    }

    this.isApplyingCoupon.set(true);

    this.checkoutService.applyCoupon(code, this.subtotal()).subscribe({
      next: (res: CouponApplyResponse) => {
        this.isApplyingCoupon.set(false);

        const data = res.data;
        const discount = parseFloat(data?.discount_amount ?? '0');
        const appliedCode = data?.applied_coupon_code ?? code.toUpperCase();

        this.discountAmount.set(isNaN(discount) ? 0 : discount);
        this.appliedCouponCode.set(appliedCode);
        this.syncPagoMovilAmount();

        Swal.fire({
          icon: 'success',
          title: '¡Cupón Aplicado!',
          text: `Se aplicó el cupón ${appliedCode} con un descuento de $${discount.toFixed(2)}.`,
          timer: 2000,
          showConfirmButton: false,
        });
      },
      error: (err: { error?: { message?: string; error?: string } }) => {
        this.isApplyingCoupon.set(false);
        const errorMsg =
          err?.error?.message ||
          err?.error?.error ||
          'El cupón ingresado no es válido o no cumple con las condiciones requeridas.';
        Swal.fire({
          icon: 'error',
          title: 'Cupón No Válido',
          text: errorMsg,
        });
      },
    });
  }

  public removeCoupon(): void {
    this.appliedCouponCode.set(null);
    this.discountAmount.set(0);
    this.checkoutForm.get('coupon_code_input')?.setValue('');
    this.syncPagoMovilAmount();
  }

  public onSubmit(): void {
    if (this.selectedMethod() === 'pago_movil') {
      const pmGroup = this.checkoutForm.get('pago_movil');
      if (pmGroup?.invalid) {
        pmGroup.markAllAsTouched();
        Swal.fire({
          icon: 'warning',
          title: 'Formulario incompleto',
          text: 'Por favor, complete los datos obligatorios del Pago Móvil.',
        });
        return;
      }
      if (!this.selectedReceiptFile) {
        Swal.fire({
          icon: 'warning',
          title: 'Capture requerido',
          text: 'Debe adjuntar la captura del comprobante bancario para continuar.',
        });
        return;
      }
    }

    if (this.selectedMethod() === 'credit') {
      const creditGroup = this.checkoutForm.get('credit_request');
      if (creditGroup?.invalid) {
        creditGroup.markAllAsTouched();
        Swal.fire({
          icon: 'warning',
          title: 'Datos de crédito incompletos',
          text: 'Ingresa tu cédula o RIF y selecciona la cantidad de cuotas semanales.',
        });
        return;
      }
    }

    // Datos generales de contacto
    const nameCtrl = this.checkoutForm.get('customer_name');
    const emailCtrl = this.checkoutForm.get('customer_email');
    const phoneCtrl = this.checkoutForm.get('customer_phone');

    if (nameCtrl?.invalid || emailCtrl?.invalid || phoneCtrl?.invalid) {
      nameCtrl?.markAsTouched();
      emailCtrl?.markAsTouched();
      phoneCtrl?.markAsTouched();
      Swal.fire({
        icon: 'warning',
        title: 'Datos de contacto incompletos',
        text: 'Por favor, verifique su nombre, correo y teléfono.',
      });
      return;
    }

    if (this.cartItems().length === 0) {
      Swal.fire({
        icon: 'warning',
        title: 'Carrito vacío',
        text: 'No hay productos en su carrito de compras.',
      });
      return;
    }

    const formValues = this.checkoutForm.getRawValue();
    let reportedCurrency: 'VES' | 'USD' = 'VES';

    if (this.selectedMethod() === 'pago_movil') {
      const reported = Number(formValues.pago_movil.amount);
      const expectedVes = this.grandTotalVes();
      const expectedUsd = this.grandTotal();

      const matchesVes = Math.abs(reported - expectedVes) <= 0.01;
      const matchesUsd = Math.abs(reported - expectedUsd) <= 0.01;

      if (!matchesVes && !matchesUsd) {
        Swal.fire({
          icon: 'error',
          title: 'Monto discrepante',
          text: `El monto reportado (Bs. ${reported.toFixed(2)}) debe coincidir exactamente con el total del pedido en Bolívares (Bs. ${expectedVes.toFixed(2)}).`,
        });
        return;
      }

      reportedCurrency = matchesVes && expectedVes > 0 ? 'VES' : 'USD';
    }

    const orderItems = this.cartItems().map((item: CartItemModel) => ({
      variant_id: Number(item.variant_id),
      quantity: item.quantity,
    }));

    const payload = {
      paymentTier: this.paymentTier(),
      paymentMethod: this.selectedMethod(),
      customer: {
        name: formValues.customer_name,
        email: formValues.customer_email,
        phone: formValues.customer_phone,
      },
      couponCode: this.appliedCouponCode(),
      items: orderItems,
      pagoMovil:
        this.selectedMethod() === 'pago_movil'
          ? {
              ...formValues.pago_movil,
              currency: reportedCurrency,
              receipt_image: this.selectedReceiptFile,
            }
          : null,
      creditRequest:
        this.selectedMethod() === 'credit'
          ? {
              id_number: String(formValues.credit_request?.id_number || '').trim().toUpperCase(),
              initial_percent: Number(
                formValues.credit_request?.initial_percent ??
                  this.creditConfig()?.default_initial_percent ??
                  0
              ),
              installments_count: Number(formValues.credit_request?.installments_count || 1),
              notes: String(formValues.credit_request?.notes || '').trim(),
            }
          : null,
    };

    this.checkoutService.submitCheckout(payload).subscribe({
      next: (res) => {
        this.cartService.clearCart();

        if (this.selectedMethod() === 'pago_movil') {
          Swal.fire({
            icon: 'success',
            title: '¡Pedido Registrado!',
            text: `Su orden #${res.data.order_number} fue recibida. El comercio validará los fondos bancarios para autorizar el despacho.`,
            confirmButtonText: 'Volver a la Tienda',
          }).then(() => {
            this.router.navigate(['/']);
          });
        } else if (this.selectedMethod() === 'credit') {
          const meta: any = (res as any)?.data?.payment_session?.metadata ?? {};
          if (meta.status === 'credit_approved_awaiting_down_payment' && meta.credit_public_token) {
            this.router.navigate(['/credit-approval', meta.credit_public_token]);
            return;
          }
          Swal.fire({
            icon: 'success',
            title: '¡Solicitud de Crédito Enviada!',
            text: `Tu solicitud #${res.data.order_number} fue enviada al comercio para aprobación. Recibirás confirmación por WhatsApp y correo.`,
            confirmButtonText: 'Volver a la Tienda',
          }).then(() => {
            this.router.navigate(['/']);
          });
        } else {
          Swal.fire({
            icon: 'info',
            title: 'Conectando con Pasarela',
            text: 'Redirigiendo a la pasarela segura de pago...',
            timer: 2000,
            showConfirmButton: false,
          });
        }
      },
      error: (err: { error?: { message?: string } }) => {
        const errorMsg =
          err?.error?.message ||
          'Ocurrió un error al procesar el checkout transaccional.';
        Swal.fire({
          icon: 'error',
          title: 'Error en Checkout',
          text: errorMsg,
        });
      },
    });
  }
}
