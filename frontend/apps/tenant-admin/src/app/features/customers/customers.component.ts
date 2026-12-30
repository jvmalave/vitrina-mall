import { Component, OnInit, computed, inject, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { HttpClient, HttpParams } from '@angular/common/http';
import Swal from 'sweetalert2';

export interface CommunityRiskSnapshot {
  risk_level: 'trusted' | 'neutral' | 'caution' | 'high_risk';
  label: string;
  color: 'success' | 'secondary' | 'warning' | 'danger';
  summary: string;
  metrics?: {
    completed_credits: number;
    on_time_payments: number;
    late_payments: number;
    active_overdue: number;
    max_days_overdue: number;
  };
}

export interface CreditApplicationRecord {
  id: string;
  order_number: string;
  credit_public_token: string | null;
  status: string;
  customer_name: string;
  customer_email: string;
  customer_phone: string | null;
  id_number: string;
  grand_total: string;
  credit_down_payment_amount: string;
  credit_financed_amount: string;
  credit_installments_count: number;
  initial_percent: number;
  customer_notes: string;
  community_risk?: { risk_level?: string; overdue_count?: number; completed_count?: number };
  stock_audit?: { has_sufficient_stock: boolean; has_critical_stock: boolean; out_of_stock_items: string[]; suggested_hours: number };
  credit_approval_expires_at: string | null;
  credit_rejection_reason: string | null;
  created_at: string | null;
  items: { product_name: string; sku: string; quantity: number; unit_price: string; subtotal: string }[];
}

export interface CustomerRecord {
  id: string;
  full_name: string;
  id_number: string | null;
  phone: string | null;
  email: string | null;
  address: string | null;
  credit_limit: string;
  custom_initial_percent?: number | null;
  credit_blocked: boolean;
  credit_blocked_reason: string | null;
  current_balance: string;
  overdue_count?: number;
  next_due_date?: string | null;
  is_overdue?: boolean;
  community_risk?: CommunityRiskSnapshot;
  notes: string | null;
  created_at?: string;
}

export interface CustomerLedgerEntryRecord {
  id: number;
  customer_id: string;
  order_id: string | null;
  type: 'charge' | 'payment';
  amount: string;
  balance_after: string;
  payment_method: string | null;
  reference: string | null;
  due_date: string | null;
  installments_count: number;
  installment_frequency: string;
  status: 'open' | 'partial' | 'paid' | 'overdue';
  notes: string | null;
  created_at: string;
}

export interface CustomerSummaryInfo {
  total_customers: number;
  debtors_count: number;
  blocked_count: number;
  total_receivable_usd: string;
  total_receivable_ves: string;
  exchange_rate?: { rate_ves: string; value_date: string };
}

@Component({
  selector: 'app-customers',
  standalone: true,
  imports: [CommonModule, FormsModule],
  templateUrl: './customers.component.html',
  styleUrls: ['./customers.component.scss']
})
export class CustomersComponent implements OnInit {
  private readonly http = inject(HttpClient);
  private readonly apiUrl = '/api/v1/admin/customers';

  readonly customers = signal<CustomerRecord[]>([]);
  readonly summary = signal<CustomerSummaryInfo | null>(null);
  readonly isLoading = signal<boolean>(true);
  readonly isSyncing = signal<boolean>(false);
  readonly isSendingReminders = signal<boolean>(false);

  // Filtros
  readonly searchTerm = signal<string>('');
  readonly debtorsOnly = signal<boolean>(false);

  // Formulario Crear / Editar Cliente
  readonly showFormModal = signal<boolean>(false);
  readonly editingCustomerId = signal<string | null>(null);
  readonly formFullName = signal<string>('');
  readonly formIdNumber = signal<string>('');
  readonly formPhone = signal<string>('');
  readonly formEmail = signal<string>('');
  readonly formCreditLimit = signal<number>(0);
  readonly formCustomInitialPercent = signal<string>('');

  // Pestaña activa y Bandeja de Solicitudes de Crédito
  readonly activeView = signal<'directory' | 'applications'>('directory');
  readonly creditApplications = signal<CreditApplicationRecord[]>([]);
  readonly isLoadingApplications = signal<boolean>(false);
  readonly pendingApplicationsCount = computed<number>(
    () => this.creditApplications().filter((a) => a.status === 'credit_requested').length
  );

  // Modal de Evaluación de Solicitud
  readonly evaluatingApp = signal<CreditApplicationRecord | null>(null);
  readonly evalInitialPercent = signal<number>(30);
  readonly evalInstallmentsCount = signal<number>(2);
  readonly evalAddToTrusted = signal<boolean>(false);
  readonly evalCreditLimit = signal<number>(0);
  readonly evalCustomInitialPercent = signal<string>('');
  readonly evalRejectReason = signal<string>('');
  readonly isProcessingApp = signal<boolean>(false);
  readonly formCreditBlocked = signal<boolean>(false);
  readonly formCreditBlockedReason = signal<string>('');
  readonly formAddress = signal<string>('');
  readonly formNotes = signal<string>('');
  readonly isSavingCustomer = signal<boolean>(false);

  // Modal de Abono / Pago de Deuda
  readonly abonoCustomer = signal<CustomerRecord | null>(null);
  readonly abonoAmount = signal<number>(0);
  readonly abonoMethod = signal<string>('cash_usd');
  readonly abonoReference = signal<string>('');
  readonly abonoNotes = signal<string>('');
  readonly isSubmittingAbono = signal<boolean>(false);

  // Modal de Estado de Cuenta (Historial)
  readonly statementCustomer = signal<CustomerRecord | null>(null);
  readonly statementEntries = signal<CustomerLedgerEntryRecord[]>([]);
  readonly isLoadingStatement = signal<boolean>(false);

  readonly bcvRate = computed<number>(() => {
    const r = parseFloat(this.summary()?.exchange_rate?.rate_ves ?? '0');
    return Number.isNaN(r) ? 0 : r;
  });

  ngOnInit(): void {
    this.loadCustomers();
    this.loadCreditApplications();
  }

  loadCustomers(): void {
    this.isLoading.set(true);
    let params = new HttpParams();
    if (this.searchTerm().trim()) {
      params = params.set('search', this.searchTerm().trim());
    }
    if (this.debtorsOnly()) {
      params = params.set('debtors_only', 'true');
    }

    this.http.get<any>(this.apiUrl, { params }).subscribe({
      next: (res) => {
        this.customers.set(res.data || []);
        this.summary.set(res.summary || null);
        this.isLoading.set(false);
      },
      error: () => {
        this.isLoading.set(false);
      }
    });
  }

  toggleDebtorsOnly(): void {
    this.debtorsOnly.update((v) => !v);
    this.loadCustomers();
  }

  syncHistoricalOrders(): void {
    this.isSyncing.set(true);
    this.http.post<any>(`${this.apiUrl}/sync-orders`, {}).subscribe({
      next: (res) => {
        this.isSyncing.set(false);
        Swal.fire({
          icon: 'success',
          title: 'Directorio Sincronizado',
          text: res.message,
          confirmButtonColor: '#4BB543'
        });
        this.loadCustomers();
      },
      error: () => {
        this.isSyncing.set(false);
      }
    });
  }

  triggerRemindersNow(): void {
    this.isSendingReminders.set(true);
    this.http.post<any>(`${this.apiUrl}/send-reminders`, {}).subscribe({
      next: (res) => {
        this.isSendingReminders.set(false);
        Swal.fire({
          icon: 'info',
          title: 'Gestión de Cobranza',
          text: res.message,
          confirmButtonColor: '#0f172a'
        });
        this.loadCustomers();
      },
      error: () => {
        this.isSendingReminders.set(false);
      }
    });
  }

  async toggleCustomerBlock(c: CustomerRecord): Promise<void> {
    if (!c.credit_blocked) {
      const { value: reason, isConfirmed } = await Swal.fire({
        title: `Bloquear crédito a ${c.full_name}`,
        input: 'text',
        inputLabel: 'Motivo del bloqueo (ej. Mora reiterada / Incumplimiento de cuotas)',
        inputPlaceholder: 'Historial de mora en pagos anteriores',
        showCancelButton: true,
        confirmButtonText: '🚫 Bloquear Crédito',
        confirmButtonColor: '#EF4444',
        cancelButtonText: 'Cancelar'
      });

      if (!isConfirmed) return;

      this.http.patch<any>(`${this.apiUrl}/${c.id}/toggle-block`, {
        credit_blocked: true,
        credit_blocked_reason: reason || 'Bloqueado por historial de mora'
      }).subscribe({
        next: (res) => {
          Swal.fire({ icon: 'warning', title: 'Crédito Bloqueado', text: res.message, timer: 1800, showConfirmButton: false });
          this.loadCustomers();
        }
      });
    } else {
      this.http.patch<any>(`${this.apiUrl}/${c.id}/toggle-block`, {
        credit_blocked: false,
        credit_blocked_reason: null
      }).subscribe({
        next: (res) => {
          Swal.fire({ icon: 'success', title: 'Crédito Habilitado', text: res.message, timer: 1800, showConfirmButton: false });
          this.loadCustomers();
        }
      });
    }
  }

  openCreateModal(): void {
    this.editingCustomerId.set(null);
    this.formFullName.set('');
    this.formIdNumber.set('');
    this.formPhone.set('');
    this.formEmail.set('');
    this.formCreditLimit.set(0);
    this.formCustomInitialPercent.set('');
    this.formCreditBlocked.set(false);
    this.formCreditBlockedReason.set('');
    this.formAddress.set('');
    this.formNotes.set('');
    this.showFormModal.set(true);
  }

  openEditModal(c: CustomerRecord): void {
    this.editingCustomerId.set(c.id);
    this.formFullName.set(c.full_name);
    this.formIdNumber.set(c.id_number ?? '');
    this.formPhone.set(c.phone ?? '');
    this.formEmail.set(c.email ?? '');
    this.formCreditLimit.set(Number(c.credit_limit ?? 0));
    this.formCustomInitialPercent.set(c.custom_initial_percent !== null && c.custom_initial_percent !== undefined ? String(c.custom_initial_percent) : '');
    this.formCreditBlocked.set(Boolean(c.credit_blocked));
    this.formCreditBlockedReason.set(c.credit_blocked_reason ?? '');
    this.formAddress.set(c.address ?? '');
    this.formNotes.set(c.notes ?? '');
    this.showFormModal.set(true);
  }

  saveCustomer(): void {
    if (!this.formFullName().trim() || this.isSavingCustomer()) {
      return;
    }

    this.isSavingCustomer.set(true);
    const payload = {
      full_name: this.formFullName().trim(),
      id_number: this.formIdNumber().trim() || null,
      phone: this.formPhone().trim() || null,
      email: this.formEmail().trim() || null,
      credit_limit: Number(this.formCreditLimit() || 0),
      custom_initial_percent: this.formCustomInitialPercent().trim() !== '' ? Number(this.formCustomInitialPercent()) : null,
      credit_blocked: this.formCreditBlocked(),
      credit_blocked_reason: this.formCreditBlocked() ? (this.formCreditBlockedReason().trim() || 'Bloqueado por historial de mora') : null,
      address: this.formAddress().trim() || null,
      notes: this.formNotes().trim() || null
    };

    const id = this.editingCustomerId();
    const request$ = id
      ? this.http.put<any>(`${this.apiUrl}/${id}`, payload)
      : this.http.post<any>(this.apiUrl, payload);

    request$.subscribe({
      next: (res) => {
        this.isSavingCustomer.set(false);
        this.showFormModal.set(false);
        Swal.fire({
          icon: 'success',
          title: id ? 'Cliente Actualizado' : 'Cliente Registrado',
          text: res.message,
          timer: 1800,
          showConfirmButton: false
        });
        this.loadCustomers();
      },
      error: (err) => {
        this.isSavingCustomer.set(false);
        Swal.fire({
          icon: 'error',
          title: 'No se pudo guardar',
          text: err?.error?.message || 'Verifica los datos ingresados.'
        });
      }
    });
  }

  openAbonoModal(c: CustomerRecord): void {
    this.abonoCustomer.set(c);
    this.abonoAmount.set(Number(Number(c.current_balance).toFixed(2)));
    this.abonoMethod.set('cash_usd');
    this.abonoReference.set('');
    this.abonoNotes.set('');
  }

  submitAbono(): void {
    const customer = this.abonoCustomer();
    if (!customer || this.abonoAmount() <= 0 || this.isSubmittingAbono()) {
      return;
    }

    this.isSubmittingAbono.set(true);
    const payload = {
      amount: this.abonoAmount(),
      payment_method: this.abonoMethod(),
      reference: this.abonoReference().trim() || null,
      notes: this.abonoNotes().trim() || null
    };

    this.http.post<any>(`${this.apiUrl}/${customer.id}/payments`, payload).subscribe({
      next: () => {
        this.isSubmittingAbono.set(false);
        this.abonoCustomer.set(null);
        Swal.fire({
          icon: 'success',
          title: 'Abono Registrado y Notificado',
          text: `Se descontaron $${Number(payload.amount).toFixed(2)} USD del saldo de ${customer.full_name} y se envió el recibo por WhatsApp/Correo.`,
          confirmButtonColor: '#4BB543'
        });
        this.loadCustomers();
      },
      error: (err) => {
        this.isSubmittingAbono.set(false);
        Swal.fire({
          icon: 'error',
          title: 'Error al registrar abono',
          text: err?.error?.message || 'Monto inválido.'
        });
      }
    });
  }

  openStatement(c: CustomerRecord): void {
    this.statementCustomer.set(c);
    this.statementEntries.set([]);
    this.isLoadingStatement.set(true);

    this.http.get<any>(`${this.apiUrl}/${c.id}`).subscribe({
      next: (res) => {
        this.statementEntries.set(res.data?.entries || []);
        this.isLoadingStatement.set(false);
      },
      error: () => {
        this.isLoadingStatement.set(false);
      }
    });
  }

  asNumber(val: string | number | null | undefined): number {
    return Number(val ?? 0);
  }

  loadCreditApplications(): void {
    this.isLoadingApplications.set(true);
    this.http.get<{ status: string; data: CreditApplicationRecord[] }>('/api/v1/admin/credit-applications').subscribe({
      next: (res) => {
        this.creditApplications.set(res?.data ?? []);
        this.isLoadingApplications.set(false);
      },
      error: () => {
        this.isLoadingApplications.set(false);
      }
    });
  }

  openEvaluateModal(app: CreditApplicationRecord): void {
    this.evaluatingApp.set(app);
    this.evalInitialPercent.set(app.initial_percent ?? 30);
    this.evalInstallmentsCount.set(app.credit_installments_count || 2);
    this.evalAddToTrusted.set(false);
    this.evalCreditLimit.set(Number(app.grand_total || 0));
    this.evalCustomInitialPercent.set('');
    this.evalRejectReason.set('');
  }

  closeEvaluateModal(): void {
    this.evaluatingApp.set(null);
  }

  approveCreditApplication(): void {
    const app = this.evaluatingApp();
    if (!app) return;
    this.isProcessingApp.set(true);
    const payload = {
      initial_percent: Number(this.evalInitialPercent() || 0),
      installments_count: Number(this.evalInstallmentsCount() || 1),
      add_to_trusted_list: this.evalAddToTrusted(),
      credit_limit: this.evalAddToTrusted() ? Number(this.evalCreditLimit() || 0) : null,
      custom_initial_percent: this.evalAddToTrusted() && this.evalCustomInitialPercent().trim() !== ''
        ? Number(this.evalCustomInitialPercent())
        : null,
    };
    this.http.post<any>(`/api/v1/admin/credit-applications/${app.id}/approve`, payload).subscribe({
      next: () => {
        this.isProcessingApp.set(false);
        this.closeEvaluateModal();
        this.loadCreditApplications();
        this.loadCustomers();
      },
      error: (err) => {
        this.isProcessingApp.set(false);
        alert(err?.error?.message || 'No se pudo aprobar la solicitud.');
      }
    });
  }

  rejectCreditApplication(): void {
    const app = this.evaluatingApp();
    if (!app) return;
    const reason = this.evalRejectReason().trim();
    if (reason.length < 3) {
      alert('Indica un motivo breve para rechazar la solicitud.');
      return;
    }
    this.isProcessingApp.set(true);
    this.http.post<any>(`/api/v1/admin/credit-applications/${app.id}/reject`, { reason }).subscribe({
      next: () => {
        this.isProcessingApp.set(false);
        this.closeEvaluateModal();
        this.loadCreditApplications();
      },
      error: (err) => {
        this.isProcessingApp.set(false);
        alert(err?.error?.message || 'No se pudo rechazar la solicitud.');
      }
    });
  }

  copyPublicLink(app: CreditApplicationRecord): void {
    if (!app.credit_public_token) return;
    const storeHost = window.location.host.replace(/^admin./, '');
    const url = `${window.location.protocol}//${storeHost}/credit-approval/${app.credit_public_token}`;
    navigator.clipboard?.writeText(url);
    alert('Enlace copiado al portapapeles:\n' + url);
  }
}
