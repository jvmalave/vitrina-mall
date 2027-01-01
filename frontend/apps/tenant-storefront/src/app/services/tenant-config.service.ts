import { Injectable, inject, signal, PLATFORM_ID } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { isPlatformBrowser } from '@angular/common';
import { tap } from 'rxjs/operators';
import { Observable } from 'rxjs';
import { ExchangeRateData, MerchantPagoMovilInfo, MerchantCashUsdInfo, MerchantZelleInfo, MerchantBinanceInfo } from '../models/checkout.model';

export interface TenantBranding {
  primary_color: string;
  secondary_color: string;
  logo_url: string | null;
  banner_url?: string | null;
  banner_title?: string;
  banner_subtitle?: string;
}

export interface TenantSettingsData {
  tenant_uuid: string;
  name: string;
  slug: string;
  tax_id?: string;
  community_name: string;
  community_slug: string;
  branding: TenantBranding;
  financial?: {
    currency: string;
    tax_rate: string;
    prices_include_tax?: boolean;
    exchange_rate?: ExchangeRateData;
  };
  payment_methods?: {
    tier: 'pro' | 'single';
    pago_movil: MerchantPagoMovilInfo;
    cash_usd?: MerchantCashUsdInfo;
    zelle?: MerchantZelleInfo;
    binance?: MerchantBinanceInfo;
    gateways?: {
      stripe?: { enabled: boolean };
      mercadopago?: { enabled: boolean };
      paypal?: { enabled: boolean };
    };
  };
  communications?: {
    public_qa?: boolean;
    public_qa_enabled?: boolean;
    private_messaging?: boolean;
    private_messaging_enabled?: boolean;
    min_answers_for_sla_badge?: number;
  };
}

export interface TenantSettingsResponse {
  success: boolean;
  data: TenantSettingsData;
}

@Injectable({
  providedIn: 'root',
})
export class TenantConfigService {
private readonly http = inject(HttpClient);
  private readonly platformId = inject(PLATFORM_ID);

  // Signals reactivos para la identidad soberana, tasa BCV y datos bancarios del inquilino
  readonly storeName = signal<string>('Tienda Comunitaria');
  readonly communityName = signal<string>('Comunidad');
  readonly taxId = signal<string>('J-00000000-0');
  readonly logoUrl = signal<string | null>(null);
  readonly bannerUrl = signal<string | null>(null);
  readonly bannerTitle = signal<string>('');
  readonly bannerSubtitle = signal<string>('');
  readonly secondaryColor = signal<string>('#3B82F6');
  readonly primaryColor = signal<string>('#111827');
  readonly isLoaded = signal<boolean>(false);

  // Tasa Oficial BCV vigente (SSOT Central)
  readonly pricesIncludeTax = signal<boolean>(true);
  readonly exchangeRateVes = signal<string>('914.0218');
  readonly exchangeRateValueDate = signal<string>('');

  // Datos bancarios receptores del comercio para Pago Móvil
  readonly merchantPagoMovil = signal<MerchantPagoMovilInfo>({
    enabled: true,
    bank_code: '0102',
    bank_name: 'Banco de Venezuela',
    phone_number: '04122722086',
    id_number: 'V-15618001-6',
  });
  readonly merchantCashUsd = signal<MerchantCashUsdInfo | null>(null);
  readonly merchantZelle = signal<MerchantZelleInfo | null>(null);
  readonly merchantBinance = signal<MerchantBinanceInfo | null>(null);

  // Gobernanza de comunicaciones gobernada por plan SaaS + interruptores del comerciante
  readonly publicQaEnabled = signal<boolean>(true);
  readonly privateMessagingEnabled = signal<boolean>(false);

  loadTenantSettings(): Observable<TenantSettingsResponse> {
    return this.http.get<TenantSettingsResponse>('/api/v1/tenant/settings').pipe(
      tap((res) => {
        if (res.success && res.data) {
          const data = res.data;
          this.storeName.set(data.name);
          this.communityName.set(data.community_name);
          if (data.tax_id) {
            this.taxId.set(data.tax_id);
          }
          this.logoUrl.set(data.branding?.logo_url ?? null);
          this.bannerUrl.set(data.branding?.banner_url ?? null);
          this.bannerTitle.set(data.branding?.banner_title || '');
          this.bannerSubtitle.set(data.branding?.banner_subtitle || '');
          if (data.branding?.secondary_color) {
            this.secondaryColor.set(data.branding.secondary_color);
          }

          if (data.financial?.prices_include_tax !== undefined) {
            this.pricesIncludeTax.set(Boolean(data.financial.prices_include_tax));
          }

          if (data.financial?.exchange_rate?.rate_ves) {
            this.exchangeRateVes.set(data.financial.exchange_rate.rate_ves);
            this.exchangeRateValueDate.set(data.financial.exchange_rate.value_date || '');
          }

          if (data.payment_methods?.pago_movil) {
            this.merchantPagoMovil.set(data.payment_methods.pago_movil);
          }
          if (data.payment_methods?.cash_usd) {
            this.merchantCashUsd.set(data.payment_methods.cash_usd);
          }
          if (data.payment_methods?.zelle) {
            this.merchantZelle.set(data.payment_methods.zelle);
          }
          if (data.payment_methods?.binance) {
            this.merchantBinance.set(data.payment_methods.binance);
          }

          if (data.communications) {
            this.publicQaEnabled.set(
              Boolean(data.communications.public_qa ?? data.communications.public_qa_enabled ?? true)
            );
            this.privateMessagingEnabled.set(
              Boolean(
                data.communications.private_messaging ??
                  data.communications.private_messaging_enabled ??
                  false
              )
            );
          }

          const primary = data.branding?.primary_color || '#111827';
          this.primaryColor.set(primary);
          this.isLoaded.set(true);

          if (isPlatformBrowser(this.platformId)) {
            this.applyTenantTheme(primary);
            this.applyTenantFavicon(data.branding?.logo_url ?? null);
          }
        }
      })
    );
  }

  private applyTenantTheme(primaryColor: string): void {
    document.documentElement.style.setProperty('--tenant-primary', primaryColor);
  }

  private applyTenantFavicon(logoUrl: string | null): void {
    if (!logoUrl) return;
    const iconLink = document.querySelector<HTMLLinkElement>('link[rel="icon"]');
    if (iconLink) {
      iconLink.href = logoUrl;
      iconLink.removeAttribute('type');
    }
    const appleLink = document.querySelector<HTMLLinkElement>('link[rel="apple-touch-icon"]');
    if (appleLink) {
      appleLink.href = logoUrl;
    }
  }
}
