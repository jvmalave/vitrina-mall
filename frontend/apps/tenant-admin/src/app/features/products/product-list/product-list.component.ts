import { Component, computed, inject, OnInit, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { Router } from '@angular/router';
import { ProductService } from '../../../core/services/product.service';
import { NotificationService } from '../../../core/services/notification.service';
import {
  ApiResponse,
  ProductImageDTO,
  ProductResponseDTO,
} from '../../../core/models/catalog.model';

interface ProductCatalogPolicy {
  plan_level: number;
  plan_name: string;
  current_products: number;
  max_products: number;
  usage_percent: number;
  can_create: boolean;
  is_warning: boolean;
  is_reached: boolean;
}

@Component({
  selector: 'app-product-list',
  standalone: true,
  imports: [CommonModule, FormsModule],
  templateUrl: './product-list.component.html',
  styleUrls: ['./product-list.component.scss'],
})
export class ProductListComponent implements OnInit {
  private readonly productService = inject(ProductService);
  private readonly notificationService = inject(NotificationService);
  private readonly router = inject(Router);

  // Estados reactivos gobernados por Signals
  readonly products = signal<ProductResponseDTO[]>([]);
  readonly isLoading = signal<boolean>(false);
  readonly currentPage = signal<number>(1);
  readonly lastPage = signal<number>(1);
  readonly totalItems = signal<number>(0);
  readonly perPage = signal<number>(10);
  readonly catalogPolicy = signal<ProductCatalogPolicy | null>(null);

  // Buscador reactivo en cliente
  readonly searchTerm = signal<string>('');

  // Productos filtrados reactivamente por término de búsqueda
  readonly filteredProducts = computed(() => {
    const term = this.searchTerm().trim().toLowerCase();
    const list = this.products();

    if (!term) {
      return list;
    }

    return list.filter((p) => {
      const matchName = p.name.toLowerCase().includes(term);
      const matchSlug = p.slug.toLowerCase().includes(term);
      const matchCategory = p.category?.name.toLowerCase().includes(term) ?? false;
      const matchSku = p.variants?.some((v) => v.sku.toLowerCase().includes(term)) ?? false;

      return matchName || matchSlug || matchCategory || matchSku;
    });
  });

  // Estado computado: determina si la lista general está vacía
  readonly isEmpty = computed(() => !this.isLoading() && this.products().length === 0);

  // Estado computado: sin resultados para el filtro actual
  readonly hasNoSearchResults = computed(
    () => !this.isLoading() && this.products().length > 0 && this.filteredProducts().length === 0
  );

  ngOnInit(): void {
    this.fetchProducts(1);
  }

  fetchProducts(page = 1): void {
    this.isLoading.set(true);
    this.currentPage.set(page);

    this.productService.getProducts(page, this.perPage()).subscribe({
      next: (response: ApiResponse<ProductResponseDTO[]>) => {
        this.products.set(response.data || []);
        if (response.meta) {
          this.currentPage.set(response.meta.current_page || 1);
          this.lastPage.set(response.meta.last_page || 1);
          this.totalItems.set(response.meta.total || 0);
          this.catalogPolicy.set(((response as any)?.meta?.policy ?? null) as ProductCatalogPolicy | null);
        }
        this.isLoading.set(false);
      },
      error: () => {
        this.isLoading.set(false);
        this.notifyError('Error al recuperar el catálogo de productos.');
      },
    });
  }

  navigateToCreate(): void {
    const pol = this.catalogPolicy();
    if (pol && !pol.can_create) {
      this.notificationService.warning(
        'Límite de catálogo alcanzado',
        `Has alcanzado el límite de ${pol.max_products} productos incluidos en tu ${pol.plan_name}. Actualiza tu plan para ampliar el catálogo.`
      );
      return;
    }
    this.router.navigate(['/products/create']);
  }

  navigateToEdit(product: ProductResponseDTO): void {
    this.router.navigate(['/products/edit', product.id]);
  }

  findCoverImage(product: ProductResponseDTO): string | null {
    if (!product.images || product.images.length === 0) {
      return null;
    }
    const cover = product.images.find((img: ProductImageDTO) => img.is_default);
    return cover ? cover.thumbnail_url || cover.url : product.images[0].thumbnail_url || product.images[0].url;
  }

  onImageError(event: Event): void {
    const img = event.target as HTMLImageElement;
    img.style.display = 'none';
    if (img.parentElement) {
      img.parentElement.classList.add('image-fallback');
      img.parentElement.innerText = '📷';
    }
  }

  confirmDelete(product: ProductResponseDTO): void {
    const confirmAction = () => {
      this.productService.deleteProduct(product.id).subscribe({
        next: () => {
          this.notifySuccess(`El producto "${product.name}" ha sido eliminado exitosamente.`);
          this.fetchProducts(this.currentPage());
        },
        error: (err) => {
          const message = err?.error?.message || 'No fue posible eliminar el producto del catálogo.';
          this.notifyError(message);
        },
      });
    };

    const svc = this.notificationService as any;
    if (typeof svc.confirm === 'function') {
      svc.confirm({
        title: '¿Eliminar producto?',
        text: `Esta acción suprimirá la ficha de "${product.name}" y todas sus variantes asociadas.`,
        confirmButtonText: 'Sí, eliminar',
        cancelButtonText: 'Cancelar',
      }).then((result: { isConfirmed: boolean }) => {
        if (result?.isConfirmed) {
          confirmAction();
        }
      });
    } else {
      if (confirm(`¿Está seguro de eliminar el producto "${product.name}"?`)) {
        confirmAction();
      }
    }
  }

  calculateTotalStock(product: ProductResponseDTO): number {
    if (!product.variants || product.variants.length === 0) {
      return 0;
    }
    return product.variants.reduce((acc, curr) => acc + (curr.stock || 0), 0);
  }

  changePage(newPage: number): void {
    if (newPage >= 1 && newPage <= this.lastPage() && newPage !== this.currentPage()) {
      this.fetchProducts(newPage);
    }
  }

  clearSearch(): void {
    this.searchTerm.set('');
  }

  private notifySuccess(message: string): void {
    const svc = this.notificationService as any;
    if (typeof svc.showSuccess === 'function') {
      svc.showSuccess(message);
    } else if (typeof svc.success === 'function') {
      svc.success(message);
    }
  }

  private notifyError(message: string): void {
    const svc = this.notificationService as any;
    if (typeof svc.showError === 'function') {
      svc.showError(message);
    } else if (typeof svc.error === 'function') {
      svc.error(message);
    }
  }
}