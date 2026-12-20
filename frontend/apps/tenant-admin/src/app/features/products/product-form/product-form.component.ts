import { Component, computed, inject, OnInit, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule, ReactiveFormsModule } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { forkJoin, of, switchMap } from 'rxjs';
import { CategoryAttributeService } from '../../../core/services/category-attribute.service';
import { TenantSettingsClientService } from '../../../core/services/tenant-settings-client.service';
import { ProductService } from '../../../core/services/product.service';
import { AiStudioClientService, AiCreditsStatus, ProductCreativeCopyResult } from '../../../core/services/ai-studio-client.service';
import { NotificationService } from '../../../core/services/notification.service';
import { AuthClientService } from '../../../core/services/auth-client.service';
import {
  ApiResponse,
  Attribute,
  AttributeValue,
  Category,
  CreateProductPayload,
  CreateVariantPayload,
  ProductImageDTO,
  ProductResponseDTO,
} from '../../../core/models/catalog.model';

interface VariantFormRow {
  id?: number;
  sku: string;
  attributeValues: AttributeValue[];
  price: string | number | null;
  cost_price: string | number | null;
  stock: number;
}

interface ImageUploadPreview {
  file: File;
  previewUrl: string;
  isCover: boolean;
  variantSku?: string | null;
}

export interface FlattenedCategoryOption {
  id: number;
  label: string;
}

@Component({
  selector: 'app-product-form',
  standalone: true,
  imports: [CommonModule, FormsModule, ReactiveFormsModule, RouterLink],
  templateUrl: './product-form.component.html',
  styleUrls: ['./product-form.component.scss'],
})
export class ProductFormComponent implements OnInit {
  readonly settingsClient = inject(TenantSettingsClientService);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly categoryService = inject(CategoryAttributeService);
  private readonly productService = inject(ProductService);
  private readonly aiStudioService = inject(AiStudioClientService);
  private readonly notificationService = inject(NotificationService);
  private readonly authClient = inject(AuthClientService);

  // Modo operativo (Creación vs Edición)
  readonly isEditMode = signal<boolean>(false);
  readonly productId = signal<string | null>(null);

  // Estados reactivos con Signals
  readonly categories = signal<Category[]>([]);
  readonly attributes = signal<Attribute[]>([]);
  readonly isLoading = signal<boolean>(false);
  readonly isSaving = signal<boolean>(false);

  // Lista aplanada de categorías (incluyendo subcategorías indentadas)
  readonly flattenedCategories = computed<FlattenedCategoryOption[]>(() => {
    const result: FlattenedCategoryOption[] = [];
    const traverse = (nodes: Category[], depth = 0) => {
      for (const node of nodes) {
        const prefix = depth > 0 ? `${'— '.repeat(depth)}` : '';
        result.push({ id: Number(node.id), label: `${prefix}${node.name}` });
        if (node.children && node.children.length > 0) {
          traverse(node.children, depth + 1);
        }
      }
    };
    traverse(this.categories(), 0);
    return result;
  });

  // Vitrina AI Studio (In-Place Copilot y Vista Previa Comprador)
  readonly isGeneratingAi = signal<boolean>(false);
  readonly aiCredits = signal<AiCreditsStatus | null>(null);
  readonly aiCreativeKit = signal<ProductCreativeCopyResult | null>(null);
  readonly showBuyerPreview = signal<boolean>(false);

  readonly previewCoverUrl = computed<string | null>(() => {
    const pendingCover = this.pendingImages().find((p) => p.isCover) || this.pendingImages()[0];
    if (pendingCover) return pendingCover.previewUrl;
    const existingCover = this.existingImages().find((e) => e.is_default) || this.existingImages()[0];
    return existingCover ? (existingCover.url || existingCover.thumbnail_url || null) : null;
  });

  readonly previewTotalStock = computed<number>(() => {
    return this.variantRows().reduce((acc, r) => acc + (Number(r.stock) || 0), 0);
  });

  readonly selectedCategoryLabel = computed<string>(() => {
    const catId = this.selectedCategoryId();
    if (!catId) return 'Catálogo General';
    const found = this.flattenedCategories().find((c) => c.id === Number(catId));
    return found ? found.label.replace(/^[—\s]+/, '') : 'Catálogo General';
  });
  // Ficha maestra
  readonly name = signal<string>('');
  readonly description = signal<string>('');
  readonly selectedCategoryId = signal<number | null>(null);
  readonly basePrice = signal<string | number>('');
  readonly baseCostPrice = signal<string | number>('');
  readonly taxRate = signal<number | null>(null);

  // Selección de valores de atributos: Record<attributeId, AttributeValue[]>
  readonly selectedAttributeValues = signal<Record<number, AttributeValue[]>>({});

  // Matriz de variantes calculada reactivamente
  readonly variantRows = signal<VariantFormRow[]>([]);

  // Imágenes ya persistidas en servidor (Modo edición)
  readonly existingImages = signal<ProductImageDTO[]>([]);

  // Colección de nuevas imágenes seleccionadas en cliente para subida posterior
  readonly pendingImages = signal<ImageUploadPreview[]>([]);

  // Computed: Determina si existe al menos una imagen de portada (persistida o pendiente)
  readonly hasCoverImage = computed(() => {
    const hasExistingCover = this.existingImages().some((img) => img.is_default);
    const hasPendingCover = this.pendingImages().some((img) => img.isCover);
    return hasExistingCover || hasPendingCover || this.existingImages().length > 0;
  });

  // Computed: Valida la cabecera básica del producto
  readonly isHeaderValid = computed(() => {
    const validName = this.cleanString(this.name()).length > 0;
    const validCategory = this.selectedCategoryId() !== null && Number(this.selectedCategoryId()) > 0;
    const priceNum = parseFloat(String(this.basePrice() ?? ''));
    const validPrice = !isNaN(priceNum) && priceNum >= 0;
    return validName && validCategory && validPrice;
  });

  // Computed: Valida las combinaciones de variantes
  readonly areVariantsValid = computed(() => {
    const rows = this.variantRows();
    if (rows.length === 0) return false;
    return rows.every((row) => this.cleanString(row.sku).length > 0 && row.stock >= 0);
  });

  // Computed: Formulario general apto para envío
  readonly isFormSubmitReady = computed(() =>
    this.isHeaderValid() && this.areVariantsValid() && this.hasCoverImage() && !this.isSaving()
  );

  ngOnInit(): void {
    this.loadCatalogDependencies();
    this.settingsClient?.ensureTaxRatesLoaded?.();
    this.inspectRouteMode();
    this.loadAiCredits();
  }

  private inspectRouteMode(): void {
    const id = this.route.snapshot.paramMap.get('id');
    if (id) {
      this.isEditMode.set(true);
      this.productId.set(id);
      this.loadProductData(id);
    }
  }

  loadCatalogDependencies(): void {
    this.isLoading.set(true);

    this.categoryService.loadCategories().subscribe({
      next: (res: ApiResponse<Category[]>) => {
        const list = res.data || [];
        this.categories.set(list);
        if (!this.isEditMode() && this.selectedCategoryId() === null && list.length > 0) {
          this.selectedCategoryId.set(Number(list[0].id));
        }
      },
      error: () => this.notifyError('Error al cargar la taxonomía de categorías.'),
    });

    this.categoryService.loadAttributes().subscribe({
      next: (res: ApiResponse<Attribute[]>) => {
        this.attributes.set(res.data || []);
        if (!this.isEditMode()) {
          this.isLoading.set(false);
        }
      },
      error: () => {
        this.notifyError('Error al cargar el diccionario de atributos.');
        this.isLoading.set(false);
      },
    });
  }

  private loadProductData(id: string): void {
    this.isLoading.set(true);
    this.productService.getProductById(id).subscribe({
      next: (res: ApiResponse<ProductResponseDTO>) => {
        const prod = res.data;
        this.name.set(prod.name);
        this.description.set(prod.description || '');
        const resolvedCatId = prod.category_id ?? prod.category?.id ?? null;
        this.selectedCategoryId.set(resolvedCatId !== null ? Number(resolvedCatId) : null);
        this.basePrice.set(prod.base_price);
        this.baseCostPrice.set(prod.base_cost_price || '');
        this.taxRate.set((prod as any).tax_rate !== undefined && (prod as any).tax_rate !== null ? Number((prod as any).tax_rate) : null);

        if (prod.images) {
          this.existingImages.set(prod.images);
        }

        if (prod.variants && prod.variants.length > 0) {
          const rows: VariantFormRow[] = prod.variants.map((v: any) => ({
            id: v.id,
            sku: v.sku,
            attributeValues: v.attribute_values || v.attributeValues || [],
            price: v.price,
            cost_price: v.cost_price || null,
            stock: v.stock,
          }));
          this.variantRows.set(rows);
        }

        this.isLoading.set(false);
      },
      error: () => {
        this.isLoading.set(false);
        this.notifyError('Error al recuperar los datos del producto.');
        this.router.navigate(['/products']);
      },
    });
  }

  onCategoryChange(val: any): void {
    this.selectedCategoryId.set(val !== null && val !== undefined && val !== '' ? Number(val) : null);
  }

  // ==========================================
  // MATRIZ DE VARIANTES Y ATRIBUTOS
  // ==========================================

  toggleAttributeValue(attr: Attribute, val: AttributeValue): void {
    const current = { ...this.selectedAttributeValues() };
    const valuesForAttr = current[attr.id] ? [...current[attr.id]] : [];
    const index = valuesForAttr.findIndex((v) => v.id === val.id);

    if (index > -1) {
      valuesForAttr.splice(index, 1);
    } else {
      valuesForAttr.push(val);
    }

    if (valuesForAttr.length === 0) {
      delete current[attr.id];
    } else {
      current[attr.id] = valuesForAttr;
    }

    this.selectedAttributeValues.set(current);
  }

  isAttributeValueSelected(attrId: number, valId: number): boolean {
    const values = this.selectedAttributeValues()[attrId];
    return !!values && values.some((v) => v.id === valId);
  }

  readonly currentlySelectedValues = computed(() => {
    const map = this.selectedAttributeValues();
    return Object.values(map).flat();
  });

  /**
   * Permite agregar una variante estándar (sin atributos) si el producto es simple.
   */
  addStandardVariant(): void {
    const productName = this.cleanString(this.name()).toUpperCase().replace(/\s+/g, '-');
    const basePrefix = productName.length > 0 ? productName.slice(0, 8) : 'PROD';
    const nextIdx = this.variantRows().length + 1;
    const generatedSku = `${basePrefix}-STD-${nextIdx}`;

    this.variantRows.update((rows) => [
      ...rows,
      {
        sku: generatedSku,
        attributeValues: [],
        price: null,
        cost_price: null,
        stock: 1,
      },
    ]);
  }

  addCurrentCombination(): void {
    const selectedVals = this.currentlySelectedValues();
    if (selectedVals.length === 0) {
      this.notifyWarning('Selecciona al menos un valor de atributo para agregar una combinación.');
      return;
    }

    const exists = this.variantRows().some((row) =>
      row.attributeValues.length === selectedVals.length &&
      row.attributeValues.every((val) => selectedVals.some((s) => s.id === val.id))
    );

    if (exists) {
      this.notifyWarning('Esta combinación de variantes ya se encuentra registrada en la matriz.');
      return;
    }

    const productName = this.cleanString(this.name()).toUpperCase().replace(/\s+/g, '-');
    const basePrefix = productName.length > 0 ? productName.slice(0, 8) : 'SKU';
    const comboSuffix = selectedVals.map((v) => v.value.toUpperCase().replace(/\s+/g, '')).join('-');
    const generatedSku = `${basePrefix}-${comboSuffix}`;

    const newRow: VariantFormRow = {
      sku: generatedSku,
      attributeValues: [...selectedVals],
      price: null,
      cost_price: null,
      stock: 0,
    };

    this.variantRows.update((rows) => [...rows, newRow]);
    this.notifySuccess(`Combinación "${selectedVals.map((v) => v.value).join(' ')}" agregada.`);
  }

  regenerateVariantMatrix(): void {
    const selectedMap = this.selectedAttributeValues();
    const attributeArrays = Object.values(selectedMap).filter((arr) => arr.length > 0);

    if (attributeArrays.length === 0) {
      if (!this.isEditMode()) {
        this.variantRows.set([]);
      }
      return;
    }

    const cartesianCombinations = attributeArrays.reduce<AttributeValue[][]>(
      (acc, curr) => acc.flatMap((accItem) => curr.map((currItem) => [...accItem, currItem])),
      [[]]
    );

    const productName = this.cleanString(this.name()).toUpperCase().replace(/\s+/g, '-');
    const basePrefix = productName.length > 0 ? productName.slice(0, 8) : 'SKU';

    const newRows: VariantFormRow[] = cartesianCombinations.map((combo) => {
      const comboSkuSuffix = combo.map((v) => v.value.toUpperCase().replace(/\s+/g, '')).join('-');
      const generatedSku = `${basePrefix}-${comboSkuSuffix}`;

      const existing = this.variantRows().find((row) =>
        row.attributeValues.length === combo.length &&
        row.attributeValues.every((val) => combo.some((c) => c.id === val.id))
      );

      return {
        id: existing?.id,
        sku: existing ? existing.sku : generatedSku,
        attributeValues: combo,
        price: existing ? existing.price : null,
        cost_price: existing ? existing.cost_price : null,
        stock: existing ? existing.stock : 0,
      };
    });

    this.variantRows.set(newRows);
  }

  generateCartesianMatrix(): void {
    const selectedMap = this.selectedAttributeValues();
    const attributeArrays = Object.values(selectedMap).filter((arr) => arr.length > 0);

    if (attributeArrays.length === 0) {
      this.notifyWarning('Marca al menos una opción en cada atributo para generar combinaciones.');
      return;
    }

    const cartesianCombinations = attributeArrays.reduce<AttributeValue[][]>(
      (acc, curr) => acc.flatMap((accItem) => curr.map((currItem) => [...accItem, currItem])),
      [[]]
    );

    const productName = this.cleanString(this.name()).toUpperCase().replace(/\s+/g, '-');
    const basePrefix = productName.length > 0 ? productName.slice(0, 8) : 'SKU';
    const currentRows = [...this.variantRows()];

    const missingCombos = cartesianCombinations.filter((combo) => {
      return !currentRows.some((row) =>
        row.attributeValues.length === combo.length &&
        row.attributeValues.every((val) => combo.some((c) => c.id === val.id))
      );
    });

    if (missingCombos.length === 0) {
      this.notifyWarning('Todas las combinaciones resultantes ya están presentes en la matriz.');
      return;
    }

    const appendedRows: VariantFormRow[] = missingCombos.map((combo) => {
      const comboSkuSuffix = combo.map((v) => v.value.toUpperCase().replace(/\s+/g, '')).join('-');
      return {
        sku: `${basePrefix}-${comboSkuSuffix}`,
        attributeValues: combo,
        price: null,
        cost_price: null,
        stock: 0,
      };
    });

    this.variantRows.set([...currentRows, ...appendedRows]);
    this.notifySuccess(`Se agregaron ${appendedRows.length} nuevas combinaciones a la matriz.`);
  }

  removeVariantRow(index: number): void {
    const row = this.variantRows()[index];
    if (!row) return;

    const currentStock = Number(row.stock) || 0;

    if (currentStock > 0) {
      import('sweetalert2').then((Swal) => {
        Swal.default.fire({
          title: '¿Descartar variante con existencias?',
          text: `La combinación (${row.sku || 'Sin SKU'}) cuenta con ${currentStock} unidad(es) registrada(s) en inventario. ¿Confirma que desea descartarla?`,
          icon: 'warning',
          showCancelButton: true,
          confirmButtonText: 'Sí, descartar',
          cancelButtonText: 'Cancelar',
          confirmButtonColor: '#0F172A',
          cancelButtonColor: '#64748B',
          reverseButtons: true,
        }).then((result) => {
          if (result.isConfirmed === true) {
            this.executeVariantRowRemoval(index);
          }
        });
      });
    } else {
      this.executeVariantRowRemoval(index);
    }
  }

  private executeVariantRowRemoval(index: number): void {
    const updated = this.variantRows().filter((_, i) => i !== index);
    this.variantRows.set(updated);
  }

  updateRowStock(index: number, stockValue: number): void {
    const updated = [...this.variantRows()];
    updated[index].stock = Math.max(0, isNaN(stockValue) ? 0 : Math.floor(stockValue));
    this.variantRows.set(updated);
  }

  updateRowSku(index: number, skuValue: string): void {
    const updated = [...this.variantRows()];
    updated[index].sku = this.cleanString(skuValue).toUpperCase();
    this.variantRows.set(updated);
  }

  updateRowPrice(index: number, priceValue: string | number): void {
    const updated = [...this.variantRows()];
    const cleaned = this.cleanString(priceValue);
    updated[index].price = cleaned !== '' ? cleaned : null;
    this.variantRows.set(updated);
  }

  updateRowCostPrice(index: number, costValue: string | number): void {
    const updated = [...this.variantRows()];
    const cleaned = this.cleanString(costValue);
    updated[index].cost_price = cleaned !== '' ? cleaned : null;
    this.variantRows.set(updated);
  }

  // ==========================================
  // GESTIÓN MULTIMEDIA Y CONMUTACIÓN DE PORTADA
  // ==========================================

  setAsCover(img: ProductImageDTO): void {
    const prodId = this.productId();
    if (!prodId) {
      this.existingImages.update((images) =>
        images.map((item) => ({ ...item, is_default: item.id === img.id }))
      );
      return;
    }

    this.productService.setDefaultImage(prodId, img.id).subscribe({
      next: () => {
        this.existingImages.update((images) =>
          images.map((item) => ({ ...item, is_default: item.id === img.id }))
        );
        this.notifySuccess('Fotografía establecida como portada principal.');
      },
      error: (err) => {
        const errorMsg = err?.error?.message || 'Error al cambiar la fotografía de portada.';
        this.notifyError(errorMsg);
      },
    });
  }

  setPendingAsCover(index: number): void {
    const updated = this.pendingImages().map((item, idx) => ({
      ...item,
      isCover: idx === index,
    }));
    this.pendingImages.set(updated);

    this.existingImages.update((images) =>
      images.map((item) => ({ ...item, is_default: false }))
    );
  }

  onCoverImageSelected(event: Event): void {
    const input = event.target as HTMLInputElement;
    if (!input.files || input.files.length === 0) return;

    const file = input.files[0];
    if (!this.validateImageFile(file)) return;

    const filtered = this.pendingImages().map((img) => ({ ...img, isCover: false }));
    const previewUrl = URL.createObjectURL(file);

    this.pendingImages.set([
      { file, previewUrl, isCover: true, variantSku: null },
      ...filtered,
    ]);

    this.existingImages.update((images) =>
      images.map((item) => ({ ...item, is_default: false }))
    );
  }

  onGalleryImagesSelected(event: Event, variantSku: string | null = null): void {
    const input = event.target as HTMLInputElement;
    if (!input.files || input.files.length === 0) return;

    const validNewImages: ImageUploadPreview[] = [];
    const hasAnyCover = this.hasCoverImage();

    for (let i = 0; i < input.files.length; i++) {
      const file = input.files[i];
      if (this.validateImageFile(file)) {
        validNewImages.push({
          file,
          previewUrl: URL.createObjectURL(file),
          isCover: !hasAnyCover && validNewImages.length === 0 && i === 0,
          variantSku,
        });
      }
    }

    this.pendingImages.set([...this.pendingImages(), ...validNewImages]);
  }

  removePendingImage(index: number): void {
    const current = [...this.pendingImages()];
    const [removed] = current.splice(index, 1);
    if (removed?.previewUrl) {
      URL.revokeObjectURL(removed.previewUrl);
    }
    if (removed?.isCover && current.length > 0) {
      current[0].isCover = true;
    }
    this.pendingImages.set(current);
  }

  deletePersistedImage(imageId: number): void {
    if (!this.productId()) return;
    this.productService.deleteProductImage(this.productId()!, imageId).subscribe({
      next: () => {
        const remaining = this.existingImages().filter((img) => img.id !== imageId);
        if (remaining.length > 0 && !remaining.some((img) => img.is_default)) {
          remaining[0].is_default = true;
        }
        this.existingImages.set(remaining);
        this.notifySuccess('Fotografía eliminada del catálogo.');
      },
      error: () => this.notifyError('Error al eliminar la fotografía del servidor.'),
    });
  }

  private validateImageFile(file: File): boolean {
    const allowedTypes = ['image/jpeg', 'image/png', 'image/webp', 'image/jpg'];
    if (!allowedTypes.includes(file.type)) {
      this.notifyError(`Formato no permitido para ${file.name}. Formatos admitidos: JPEG, PNG o WebP.`);
      return false;
    }
    const maxSizeBytes = 2048 * 1024;
    if (file.size > maxSizeBytes) {
      this.notifyError(`El archivo ${file.name} excede el límite máximo de 2 MB.`);
      return false;
    }
    return true;
  }

  // ==========================================
  // ENVÍO TRANSACCIONAL (GUARDAR / ACTUALIZAR)
  // ==========================================

  onSubmit(): void {
    if (!this.isHeaderValid()) {
      this.notifyWarning('Por favor complete los datos obligatorios de la ficha principal.');
      return;
    }

    if (!this.areVariantsValid()) {
      this.notifyWarning('Cada variante debe poseer un SKU único y un stock no negativo.');
      return;
    }

    if (!this.hasCoverImage()) {
      this.notifyWarning('Todo producto debe poseer obligatoriamente al menos una imagen de portada.');
      return;
    }

    const skus = this.variantRows().map((r) => this.cleanString(r.sku).toUpperCase());
    const hasDuplicates = skus.some((item, idx) => skus.indexOf(item) !== idx);
    if (hasDuplicates) {
      this.notifyWarning('Existen SKUs repetidos en la matriz de variantes.');
      return;
    }

    const variantsPayload: CreateVariantPayload[] = this.variantRows().map((row) => {
      const p = this.cleanString(row.price);
      const c = this.cleanString(row.cost_price);
      return {
        id: row.id,
        sku: this.cleanString(row.sku),
        price: p !== '' ? p : null,
        cost_price: c !== '' ? c : null,
        stock: row.stock,
        attribute_value_ids: row.attributeValues.map((v) => v.id),
      } as any;
    });

    const baseCostClean = this.cleanString(this.baseCostPrice());
    const descClean = this.cleanString(this.description());

    const payload: CreateProductPayload = {
      name: this.cleanString(this.name()),
      description: descClean.length > 0 ? descClean : null,
      category_id: Number(this.selectedCategoryId()!),
      base_price: this.cleanString(this.basePrice()),
      base_cost_price: baseCostClean.length > 0 ? baseCostClean : null,
      tax_rate: this.taxRate(),
      variants: variantsPayload,
    };

    this.isSaving.set(true);

    const action$ = this.isEditMode() && this.productId()
      ? this.productService.updateProduct(this.productId()!, payload)
      : this.productService.createProduct(payload);

    action$.pipe(
      switchMap((prodRes: ApiResponse<ProductResponseDTO>) => {
        const product = prodRes.data;
        const imagesToUpload = this.pendingImages();

        if (imagesToUpload.length === 0) {
          return of(prodRes);
        }

        const sortedImages = [...imagesToUpload].sort((a, b) => (b.isCover ? 1 : 0) - (a.isCover ? 1 : 0));

        const uploadObservables = sortedImages.map((img) => {
          let variantId: number | null = null;
          if (img.variantSku && product.variants) {
            const matchedVar = product.variants.find((v) => v.sku === img.variantSku);
            if (matchedVar) variantId = matchedVar.id;
          }
          return this.productService.uploadProductImage(product.id, img.file, variantId);
        });

        return forkJoin(uploadObservables);
      })
    ).subscribe({
      next: () => {
        this.isSaving.set(false);
        const msg = this.isEditMode()
          ? 'Producto actualizado exitosamente en el catálogo.'
          : 'Producto, variantes e imágenes registrados exitosamente.';
        this.notifySuccess(msg);
        this.router.navigate(['/products']);
      },
      error: (err) => {
        this.isSaving.set(false);
        const errorMessage = err?.error?.message || 'Error al persistir el producto en catálogo.';
        this.notifyError(errorMessage);
      },
    });
  }

  cancel(): void {
    this.router.navigate(['/products']);
  }

  private cleanString(val: unknown): string {
    if (val === null || val === undefined) return '';
    return String(val).trim();
  }

  private notifySuccess(message: string): void {
    const svc = this.notificationService as any;
    if (typeof svc.showSuccess === 'function') {
      svc.showSuccess(message);
    } else if (typeof svc.success === 'function') {
      svc.success(message);
    }
  }

  private notifyWarning(message: string): void {
    const svc = this.notificationService as any;
    if (typeof svc.showWarning === 'function') {
      svc.showWarning(message);
    } else if (typeof svc.warning === 'function') {
      svc.warning(message);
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

  private slugifyText(value: string): string {
    return value
      .toLowerCase()
      .normalize('NFD')
      .replace(/[\u0300-\u036f]/g, '')
      .replace(/[^a-z0-9]+/g, '-')
      .replace(/^-+|-+$/g, '');
  }

  buildStorefrontProductUrl(productName: string): { storeUrl: string; productUrl: string } {
    if (typeof window === 'undefined') {
      return { storeUrl: '', productUrl: '' };
    }
    const protocol = window.location.protocol;
    const host = window.location.host.replace(/^admin\./, '');
    const storeUrl = `${protocol}//${host}`;
    const cleanSlug = this.slugifyText(productName);
    const productUrl = cleanSlug ? `${storeUrl}/p/${cleanSlug}` : storeUrl;
    return { storeUrl, productUrl };
  }
  loadAiCredits(): void {
    this.aiStudioService?.getCreditsStatus?.().subscribe({
      next: (res) => this.aiCredits.set(res.data),
    });
  }

  async generateAiProductCopy(): Promise<void> {
    const currentName = this.cleanString(this.name());
    if (currentName.length < 2) {
      this.notificationService.warning(
        'Nombre requerido',
        'Escribe primero el nombre del producto para que Vitrina AI Studio redacte la ficha.'
      );
      return;
    }

    const attrsSummary = this.currentlySelectedValues()
      .map((v) => v.value)
      .join(', ');

    let imageBase64: string | undefined;
    let imageMime: string | undefined;
    const pendingCover = this.pendingImages().find((p) => p.isCover) || this.pendingImages()[0];
    if (pendingCover?.file) {
      try {
        const dataUrl = await new Promise<string>((resolve, reject) => {
          const reader = new FileReader();
          reader.onload = () => resolve(String(reader.result || ''));
          reader.onerror = () => reject(new Error('No se pudo leer la imagen'));
          reader.readAsDataURL(pendingCover.file);
        });
        const match = dataUrl.match(/^data:(image\/[a-zA-Z0-9+.-]+);base64,(.+)$/);
        if (match) {
          imageMime = match[1];
          imageBase64 = match[2];
        }
      } catch {
        // Continuar solo con contexto textual si falla lectura local
      }
    }

    this.isGeneratingAi.set(true);
    this.aiStudioService
      .generateProductCopy({
        name: currentName,
        category_name: this.selectedCategoryLabel(),
        attributes_summary: attrsSummary || undefined,
        price: Number(this.basePrice()) || undefined,
        image_base64: imageBase64,
        image_mime: imageMime,
        store_url: this.buildStorefrontProductUrl(currentName).storeUrl,
        product_url: this.buildStorefrontProductUrl(currentName).productUrl,
        store_name: this.getStoreDisplayName(),
      })
      .subscribe({
        next: (res) => {
          this.isGeneratingAi.set(false);
          this.aiCredits.set(res.data.credits);
          this.aiCreativeKit.set(res.data.creative);
          if (res.data.creative.suggested_title && currentName.split(' ').length <= 2) {
            this.name.set(res.data.creative.suggested_title);
          }
          this.description.set(res.data.creative.description);
          this.notificationService.toast('Ficha comercial generada (1 Crédito IA)', 'success');
        },
        error: (err) => {
          this.isGeneratingAi.set(false);
          this.notificationService.error(
            'Vitrina AI Studio',
            err?.error?.message || 'No se pudo generar el texto con IA en este momento.'
          );
        },
      });
  }

  getStoreDisplayName(): string {
    const tenantName = (this.authClient as any)?.currentTenant?.()?.name
      || (this.settingsClient as any)?.settings?.()?.store_name
      || (typeof document !== 'undefined' ? document.title.split('—')[0]?.trim() : '');
    return tenantName || 'Mi Tienda';
  }

  copySocialText(text: string, channelLabel: string): void {
    if (typeof navigator !== 'undefined' && navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(() => {
        this.notificationService.toast(`Copy para ${channelLabel} copiado al portapapeles`, 'success');
      }).catch(() => this.fallbackCopyText(text, channelLabel));
      return;
    }
    this.fallbackCopyText(text, channelLabel);
  }

  private fallbackCopyText(text: string, channelLabel: string): void {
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
      this.notificationService.toast(`Copy para ${channelLabel} copiado al portapapeles`, 'success');
    } catch {
      this.notificationService.warning('No se pudo copiar', 'Selecciona y copia el texto manualmente.');
    }
    document.body.removeChild(textarea);
  }

  getVariantOptionLabel(row: VariantFormRow): string {
    const attrs = (row.attributeValues || []).map((v) => v.value).filter(Boolean);
    return attrs.length > 0 ? `${attrs.join(' · ')} (${row.sku})` : row.sku;
  }

  assignVariantToPendingImage(index: number, variantSku: string): void {
    const normalized = variantSku ? variantSku.trim() : null;
    this.pendingImages.update((list) =>
      list.map((item, idx) => (idx === index ? { ...item, variantSku: normalized } : item))
    );
  }

  assignVariantToExistingImage(img: ProductImageDTO, rawVariantId: string): void {
    const productId = img.product_id;
    if (!productId) return;

    const variantId = rawVariantId ? Number(rawVariantId) : null;
    const prevVariantId = img.variant_id ?? null;

    this.existingImages.update((images) =>
      images.map((item) => (item.id === img.id ? { ...item, variant_id: variantId } : item))
    );

    this.productService.updateImageVariant(productId, img.id, variantId).subscribe({
      next: () => {
        this.notifySuccess('Imagen asociada correctamente.');
      },
      error: (err) => {
        this.existingImages.update((images) =>
          images.map((item) => (item.id === img.id ? { ...item, variant_id: prevVariantId } : item))
        );
        const msg = err?.error?.message || 'No se pudo actualizar la variante de la imagen.';
        this.notifyError(msg);
      },
    });
  }
}
