import { Component, computed, inject, OnInit, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import Swal from 'sweetalert2';
import { TenantSettingsClientService } from '../../core/services/tenant-settings-client.service';
import {
  TenantTeamMemberDTO,
  TenantTeamRole,
  TenantUserClientService,
} from '../../core/services/tenant-user-client.service';
import { AuthClientService } from '../../core/services/auth-client.service';
import { NotificationService } from '../../core/services/notification.service';
import {
  TenantAdminSettingsDTO,
  TenantPlanInfo,
  UpdateTenantSettingsPayload,
} from '../../core/models/tenant-settings.model';

export interface VenezuelanBankOption {
  code: string;
  name: string;
}

@Component({
  selector: 'app-settings',
  standalone: true,
  imports: [CommonModule, FormsModule],
  templateUrl: './settings.component.html',
  styleUrls: ['./settings.component.scss'],
})
export class SettingsComponent implements OnInit {
  private readonly settingsService = inject(TenantSettingsClientService);
  readonly settingsClient = this.settingsService;
  private readonly notificationService = inject(NotificationService);
  public readonly teamService = inject(TenantUserClientService);
  public readonly authService = inject(AuthClientService);

  // Catálogo estándar de bancos nacionales para Pago Móvil Interbancario
  readonly bankOptions: VenezuelanBankOption[] = [
    { code: '0102', name: '0102 — Banco de Venezuela' },
    { code: '0134', name: '0134 — Banesco Banco Universal' },
    { code: '0105', name: '0105 — Banco Mercantil' },
    { code: '0108', name: '0108 — BBVA Provincial' },
    { code: '0191', name: '0191 — Banco Nacional de Crédito (BNC)' },
    { code: '0172', name: '0172 — Bancamiga Banco Universal' },
    { code: '0114', name: '0114 — Bancaribe' },
    { code: '0174', name: '0174 — Banplus' },
  ];

  readonly isLoading = signal<boolean>(false);
  readonly showNewMemberPassword = signal<boolean>(false);

  toggleNewMemberPassword(): void {
    this.showNewMemberPassword.update((v) => !v);
  }
  readonly isSaving = signal<boolean>(false);

  // Información de Gobernanza del Plan de Suscripción
  readonly planInfo = signal<TenantPlanInfo>({
    level: 1,
    name: 'Plan Emprendedor',
    slug: 'emprendedor',
    subscription_status: 'active',
    max_products: 40,
    commission_rate: '0.00',
    has_academy_access: true,
    allows_payment_gateways: false,
    payment_tier: 'single',
  });

  readonly communityName = signal<string>('');
  readonly tenantSlug = signal<string>('');

  // Computed: Determina si el plan suscrito habilita pasarelas automatizadas (Crecimiento = 2 / Consolidado = 3)
  readonly allowsPaymentGateways = computed<boolean>(() => {
    const plan = this.planInfo();
    return plan.level >= 2 && plan.allows_payment_gateways;
  });

  // 1. Identidad Comercial, Fiscal y Contacto
  readonly name = signal<string>('');
  readonly taxId = signal<string>('');
  readonly contactEmail = signal<string>('');
  readonly whatsappPhone = signal<string>('');
  readonly address = signal<string>('');

  // 2. Branding de Vitrina PWA, Finanzas y Tasa Oficial BCV (SSOT Readonly)
  readonly primaryColor = signal<string>('#0F172A');
  readonly secondaryColor = signal<string>('#3B82F6');
  readonly activeSettingsTab = signal<'branding' | 'finance' | 'gateways' | 'communications' | 'team'>('branding');
  readonly logoUrl = signal<string>('');
  readonly bannerUrl = signal<string>('');
  readonly bannerTitle = signal<string>('');
  readonly bannerSubtitle = signal<string>('');
  readonly isUploadingLogo = signal<boolean>(false);
  readonly isUploadingBanner = signal<boolean>(false);
  readonly currency = signal<string>('USD');
  readonly taxRate = signal<number | string>('16.00');
  readonly pricesIncludeTax = signal<boolean>(true);
  readonly bcvRateVes = signal<string>('914.0218');
  readonly bcvOperationDate = signal<string>('');
  readonly bcvValueDate = signal<string>('');
  readonly bcvSource = signal<string>('BCV_OFFICIAL');

  // 3. Método de Pago: Pago Móvil (Disponible en Demo, Emprendedor, Crecimiento y Consolidado)
  readonly pagoMovilEnabled = signal<boolean>(true);
  readonly pagoMovilBankCode = signal<string>('0102');
  readonly pagoMovilPhone = signal<string>('');
  readonly pagoMovilIdNumber = signal<string>('');

  // 4. Pasarelas Automatizadas (Exclusivas para Plan Crecimiento y Consolidado)
  readonly stripeEnabled = signal<boolean>(false);
  readonly stripePublicKey = signal<string>('');
  readonly stripeSecretKey = signal<string>('');

  readonly mercadopagoEnabled = signal<boolean>(false);
  readonly mercadopagoPublicKey = signal<string>('');
  readonly mercadopagoAccessToken = signal<string>('');

  readonly cashUsdEnabled = signal<boolean>(true);
  readonly cashUsdInstructions = signal<string>('Pago contra entrega en efectivo (billetes USD en buen estado).');

  readonly zelleEnabled = signal<boolean>(false);
  readonly zelleEmail = signal<string>('');
  readonly zelleHolderName = signal<string>('');

  readonly binanceEnabled = signal<boolean>(false);
  readonly binancePayId = signal<string>('');
  readonly binanceEmail = signal<string>('');

  readonly paypalEnabled = signal<boolean>(false);
  readonly paypalClientId = signal<string>('');
  readonly paypalSecretKey = signal<string>('');

  // 5. Crédito / Fiado Comunitario (Plan Crecimiento y Consolidado)
  readonly creditEnabled = signal<boolean>(false);
  readonly creditAllowPos = signal<boolean>(true);
  readonly creditAllowOnline = signal<boolean>(false);
  readonly creditOnlineMode = signal<'trusted_only' | 'open_request'>('trusted_only');
  readonly creditDefaultInitialPercent = signal<number>(30);
  readonly creditMaxInstallments = signal<number>(4);
  readonly creditAutoBlockHighRisk = signal<boolean>(true);

  readonly allowsCredit = computed<boolean>(() => {
    const f = (this.planInfo().features as any)?.customer_credit;
    return f ? !!f.enabled : this.planInfo().level >= 2;
  });

  // 6. Comunicaciones (Gobernanza de doble compuerta: Plan SaaS + Interruptores del Comerciante)
  readonly publicQaEnabled = signal<boolean>(true);
  readonly privateMessagingEnabled = signal<boolean>(false);
  readonly aiAssistantEnabled = signal<boolean>(false);

  readonly allowsPublicQaByPlan = computed<boolean>(() => {
    const f = this.planInfo().features?.communications;
    return f?.public_qa !== undefined ? Boolean(f.public_qa) : true;
  });

  readonly allowsPrivateMessagingByPlan = computed<boolean>(() => {
    const f = this.planInfo().features?.communications;
    return f?.private_messaging !== undefined ? Boolean(f.private_messaging) : this.planInfo().level >= 2;
  });

  readonly allowsQuickRepliesByPlan = computed<boolean>(() => {
    const f = this.planInfo().features?.communications;
    return f?.quick_replies !== undefined ? Boolean(f.quick_replies) : this.planInfo().level >= 2;
  });

  readonly allowsAiAssistantByPlan = computed<boolean>(() => {
    const f = this.planInfo().features?.communications;
    return f?.ai_assistant !== undefined ? Boolean(f.ai_assistant) : this.planInfo().level >= 3;
  });

  readonly allowsZelle = computed<boolean>(() => {
    const f = this.planInfo().features?.store_payment_methods;
    return f ? !!f.zelle : this.planInfo().level >= 1;
  });

  readonly allowsBinance = computed<boolean>(() => {
    const f = this.planInfo().features?.store_payment_methods;
    return f ? !!f.binance : this.planInfo().level >= 3;
  });

  readonly allowsPaypal = computed<boolean>(() => {
    const f = this.planInfo().features?.store_payment_methods;
    return f ? !!f.paypal : this.planInfo().level >= 3;
  });

  readonly hasAssistedPagoMovil = computed<boolean>(() => {
    const f = this.planInfo().features?.store_payment_methods;
    return f ? !!f.pago_movil_assisted : this.planInfo().level >= 2;
  });

  readonly maxCollaborators = computed<number>(() => {
    const fromFeatures = this.planInfo().features?.team?.max_collaborators;
    if (typeof fromFeatures === "number" && fromFeatures > 0) return fromFeatures;
    const lvl = this.planInfo().level ?? 1;
    if (lvl === 0) return 1;
    if (lvl === 1) return 2;
    if (lvl === 2) return 5;
    return 10;
  });

  readonly activeTeamCount = computed<number>(() => {
    return this.teamService.teamMembersSignal().filter((m) => m.is_active !== false && m.role !== 'owner').length;
  });

  readonly isTeamLimitReached = computed<boolean>(() => {
    return this.activeTeamCount() >= this.maxCollaborators();
  });

  // 5. Gestión de Equipo y Roles de la Tienda (owner, manager, staff)
  readonly newMemberName = signal<string>('');
  readonly newMemberEmail = signal<string>('');
  readonly newMemberPassword = signal<string>('');
  readonly newMemberRole = signal<TenantTeamRole>('staff');
  readonly isSubmittingMember = signal<boolean>(false);

  readonly isCurrentUserOwner = computed<boolean>(() => {
    const svc = this.authService as any;
    if (typeof svc.getRole === 'function') {
      return svc.getRole() === 'owner';
    }
    if (typeof svc.currentRole === 'function') {
      return svc.currentRole() === 'owner';
    }
    return true;
  });

  readonly isNewMemberFormValid = computed<boolean>(() => {
    const hasName = this.newMemberName().trim().length >= 2;
    const hasEmail = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(this.newMemberEmail().trim());
    const hasPassword = this.newMemberPassword().trim().length >= 8;
    const validRole = ['owner', 'manager', 'staff'].includes(this.newMemberRole());
    return hasName && hasEmail && hasPassword && validRole;
  });

  // Computed: Validación reactiva del formulario antes de guardar
  readonly isFormValid = computed<boolean>(() => {
    const hasName = this.name().trim().length >= 2;
    const hasEmail = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(this.contactEmail().trim());
    const hasPhone = this.whatsappPhone().trim().length >= 7;
    const validHex = /^#[0-9A-Fa-f]{6}$/.test(this.primaryColor().trim());
    const taxNum = Number(this.taxRate());
    const validTax = !isNaN(taxNum) && taxNum >= 0 && taxNum <= 100;

    if (this.pagoMovilEnabled()) {
      const hasPmBank = this.pagoMovilBankCode().trim().length > 0;
      const hasPmPhone = this.pagoMovilPhone().trim().length >= 7;
      const hasPmId = this.pagoMovilIdNumber().trim().length >= 5;
      if (!hasPmBank || !hasPmPhone || !hasPmId) {
        return false;
      }
    }

    return hasName && hasEmail && hasPhone && validHex && validTax;
  });

  ngOnInit(): void {
    this.loadSettings();
    this.loadTeamMembers();
  }


  setSettingsTab(tab: 'branding' | 'finance' | 'gateways' | 'communications' | 'team'): void {
    this.activeSettingsTab.set(tab);
  }

  onMediaFileSelected(event: Event, type: 'logo' | 'banner'): void {
    const input = event.target as HTMLInputElement;
    const file = input?.files?.[0];
    if (!file) {
      return;
    }

    if (file.size > 4 * 1024 * 1024) {
      this.notifyWarning('El archivo excede el límite permitido de 4 MB.');
      input.value = '';
      return;
    }

    if (type === 'logo') {
      this.isUploadingLogo.set(true);
    } else {
      this.isUploadingBanner.set(true);
    }

    this.settingsService.uploadBrandingMedia(type, file).subscribe({
      next: (res) => {
        if (type === 'logo') {
          this.isUploadingLogo.set(false);
          if (res?.data?.url) {
            this.logoUrl.set(res.data.url);
          }
        } else {
          this.isUploadingBanner.set(false);
          if (res?.data?.url) {
            this.bannerUrl.set(res.data.url);
          }
        }
        input.value = '';
        this.notifySuccess(
          res?.message || (type === 'logo' ? 'Logotipo actualizado.' : 'Banner actualizado.')
        );
      },
      error: (err) => {
        if (type === 'logo') {
          this.isUploadingLogo.set(false);
        } else {
          this.isUploadingBanner.set(false);
        }
        input.value = '';
        this.notifyError(err?.error?.message || 'No fue posible subir la imagen.');
      },
    });
  }
  loadSettings(): void {
    this.isLoading.set(true);
    this.settingsService.getAdminSettings().subscribe({
      next: (res) => {
        if (res?.data) {
          this.hydrateSignals(res.data);
        }
        this.isLoading.set(false);
      },
      error: (err) => {
        this.isLoading.set(false);
        const msg = err?.error?.message || 'No fue posible recuperar la configuración de la tienda.';
        this.notifyError(msg);
      },
    });
  }

  loadTeamMembers(): void {
    this.teamService.loadTeamMembers().subscribe({
      error: () => {
        // Manejado silenciosamente si el perfil no tiene permisos de lectura
      },
    });
  }

  onAddTeamMember(): void {
    if (!this.isNewMemberFormValid()) {
      this.notifyWarning(
        'Completa nombre, correo válido, contraseña (mín. 8 caracteres) y rol asignado.'
      );
      return;
    }

    this.isSubmittingMember.set(true);
    this.teamService
      .createTeamMember({
        name: this.newMemberName().trim(),
        email: this.newMemberEmail().trim().toLowerCase(),
        password: this.newMemberPassword(),
        role: this.newMemberRole(),
      })
      .subscribe({
        next: (res) => {
          this.isSubmittingMember.set(false);
          this.newMemberName.set('');
          this.newMemberEmail.set('');
          this.newMemberPassword.set('');
          this.newMemberRole.set('staff');
          this.notifySuccess(
            res?.message || 'Colaborador incorporado al equipo de la tienda.'
          );
        },
        error: (err) => {
          this.isSubmittingMember.set(false);
          const msg =
            err?.error?.message ||
            err?.error?.errors?.email?.[0] ||
            'No fue posible registrar el colaborador en la tienda.';
          this.notifyError(msg);
        },
      });
  }

  onChangeMemberRole(member: TenantTeamMemberDTO, newRole: TenantTeamRole): void {
    if (member.role === newRole) {
      return;
    }

    this.teamService
      .updateTeamMember(member.id, {
        name: member.name,
        email: member.email,
        role: newRole,
      })
      .subscribe({
        next: (res) => {
          this.notifySuccess(
            res?.message || `Rol de ${member.name} actualizado a ${newRole.toUpperCase()}.`
          );
        },
        error: (err) => {
          this.loadTeamMembers();
          const msg =
            err?.error?.message || 'No se pudo actualizar el rol del colaborador.';
          this.notifyError(msg);
        },
      });
  }

  onToggleMemberStatus(member: TenantTeamMemberDTO): void {
    const actionLabel = member.is_active ? 'desactivar temporalmente' : 'reactivar';
    Swal.fire({
      icon: 'question',
      title: member.is_active ? '¿Desactivar usuario temporalmente?' : '¿Reactivar usuario?',
      text: `Se procederá a ${actionLabel} la cuenta de ${member.name} (${member.email}).`,
      showCancelButton: true,
      confirmButtonColor: member.is_active ? '#F59E0B' : '#10B981',
      cancelButtonColor: '#6B7280',
      confirmButtonText: member.is_active ? 'Sí, desactivar' : 'Sí, activar',
      cancelButtonText: 'Cancelar',
    }).then((result) => {
      if (!result.isConfirmed) {
        return;
      }

      this.teamService.toggleMemberStatus(member.id).subscribe({
        next: (res) => {
          this.notifySuccess(
            res?.message || 'Estado del colaborador actualizado correctamente.'
          );
        },
        error: (err) => {
          const msg =
            err?.error?.message || 'No fue posible cambiar el estado del colaborador.';
          this.notifyError(msg);
        },
      });
    });
  }
  onRemoveTeamMember(member: TenantTeamMemberDTO): void {
    Swal.fire({
      icon: 'warning',
      title: '¿Revocar acceso del colaborador?',
      text: `Se revocará el acceso administrativo de ${member.name} (${member.email}) a esta tienda.`,
      showCancelButton: true,
      confirmButtonColor: '#EF4444',
      cancelButtonColor: '#6B7280',
      confirmButtonText: 'Sí, revocar acceso',
      cancelButtonText: 'Cancelar',
    }).then((result) => {
      if (!result.isConfirmed) {
        return;
      }

      this.teamService.removeTeamMember(member.id).subscribe({
        next: (res) => {
          this.notifySuccess(
            res?.message || 'Acceso del colaborador revocado correctamente.'
          );
        },
        error: (err) => {
          const msg =
            err?.error?.message || 'No fue posible revocar el acceso del colaborador.';
          this.notifyError(msg);
        },
      });
    });
  }

  private hydrateSignals(data: TenantAdminSettingsDTO): void {
    this.name.set(data.name || '');
    this.taxId.set(data.tax_id || '');
    this.communityName.set(data.community_name || '');
    this.tenantSlug.set(data.slug || '');

    if (data.plan) {
      this.planInfo.set(data.plan);
    }

    this.contactEmail.set(data.contact?.email || '');
    this.whatsappPhone.set(data.contact?.whatsapp_phone || '');
    this.address.set(data.contact?.address || '');

    this.primaryColor.set(data.branding?.primary_color || '#0F172A');
    this.secondaryColor.set(data.branding?.secondary_color || '#3B82F6');
    this.logoUrl.set(data.branding?.logo_url || '');
    this.bannerUrl.set(data.branding?.banner_url || '');
    this.bannerTitle.set(data.branding?.banner_title || '');
    this.bannerSubtitle.set(data.branding?.banner_subtitle || '');

    this.currency.set(data.financial?.currency || 'USD');
    this.taxRate.set(data.financial?.tax_rate ?? '16.00');
    this.pricesIncludeTax.set(data.financial?.prices_include_tax ?? true);

    if (data.financial?.exchange_rate) {
      this.bcvRateVes.set(data.financial.exchange_rate.rate_ves || '914.0218');
      this.bcvOperationDate.set(data.financial.exchange_rate.operation_date || '');
      this.bcvValueDate.set(data.financial.exchange_rate.value_date || '');
      this.bcvSource.set(data.financial.exchange_rate.source || 'BCV_OFFICIAL');
    }

    const pm = data.payment_methods?.pago_movil;
    if (pm) {
      this.pagoMovilEnabled.set(pm.enabled ?? true);
      this.pagoMovilBankCode.set(pm.bank_code || '0102');
      this.pagoMovilPhone.set(pm.phone_number || '');
      this.pagoMovilIdNumber.set(pm.id_number || '');
    }

    const cash = data.payment_methods?.cash_usd;
    if (cash) {
      this.cashUsdEnabled.set(cash.enabled ?? true);
      this.cashUsdInstructions.set(cash.instructions || 'Pago contra entrega en efectivo (billetes USD en buen estado).');
    }

    const zelle = data.payment_methods?.zelle;
    if (zelle) {
      this.zelleEnabled.set(this.allowsZelle() ? !!zelle.enabled : false);
      this.zelleEmail.set(zelle.email || '');
      this.zelleHolderName.set(zelle.holder_name || '');
    }

    const binance = data.payment_methods?.binance;
    if (binance) {
      this.binanceEnabled.set(this.allowsBinance() ? !!binance.enabled : false);
      this.binancePayId.set(binance.pay_id || '');
      this.binanceEmail.set(binance.email || '');
    }

    const cr = (data as any).credit;
    if (cr) {
      this.creditEnabled.set(this.allowsCredit() ? !!cr.enabled : false);
      this.creditAllowPos.set(this.allowsCredit() ? (cr.allow_pos ?? true) : false);
      this.creditAllowOnline.set(this.allowsCredit() ? !!cr.allow_online : false);
      this.creditOnlineMode.set(cr.online_mode === 'open_request' ? 'open_request' : 'trusted_only');
      this.creditDefaultInitialPercent.set(Number(cr.default_initial_percent ?? 30));
      this.creditMaxInstallments.set(Number(cr.max_installments ?? 4));
      this.creditAutoBlockHighRisk.set(cr.auto_block_high_risk ?? true);
    }

    const gw = data.payment_methods?.gateways;
    if (gw) {
      this.stripeEnabled.set(this.allowsPaymentGateways() ? !!gw.stripe?.enabled : false);
      this.stripePublicKey.set(gw.stripe?.public_key || '');
      this.stripeSecretKey.set(gw.stripe?.secret_key || '');

      this.mercadopagoEnabled.set(this.allowsPaymentGateways() ? !!gw.mercadopago?.enabled : false);
      this.mercadopagoPublicKey.set(gw.mercadopago?.public_key || '');
      this.mercadopagoAccessToken.set(gw.mercadopago?.access_token || '');

      this.paypalEnabled.set(this.allowsPaymentGateways() ? !!gw.paypal?.enabled : false);
      this.paypalClientId.set(gw.paypal?.client_id || '');
      this.paypalSecretKey.set(gw.paypal?.secret_key || '');
    }

    const comm = data.communications;
    if (comm) {
      this.publicQaEnabled.set(this.allowsPublicQaByPlan() ? Boolean(comm.public_qa_enabled) : false);
      this.privateMessagingEnabled.set(
        this.allowsPrivateMessagingByPlan() ? Boolean(comm.private_messaging_enabled) : false
      );
      this.aiAssistantEnabled.set(
        this.allowsAiAssistantByPlan() ? Boolean(comm.ai_assistant_enabled) : false
      );
    } else {
      this.publicQaEnabled.set(this.allowsPublicQaByPlan());
      this.privateMessagingEnabled.set(this.allowsPrivateMessagingByPlan());
      this.aiAssistantEnabled.set(this.allowsAiAssistantByPlan());
    }
  }

  onSaveSettings(): void {
    if (!this.isFormValid()) {
      this.notifyWarning(
        'Verifica los campos obligatorios (Nombre, Correo, WhatsApp, Color Hex y datos de Pago Móvil).'
      );
      return;
    }

    const selectedBank = this.bankOptions.find((b) => b.code === this.pagoMovilBankCode());
    const bankNameClean = selectedBank
      ? selectedBank.name.split('—')[1]?.trim() || selectedBank.name
      : 'Banco Nacional';

    const allowsGw = this.allowsPaymentGateways();

    const payload: UpdateTenantSettingsPayload = {
      name: this.name().trim(),
      tax_id: this.taxId().trim() !== '' ? this.taxId().trim().toUpperCase() : null,
      contact: {
        email: this.contactEmail().trim(),
        whatsapp_phone: this.whatsappPhone().trim(),
        address: this.address().trim(),
      },
      branding: {
        primary_color: this.primaryColor().trim().toUpperCase(),
        secondary_color: this.secondaryColor().trim().toUpperCase(),
        logo_url: this.logoUrl().trim() !== '' ? this.logoUrl().trim() : null,
      },
      financial: {
        currency: 'USD',
        tax_rate: Number(this.taxRate()),
        prices_include_tax: this.pricesIncludeTax(),
      },
      payment_methods: {
        pago_movil: {
          enabled: this.pagoMovilEnabled(),
          bank_code: this.pagoMovilBankCode(),
          bank_name: bankNameClean,
          phone_number: this.pagoMovilPhone().trim(),
          id_number: this.pagoMovilIdNumber().trim().toUpperCase(),
        },
        cash_usd: {
          enabled: this.cashUsdEnabled(),
          instructions: this.cashUsdInstructions().trim(),
        },
        zelle: {
          enabled: this.allowsZelle() ? this.zelleEnabled() : false,
          email: this.allowsZelle() ? this.zelleEmail().trim().toLowerCase() : '',
          holder_name: this.allowsZelle() ? this.zelleHolderName().trim() : '',
        },
        binance: {
          enabled: this.allowsBinance() ? this.binanceEnabled() : false,
          pay_id: this.allowsBinance() ? this.binancePayId().trim() : '',
          email: this.allowsBinance() ? this.binanceEmail().trim().toLowerCase() : '',
        },
        gateways: {
          stripe: {
            enabled: allowsGw ? this.stripeEnabled() : false,
            public_key: allowsGw ? this.stripePublicKey().trim() : '',
            secret_key: allowsGw ? this.stripeSecretKey().trim() : '',
          },
          mercadopago: {
            enabled: allowsGw ? this.mercadopagoEnabled() : false,
            public_key: allowsGw ? this.mercadopagoPublicKey().trim() : '',
            access_token: allowsGw ? this.mercadopagoAccessToken().trim() : '',
          },
          paypal: {
            enabled: allowsGw ? this.paypalEnabled() : false,
            client_id: allowsGw ? this.paypalClientId().trim() : '',
            secret_key: allowsGw ? this.paypalSecretKey().trim() : '',
          },
        },
      },
      credit: {
        enabled: this.allowsCredit() ? this.creditEnabled() : false,
        allow_pos: this.allowsCredit() ? this.creditAllowPos() : false,
        allow_online: this.allowsCredit() ? this.creditAllowOnline() : false,
        online_mode: this.creditOnlineMode(),
        default_initial_percent: Number(this.creditDefaultInitialPercent()) || 0,
        max_installments: Math.max(1, Math.min(12, Number(this.creditMaxInstallments()) || 4)),
        auto_block_high_risk: this.creditAutoBlockHighRisk(),
      },
    };

    this.isSaving.set(true);
    payload.communications = {
      public_qa_enabled: this.allowsPublicQaByPlan() ? this.publicQaEnabled() : false,
      private_messaging_enabled: this.allowsPrivateMessagingByPlan() ? this.privateMessagingEnabled() : false,
      ai_assistant_enabled: this.allowsAiAssistantByPlan() ? this.aiAssistantEnabled() : false,
    };

    this.settingsService.updateAdminSettings(payload).subscribe({
      next: (res) => {
        this.isSaving.set(false);
        if (res?.data) {
          this.hydrateSignals(res.data);
        }
        this.notifySuccess(
          res?.message || 'Configuración guardada, auditada en WORM y sincronizada en Redis.'
        );
      },
      error: (err) => {
        this.isSaving.set(false);
        const msg =
          err?.error?.message || 'Error al actualizar la configuración administrativa de la tienda.';
        this.notifyError(msg);
      },
    });
  }

  private notifySuccess(message: string): void {
    const svc = this.notificationService as any;
    if (typeof svc.showSuccess === 'function') {
      svc.showSuccess(message);
    } else if (typeof svc.success === 'function') {
      svc.success('Operación Exitosa', message);
    }
  }

  private notifyWarning(message: string): void {
    const svc = this.notificationService as any;
    if (typeof svc.showWarning === 'function') {
      svc.showWarning(message);
    } else if (typeof svc.warning === 'function') {
      svc.warning('Atención', message);
    }
  }

  private notifyError(message: string): void {
    const svc = this.notificationService as any;
    if (typeof svc.showError === 'function') {
      svc.showError(message);
    } else if (typeof svc.error === 'function') {
      svc.error('Error', message);
    }
  }

  onToggleMemberPosPermission(member: TenantTeamMemberDTO, event: Event): void {
    const checked = (event.target as HTMLInputElement)?.checked ?? false;
    this.teamService.updateTeamMember(member.id, {
      name: member.name,
      email: member.email,
      role: member.role,
      can_operate_pos: checked,
    }).subscribe({
      next: () => {
        Swal.fire({
          toast: true,
          position: "top-end",
          icon: "success",
          title: checked ? "Permiso de Caja POS activado" : "Permiso de Caja POS revocado",
          showConfirmButton: false,
          timer: 1800,
        });
      },
      error: (err) => {
        Swal.fire({
          icon: "error",
          title: "No se pudo actualizar el permiso",
          text: err?.error?.message || "Intenta nuevamente.",
        });
        this.teamService.loadTeamMembers().subscribe();
      },
    });
  }
}
