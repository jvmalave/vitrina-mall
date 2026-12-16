import { Component, OnDestroy, OnInit, computed, inject, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { RouterLink } from '@angular/router';
import { CatalogClientService } from '../../services/catalog-client.service';
import { TenantConfigService } from '../../services/tenant-config.service';
import { ProductAggregate } from '../../models/product-aggregate.model';

export interface CategoryBadgeItem {
  name: string;
  count: number;
}

@Component({
  selector: 'app-product-grid',
  standalone: true,
  imports: [CommonModule, RouterLink],
  templateUrl: './product-grid.component.html',
  styleUrls: ['./product-grid.component.scss']
})
export class ProductGridComponent implements OnInit, OnDestroy {
  private readonly catalogService = inject(CatalogClientService);
  private readonly tenantConfig = inject(TenantConfigService);

  readonly products = signal<ProductAggregate[]>([]);
  readonly selectedCategory = signal<string>('ALL');
  readonly isLoading = signal<boolean>(true);
  readonly nowTickMs = signal<number>(Date.now());
  private clockIntervalId: ReturnType<typeof setInterval> | null = null;

  readonly storeName = this.tenantConfig.storeName;
  readonly communityName = this.tenantConfig.communityName;
  readonly logoUrl = this.tenantConfig.logoUrl;
  readonly bannerUrl = this.tenantConfig.bannerUrl;
  readonly bannerTitle = this.tenantConfig.bannerTitle;
  readonly bannerSubtitle = this.tenantConfig.bannerSubtitle;
  readonly pricesIncludeTax = computed<boolean>(() => this.tenantConfig?.pricesIncludeTax() ?? true);
  readonly primaryColor = this.tenantConfig.primaryColor;
  readonly secondaryColor = this.tenantConfig.secondaryColor;

  readonly availableCategories = computed<CategoryBadgeItem[]>(() => {
    const map = new Map<string, number>();
    for (const p of this.products()) {
      const cat = (p.category_name || p.categoryName || 'Catálogo General').trim();
      map.set(cat, (map.get(cat) ?? 0) + 1);
    }
    return Array.from(map.entries()).map(([name, count]) => ({ name, count }));
  });

  readonly categoryFilteredProducts = computed<ProductAggregate[]>(() => {
    const activeCat = this.selectedCategory();
    if (activeCat === 'ALL') {
      return this.products();
    }
    return this.products().filter(
      (p) => (p.category_name || p.categoryName || 'Catálogo General').trim() === activeCat
    );
  });

  readonly flashProducts = computed<ProductAggregate[]>(() =>
    this.products().filter(
      (p) =>
        Boolean(p.has_flash_sale || p.hasFlashSale) ||
        (p.flash_coverage || p.flashCoverage) === 'FULL' ||
        (p.flash_coverage || p.flashCoverage) === 'PARTIAL'
    )
  );

  readonly regularProducts = computed<ProductAggregate[]>(() => {
    const activeCat = this.selectedCategory();
    return this.categoryFilteredProducts().filter((p) => {
      if (activeCat !== 'ALL') {
        return true;
      }
      return (
        !Boolean(p.has_flash_sale || p.hasFlashSale) &&
        (p.flash_coverage || p.flashCoverage) !== 'FULL' &&
        (p.flash_coverage || p.flashCoverage) !== 'PARTIAL'
      );
    });
  });

  ngOnInit(): void {
    this.loadCatalog();
    this.clockIntervalId = setInterval(() => {
      this.nowTickMs.set(Date.now());
    }, 1000);
  }

  ngOnDestroy(): void {
    if (this.clockIntervalId !== null) {
      clearInterval(this.clockIntervalId);
      this.clockIntervalId = null;
    }
  }

  selectCategory(categoryName: string): void {
    this.selectedCategory.set(categoryName);
  }

  loadCatalog(): void {
    this.isLoading.set(true);
    this.catalogService.getProducts().subscribe({
      next: (response) => {
        const list = Array.isArray(response.data) ? response.data : [];
        this.products.set(list);
        this.isLoading.set(false);
      },
      error: () => {
        this.products.set([]);
        this.isLoading.set(false);
      }
    });
  }

  getProductImage(product: ProductAggregate): string {
    if (product.images && product.images.length > 0) {
      const defaultImg = product.images.find(img => img.isDefault);
      return defaultImg ? defaultImg.url : product.images[0].url;
    }
    return 'assets/placeholder-product.webp';
  }

  getDiscountPercentage(product: ProductAggregate): number {
    const base = Number(product.flash_base_price ?? product.flashBasePrice ?? product.base_price_min ?? product.base_price ?? product.basePrice ?? 0);
    const flash = Number(product.min_flash_price ?? product.minFlashPrice ?? 0);
    if (base <= 0 || flash <= 0 || flash >= base) {
      return 0;
    }
    return Math.round(((base - flash) / base) * 100);
  }

  getRemainingCountdown(product: ProductAggregate): string | null {
    const endsAtIso = product.flash_ends_at ?? product.flashEndsAt ?? null;
    if (!endsAtIso) {
      return null;
    }

    const endMs = Date.parse(endsAtIso);
    if (Number.isNaN(endMs)) {
      return null;
    }

    const diffMs = endMs - this.nowTickMs();
    if (diffMs <= 0) {
      return 'Finalizada';
    }

    const totalSec = Math.floor(diffMs / 1000);
    const days = Math.floor(totalSec / 86400);
    const hours = Math.floor((totalSec % 86400) / 3600);
    const minutes = Math.floor((totalSec % 3600) / 60);
    const seconds = totalSec % 60;

    const pad = (n: number) => String(n).padStart(2, '0');

    if (days > 0) {
      return `${days}d ${pad(hours)}h ${pad(minutes)}m ${pad(seconds)}s`;
    }
    return `${pad(hours)}h ${pad(minutes)}m ${pad(seconds)}s`;
  }

  getVisiblePromoVariants(product: ProductAggregate): string[] {
    const list = product.flash_variants_summary ?? [];
    return list.slice(0, 3);
  }

  getHiddenPromoVariantsCount(product: ProductAggregate): number {
    const list = product.flash_variants_summary ?? [];
    return list.length > 3 ? list.length - 3 : 0;
  }
}
