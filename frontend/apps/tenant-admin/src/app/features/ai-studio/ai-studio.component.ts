import { Component, OnInit, computed, inject, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';
import {
  AiCreditsStatus,
  AiStudioClientService,
  BusinessAnalysisResult,
  ProductCreativeCopyResult,
} from '../../core/services/ai-studio-client.service';
import { ProductService } from '../../core/services/product.service';
import { CategoryAttributeService } from '../../core/services/category-attribute.service';
import { AuthClientService } from '../../core/services/auth-client.service';
import { TenantSettingsClientService } from '../../core/services/tenant-settings-client.service';
import { NotificationService } from '../../core/services/notification.service';

export interface CatalogProductOption {
  id: string;
  name: string;
  slug?: string;
  base_price?: number;
  category?: { id: number; name: string; slug?: string } | null;
}

export interface CatalogCategoryOption {
  id: number;
  name: string;
  slug?: string;
}

@Component({
  selector: 'app-ai-studio',
  standalone: true,
  imports: [CommonModule, FormsModule, RouterLink],
  templateUrl: './ai-studio.component.html',
})
export class AiStudioComponent implements OnInit {
  private readonly aiService = inject(AiStudioClientService);
  private readonly productService = inject(ProductService, { optional: true });
  private readonly categoryService = inject(CategoryAttributeService, { optional: true });
  private readonly authClient = inject(AuthClientService, { optional: true });
  private readonly settingsClient = inject(TenantSettingsClientService, { optional: true });
  private readonly notify = inject(NotificationService);

  readonly credits = signal<AiCreditsStatus | null>(null);
  readonly isAnalyzing = signal<boolean>(false);
  readonly isGeneratingCopy = signal<boolean>(false);

  // Catálogo existente para selección directa
  readonly storeProducts = signal<CatalogProductOption[]>([]);
  readonly storeCategories = signal<CatalogCategoryOption[]>([]);

  // Copiloto Analítico de Negocio
  question = '';
  readonly analysisResult = signal<BusinessAnalysisResult | null>(null);
  readonly snapshotSummary = signal<{
    sales_last_30d_usd: number;
    orders_last_30d_count: number;
    low_stock_count: number;
    accounts_payable_usd: number;
  } | null>(null);

  readonly quickQuestions: string[] = [
    '¿Qué productos me dejan mayor margen de ganancia este mes?',
    '¿Qué mercancía debo reponer esta semana según mi inventario crítico?',
    '¿Cómo puedo impulsar los productos que tienen baja rotación?',
  ];

  // Estudio Creativo de Marketing: Objetivo + Acción + Duración/Descuento + Imagen
  readonly targetMode = signal<'product' | 'category' | 'custom'>('product');
  readonly selectedProductId = signal<string>('');
  readonly selectedCategoryId = signal<number | null>(null);
  readonly actionType = signal<'flash_sale' | 'catalog_description' | 'new_arrival' | 'clearance'>('flash_sale');
  readonly discountPct = signal<number>(20);
  readonly flashDurationPreset = signal<string>('24 horas');
  customFlashDuration = '';

  readonly flashDurationPresets: string[] = [
    '1 hora',
    '6 horas',
    '24 horas',
    '48 horas',
    '3 días',
    'Fin de semana',
    'Personalizado...',
  ];

  customProductName = '';
  customCategoryName = '';
  customPrice = 0;

  // Imagen opcional para análisis multimodal con Gemini
  readonly referenceImagePreview = signal<string | null>(null);
  private referenceImageBase64: string | undefined;
  private referenceImageMime: string | undefined;

  readonly creativeResult = signal<ProductCreativeCopyResult | null>(null);

  readonly selectedProductObj = computed<CatalogProductOption | null>(() => {
    const id = this.selectedProductId();
    return this.storeProducts().find((p) => String(p.id) === String(id)) || null;
  });

  readonly selectedCategoryObj = computed<CatalogCategoryOption | null>(() => {
    const id = this.selectedCategoryId();
    return this.storeCategories().find((c) => Number(c.id) === Number(id)) || null;
  });

  readonly supportsDiscount = computed<boolean>(() => {
    const act = this.actionType();
    return act === 'flash_sale' || act === 'clearance';
  });

  readonly resolvedPromoPrice = computed<number | null>(() => {
    const prod = this.selectedProductObj();
    const base = this.targetMode() === 'product' ? Number(prod?.base_price || 0) : Number(this.customPrice || 0);
    if (base <= 0) return null;
    if (this.supportsDiscount() && Number(this.discountPct()) > 0) {
      return Number((base * (1 - Number(this.discountPct()) / 100)).toFixed(2));
    }
    return base;
  });

  ngOnInit(): void {
    this.loadCredits();
    this.loadCatalogOptions();
  }

  getStoreDisplayName(): string {
    const tenantName = (this.authClient as any)?.currentTenant?.()?.name
      || (this.settingsClient as any)?.settings?.()?.store_name
      || (typeof document !== 'undefined' ? document.title.split('—')[0]?.trim() : '');
    return tenantName || 'Nuestra Tienda';
  }

  onActionTypeChange(nextAction: 'flash_sale' | 'catalog_description' | 'new_arrival' | 'clearance'): void {
    this.actionType.set(nextAction);
    if (nextAction === 'flash_sale' && Number(this.discountPct()) <= 0) {
      this.discountPct.set(20);
    } else if (nextAction === 'clearance') {
      this.discountPct.set(0);
    }
  }

  private resolveEffectiveFlashDuration(): string | undefined {
    if (this.actionType() !== 'flash_sale') return undefined;
    const preset = this.flashDurationPreset();
    if (preset === 'Personalizado...') {
      const custom = this.customFlashDuration.trim();
      return custom !== '' ? custom : 'tiempo limitado';
    }
    return preset;
  }

  loadCredits(): void {
    this.aiService.getCreditsStatus().subscribe({
      next: (res) => this.credits.set(res.data),
    });
  }

  loadCatalogOptions(): void {
    this.productService?.getProducts?.(1)?.subscribe({
      next: (res: any) => {
        const items = res?.data?.data || res?.data || [];
        if (Array.isArray(items)) {
          this.storeProducts.set(items);
          if (items.length > 0 && !this.selectedProductId()) {
            this.selectedProductId.set(String(items[0].id));
          }
        }
      },
    });

    this.categoryService?.loadCategories?.()?.subscribe({
      next: (res: any) => {
        const cats = res?.data || [];
        if (Array.isArray(cats)) {
          this.storeCategories.set(cats);
          if (cats.length > 0 && this.selectedCategoryId() === null) {
            this.selectedCategoryId.set(Number(cats[0].id));
          }
        }
      },
    });
  }

  onReferenceImageSelected(event: Event): void {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    if (!file) return;

    if (file.size > 3 * 1024 * 1024) {
      this.notify.warning('Imagen muy pesada', 'Selecciona una fotografía menor a 3 MB.');
      return;
    }

    const reader = new FileReader();
    reader.onload = () => {
      const dataUrl = String(reader.result || '');
      this.referenceImagePreview.set(dataUrl);
      const match = dataUrl.match(/^data:(image\/[a-zA-Z0-9+.-]+);base64,(.+)$/);
      if (match) {
        this.referenceImageMime = match[1];
        this.referenceImageBase64 = match[2];
      }
    };
    reader.readAsDataURL(file);
  }

  clearReferenceImage(): void {
    this.referenceImagePreview.set(null);
    this.referenceImageBase64 = undefined;
    this.referenceImageMime = undefined;
  }

  private slugifyText(value: string): string {
    return value
      .toLowerCase()
      .normalize('NFD')
      .replace(/[\u0300-\u036f]/g, '')
      .replace(/[^a-z0-9]+/g, '-')
      .replace(/^-+|-+$/g, '');
  }

  private buildCleanStorefrontLinks(targetName: string, explicitSlug?: string, isCategory = false): { storeUrl: string; productUrl: string } {
    if (typeof window === 'undefined') {
      return { storeUrl: '', productUrl: '' };
    }
    const protocol = window.location.protocol;
    const host = window.location.host.replace(/^admin\./, '');
    const storeUrl = `${protocol}//${host}`;
    const cleanSlug = explicitSlug || this.slugifyText(targetName);

    if (!cleanSlug) {
      return { storeUrl, productUrl: storeUrl };
    }

    const productUrl = isCategory
      ? `${storeUrl}/?category=${cleanSlug}`
      : `${storeUrl}/p/${cleanSlug}`;

    return { storeUrl, productUrl };
  }

  askQuickQuestion(q: string): void {
    this.question = q;
    this.runBusinessAnalysis();
  }

  runBusinessAnalysis(): void {
    const cleanQ = this.question.trim();
    if (cleanQ.length < 4) {
      this.notify.warning('Consulta muy corta', 'Escribe una pregunta sobre tus ventas, inventario o márgenes.');
      return;
    }

    this.isAnalyzing.set(true);
    this.aiService.analyzeBusiness(cleanQ).subscribe({
      next: (res) => {
        this.isAnalyzing.set(false);
        this.credits.set(res.data.credits);
        this.analysisResult.set(res.data.analysis);
        this.snapshotSummary.set(res.data.snapshot_summary);
        this.notify.toast('Análisis de negocio completado (1 Crédito IA)', 'success');
      },
      error: (err) => {
        this.isAnalyzing.set(false);
        this.notify.error('Vitrina AI Studio', err?.error?.message || 'No se pudo completar el análisis.');
      },
    });
  }

  generateCampaignCopy(): void {
    const mode = this.targetMode();
    let targetName = '';
    let categoryName = '';
    let priceValue: number | undefined;
    let links = { storeUrl: '', productUrl: '' };

    if (mode === 'product') {
      const prod = this.selectedProductObj();
      if (!prod) {
        this.notify.warning('Producto requerido', 'Selecciona un producto de tu catálogo o cambia a modo manual.');
        return;
      }
      targetName = prod.name;
      categoryName = prod.category?.name || '';
      priceValue = Number(prod.base_price) || undefined;
      links = this.buildCleanStorefrontLinks(prod.name, prod.slug, false);
    } else if (mode === 'category') {
      const cat = this.selectedCategoryObj();
      if (!cat) {
        this.notify.warning('Categoría requerida', 'Selecciona una categoría de tu tienda.');
        return;
      }
      targetName = `Colección ${cat.name}`;
      categoryName = cat.name;
      links = this.buildCleanStorefrontLinks(cat.name, cat.slug, true);
    } else {
      targetName = this.customProductName.trim();
      if (targetName.length < 2) {
        this.notify.warning('Nombre requerido', 'Indica el nombre del producto o campaña.');
        return;
      }
      categoryName = this.customCategoryName.trim();
      priceValue = Number(this.customPrice) || undefined;
      links = this.buildCleanStorefrontLinks(targetName, undefined, false);
    }

    const discountVal = this.supportsDiscount() && Number(this.discountPct()) > 0
      ? Number(this.discountPct())
      : undefined;

    this.isGeneratingCopy.set(true);
    this.aiService
      .generateProductCopy({
        name: targetName,
        category_name: categoryName || undefined,
        price: priceValue,
        action_type: this.actionType(),
        discount_pct: discountVal,
        flash_duration: this.resolveEffectiveFlashDuration(),
        store_name: this.getStoreDisplayName(),
        image_base64: this.referenceImageBase64,
        image_mime: this.referenceImageMime,
        store_url: links.storeUrl,
        product_url: links.productUrl,
      })
      .subscribe({
        next: (res) => {
          this.isGeneratingCopy.set(false);
          this.credits.set(res.data.credits);
          this.creativeResult.set(res.data.creative);
          this.notify.toast('Campaña generada con enlace corto (1 Crédito IA)', 'success');
        },
        error: (err) => {
          this.isGeneratingCopy.set(false);
          this.notify.error('Vitrina AI Studio', err?.error?.message || 'No se pudo generar la campaña.');
        },
      });
  }

  copyToClipboard(text: string, label: string): void {
    if (typeof navigator !== 'undefined' && navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(() => {
        this.notify.toast(`${label} copiado al portapapeles`, 'success');
      }).catch(() => this.fallbackCopy(text, label));
      return;
    }
    this.fallbackCopy(text, label);
  }

  private fallbackCopy(text: string, label: string): void {
    if (typeof document === 'undefined') return;
    const textarea = document.createElement('textarea');
    textarea.value = text;
    textarea.style.position = 'fixed';
    textarea.style.opacity = '0';
    document.body.appendChild(textarea);
    textarea.focus();
    textarea.select();
    try {
      document.execCommand('copy');
      this.notify.toast(`${label} copiado al portapapeles`, 'success');
    } catch {
      this.notify.warning('Aviso', 'No se pudo copiar automáticamente al portapapeles.');
    }
    document.body.removeChild(textarea);
  }
}
