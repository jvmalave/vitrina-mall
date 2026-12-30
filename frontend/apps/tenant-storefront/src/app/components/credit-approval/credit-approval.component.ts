import { Component, OnInit, computed, inject, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { HttpClient } from '@angular/common/http';
import { TenantConfigService } from '../../services/tenant-config.service';
import { CheckoutClientService } from '../../services/checkout-client.service';
import { NotificationService } from '../../services/notification.service';

interface PublicCreditApplication {
  order_number: string;
  status: string;
  customer_name: string;
  grand_total: string;
  credit_down_payment_amount: string;
  credit_financed_amount: string;
  credit_installments_count: number;
  credit_approval_expires_at: string | null;
  allowed_electronic_methods: string[];
  relative_schedule: { number: number; relative_label: string; amount_usd: string }[];
  items: { product_name: string; quantity: number; subtotal: string }[];
}

type ElectronicMethodId = 'pago_movil' | 'zelle' | 'binance';

@Component({
  selector: 'app-credit-approval',
  standalone: true,
  imports: [CommonModule, FormsModule, RouterLink],
  templateUrl: './credit-approval.component.html',
  styleUrl: './credit-approval.component.scss',
})
export class CreditApprovalComponent implements OnInit {
  private readonly route = inject(ActivatedRoute);
  private readonly http = inject(HttpClient);
  private readonly tenantConfig = inject(TenantConfigService);
  private readonly checkoutService = inject(CheckoutClientService);
  private readonly notification = inject(NotificationService);

  readonly bankOptions = [
    { code: '0102', name: '0102 - Banco de Venezuela' },
    { code: '0134', name: '0134 - Banesco' },
    { code: '0105', name: '0105 - Banco Mercantil' },
    { code: '0108', name: '0108 - BBVA Provincial' },
    { code: '0191', name: '0191 - Banco Nacional de Crédito (BNC)' },
    { code: '0114', name: '0114 - Bancaribe' },
    { code: '0172', name: '0172 - Bancamiga' },
    { code: '0174', name: '0174 - Banplus' },
    { code: '0163', name: '0163 - Banco del Tesoro' },
    { code: '0175', name: '0175 - Banco Bicentenario' },
    { code: '0115', name: '0115 - Banco Exterior' },
    { code: '0138', name: '0138 - Banco Plaza' },
    { code: '0151', name: '0151 - BFC Banco Fondo Común' },
    { code: '0156', name: '0156 - 100% Banco' },
    { code: '0168', name: '0168 - Bancrecer' },
    { code: '0169', name: '0169 - Mi Banco' },
    { code: '0171', name: '0171 - Banco Activo' },
    { code: '0177', name: '0177 - Banfanb' },
    { code: '0128', name: '0128 - Banco Caroní' },
    { code: '0137', name: '0137 - Banco Sofitasa' },
    { code: '0104', name: '0104 - Venezolano de Crédito' },
  ];

  readonly token = signal<string>('');
  readonly app = signal<PublicCreditApplication | null>(null);
  readonly isLoading = signal<boolean>(true);
  readonly errorMessage = signal<string>('');

  readonly merchantPagoMovil = this.tenantConfig.merchantPagoMovil;
  readonly merchantZelle = this.tenantConfig.merchantZelle;
  readonly merchantBinance = this.tenantConfig.merchantBinance;
  readonly exchangeRateVes = this.tenantConfig.exchangeRateVes;
  readonly exchangeRateValueDate = this.tenantConfig.exchangeRateValueDate;

  readonly electronicMethods = signal<{ id: ElectronicMethodId; label: string }[]>([
    { id: 'pago_movil', label: 'Pago Móvil (Bs.)' },
  ]);
  readonly selectedMethod = signal<ElectronicMethodId>('pago_movil');

  readonly termsAccepted = signal<boolean>(false);
  readonly bankCode = signal<string>('0102');
  readonly idNumber = signal<string>('');
  readonly phoneNumber = signal<string>('');
  readonly reference = signal<string>('');
  readonly paidAmount = signal<string>('');
  readonly paymentDate = signal<string>(this.getTodayCaracasDate());
  readonly payerIdentifier = signal<string>('');
  readonly receiptFile = signal<File | null>(null);
  readonly receiptFileName = signal<string>('');
  readonly receiptImagePreview = signal<string | null>(null);
  readonly copiedField = signal<string | null>(null);
  readonly isSubmitting = signal<boolean>(false);
  readonly submittedSuccess = signal<boolean>(false);

  readonly grandTotalUsd = computed(() => this.toNumber(this.app()?.grand_total));
  readonly downPaymentUsd = computed(() => this.toNumber(this.app()?.credit_down_payment_amount));
  readonly financedUsd = computed(() => this.toNumber(this.app()?.credit_financed_amount));
  readonly downPaymentVes = computed(() => {
    const usd = this.downPaymentUsd();
    const rate = this.toNumber(this.exchangeRateVes());
    if (usd <= 0 || rate <= 0) return 0;
    return Math.round(usd * rate * 100) / 100;
  });

  ngOnInit(): void {
    const t = this.route.snapshot.paramMap.get('token') ?? '';
    this.token.set(t);
    if (!t) {
      this.errorMessage.set('Enlace inválido.');
      this.isLoading.set(false);
      return;
    }

    if (!this.tenantConfig.isLoaded()) {
      this.tenantConfig.loadTenantSettings().subscribe({
        next: () => this.syncDefaultPaidAmount(),
      });
    }

    this.checkoutService.getAvailablePaymentMethods().subscribe({
      next: (res) => {
        const allowed: ElectronicMethodId[] = ['pago_movil', 'zelle', 'binance'];
        const labelMap: Record<ElectronicMethodId, string> = {
          pago_movil: 'Pago Móvil (Bs.)',
          zelle: 'Zelle (USD)',
          binance: 'Binance Pay (USDT)',
        };
        const filtered = (res?.data?.available_methods ?? [])
          .filter((m) => allowed.includes(m.id as ElectronicMethodId))
          .map((m) => {
            const id = m.id as ElectronicMethodId;
            return { id, label: labelMap[id] };
          });

        if (filtered.length > 0) {
          this.electronicMethods.set(filtered);
          this.selectedMethod.set(filtered[0].id);
          this.syncDefaultPaidAmount();
        }
      },
      error: () => {
        this.electronicMethods.set([
          { id: 'pago_movil', label: 'Pago Móvil (Bs.)' },
          { id: 'zelle', label: 'Zelle (USD)' },
        ]);
      },
    });

    this.checkoutService.checkAuthSession().subscribe({
      next: (res) => {
        if (res?.authenticated && res.user) {
          if (res.user.id_number && !this.idNumber()) {
            this.idNumber.set(res.user.id_number);
          }
          if (res.user.phone && !this.phoneNumber()) {
            this.phoneNumber.set(res.user.phone);
          }
          if (res.user.email && !this.payerIdentifier()) {
            this.payerIdentifier.set(res.user.email);
          }
        }
      },
    });

    this.http
      .get<{ status: string; data: PublicCreditApplication }>(`/api/v1/checkout/credit-applications/${t}`)
      .subscribe({
        next: (res) => {
          this.app.set(res.data);
          this.syncDefaultPaidAmount();
          this.isLoading.set(false);
        },
        error: (err) => {
          this.errorMessage.set(err?.error?.message || 'No encontramos esta solicitud de crédito.');
          this.isLoading.set(false);
        },
      });
  }

  toNumber(value: string | number | null | undefined): number {
    const parsed = Number(value ?? 0);
    return Number.isFinite(parsed) ? parsed : 0;
  }

  onPaidAmountChange(value: string | number | null): void {
    this.paidAmount.set(value === null || value === undefined ? '' : String(value));
  }

  onSelectMethod(method: ElectronicMethodId): void {
    this.selectedMethod.set(method);
    this.syncDefaultPaidAmount();
  }

  syncDefaultPaidAmount(): void {
    if (this.selectedMethod() === 'pago_movil') {
      const ves = this.downPaymentVes();
      if (ves > 0) {
        this.paidAmount.set(ves.toFixed(2));
      }
    } else {
      const usd = this.downPaymentUsd();
      if (usd > 0) {
        this.paidAmount.set(usd.toFixed(2));
      }
    }
  }

  copyToClipboard(text: string, fieldKey: string): void {
    if (!text || typeof navigator === 'undefined' || !navigator.clipboard) return;
    void navigator.clipboard.writeText(text).then(() => {
      this.copiedField.set(fieldKey);
      setTimeout(() => {
        if (this.copiedField() === fieldKey) {
          this.copiedField.set(null);
        }
      }, 2000);
    });
  }

  copyAllMerchantBankData(): void {
    const pm = this.merchantPagoMovil();
    const summary = [
      `Banco: ${pm.bank_code} - ${pm.bank_name}`,
      `Teléfono: ${pm.phone_number}`,
      `RIF/CI: ${pm.id_number}`,
      `Monto Inicial: Bs. ${this.downPaymentVes().toFixed(2)}`,
    ].join('\n');
    this.copyToClipboard(summary, 'all');
  }

  onFileSelected(event: Event): void {
    const input = event.target as HTMLInputElement;
    const file = input?.files?.[0] ?? null;
    this.receiptFile.set(file);
    this.receiptFileName.set(file ? file.name : '');

    if (!file) {
      this.receiptImagePreview.set(null);
      return;
    }

    const reader = new FileReader();
    reader.onload = () => {
      this.receiptImagePreview.set(typeof reader.result === 'string' ? reader.result : null);
    };
    reader.readAsDataURL(file);
  }

  submitDownPayment(): void {
    if (!this.termsAccepted()) {
      void this.notification.warning(
        'Acepta las condiciones',
        'Debes marcar la casilla de aceptación de condiciones del crédito antes de reportar tu inicial.'
      );
      return;
    }

    const method = this.selectedMethod();
    if (this.reference().trim().length < 4) {
      void this.notification.warning(
        'Referencia requerida',
        'Ingresa el número de referencia o confirmación de tu pago (mínimo 4 caracteres).'
      );
      return;
    }

    if (method === 'pago_movil') {
      if (!this.idNumber().trim() || !this.phoneNumber().trim()) {
        void this.notification.warning(
          'Datos de Pago Móvil incompletos',
          'Indica tu cédula o RIF y el teléfono desde donde realizaste el Pago Móvil.'
        );
        return;
      }
    }

    const file = this.receiptFile();
    if (!file) {
      void this.notification.warning(
        'Comprobante requerido',
        'Adjunta el capture o comprobante de pago para que el comercio pueda verificar tu inicial.'
      );
      return;
    }

    this.isSubmitting.set(true);

    const formData = new FormData();
    formData.append('terms_accepted', '1');
    formData.append('payment_method', method);
    formData.append('reference', this.reference().trim());

    if (method === 'pago_movil') {
      formData.append('bank_code', this.bankCode());
      formData.append('id_number', this.idNumber().trim().toUpperCase());
      formData.append('phone_number', this.phoneNumber().trim());
      if (this.paidAmount()) {
        formData.append('amount', String(this.paidAmount()));
      }
      if (this.paymentDate()) {
        formData.append('payment_date', this.paymentDate());
      }
    } else {
      formData.append('bank_code', method.toUpperCase());
      if (this.payerIdentifier().trim()) {
        formData.append('payer_identifier', this.payerIdentifier().trim());
      }
      formData.append('amount', this.downPaymentUsd().toFixed(2));
      formData.append('payment_date', this.getTodayCaracasDate());
    }

    formData.append('receipt_image', file);

    this.http
      .post<{ status: string; message?: string }>(
        `/api/v1/checkout/credit-applications/${this.token()}/down-payment`,
        formData
      )
      .subscribe({
        next: (res) => {
          this.isSubmitting.set(false);
          this.submittedSuccess.set(true);
          void this.notification.success(
            '¡Inicial reportada!',
            res?.message || 'Tu comprobante fue enviado al comercio para verificación y despacho.'
          );
        },
        error: (err) => {
          this.isSubmitting.set(false);
          void this.notification.error(
            'Error al reportar inicial',
            err?.error?.message || 'No se pudo enviar el comprobante. Revisa los datos e intenta nuevamente.'
          );
        },
      });
  }

  private getTodayCaracasDate(): string {
    try {
      return new Date().toLocaleDateString('en-CA', { timeZone: 'America/Caracas' });
    } catch {
      return new Date().toISOString().slice(0, 10);
    }
  }
}
