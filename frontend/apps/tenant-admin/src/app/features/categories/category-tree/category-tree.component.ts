import { Component, OnInit, inject, signal, computed } from '@angular/core';
import { CommonModule } from '@angular/common';
import {
  FormBuilder,
  FormGroup,
  ReactiveFormsModule,
  Validators,
} from '@angular/forms';
import { CategoryAttributeService } from '../../../core/services/category-attribute.service';
import { TenantSettingsClientService } from '../../../core/services/tenant-settings-client.service';
import { NotificationService } from '../../../core/services/notification.service';
import {
  Category,
  CreateCategoryPayload,
  UpdateCategoryPayload,
} from '../../../core/models/catalog.model';

@Component({
  selector: 'app-category-tree',
  standalone: true,
  imports: [CommonModule, ReactiveFormsModule],
  templateUrl: './category-tree.component.html',
  styleUrls: ['./category-tree.component.scss'],
})
export class CategoryTreeComponent implements OnInit {
  private readonly catalogService = inject(CategoryAttributeService);
  readonly settingsClient = inject(TenantSettingsClientService);
  private readonly notificationService = inject(NotificationService);
  private readonly fb = inject(FormBuilder);

  readonly categories = this.catalogService.categoriesSignal;
  readonly isLoading = this.catalogService.loadingSignal;

  readonly flatCategories = computed(() => this.flattenTree(this.categories()));

  readonly isModalOpen = signal<boolean>(false);
  readonly isEditMode = signal<boolean>(false);
  readonly selectedCategoryId = signal<number | null>(null);

  // Señales compatibles con los tests unitarios
  readonly slugPreview = signal<string>('');
  readonly modalParentId = signal<number | null>(null);

  // Alias de lectura para la plantilla
  get previewSlug() {
    return this.slugPreview;
  }

  categoryForm: FormGroup = this.fb.group({
    name: ['', [Validators.required, Validators.minLength(3)]],
    parent_id: [null],
    description: [''],
    tax_rate: [null],
    is_active: [true],
  });

  ngOnInit(): void {
    this.loadCategories();
    this.settingsClient.ensureTaxRatesLoaded();

    this.categoryForm.get('name')?.valueChanges.subscribe((value) => {
      this.slugPreview.set(this.slugify(value || ''));
    });
  }

  loadCategories(): void {
    this.catalogService.loadCategories().subscribe({
      error: () => {
        this.notificationService.error(
          'No se pudo sincronizar el árbol de categorías del catálogo.',
          'Error de Conexión'
        );
      },
    });
  }

  // Método explícito invocado en el test unitario para actualizar el slug
  onNameChange(): void {
    const nameVal = this.categoryForm.get('name')?.value || '';
    this.slugPreview.set(this.slugify(nameVal));
  }

  openCreateModal(parentId: number | null = null): void {
    this.isEditMode.set(false);
    this.selectedCategoryId.set(null);
    this.modalParentId.set(parentId);
    this.categoryForm.reset({
      name: '',
      parent_id: parentId,
      description: '',
      tax_rate: null,
      is_active: true,
    });
    this.slugPreview.set('');
    this.isModalOpen.set(true);
  }

  // Método explícito invocado en el test unitario para abrir subcategorías
  openAddSubcategory(parentCategory: Category): void {
    this.openCreateModal(parentCategory.id);
  }

  openEditModal(category: Category): void {
    this.isEditMode.set(true);
    this.selectedCategoryId.set(category.id);
    this.modalParentId.set(category.parent_id);
    this.categoryForm.patchValue({
      name: category.name,
      parent_id: category.parent_id,
      description: category.description || '',
      tax_rate: category.tax_rate !== undefined && category.tax_rate !== null ? Number(category.tax_rate) : null,
      is_active: category.is_active ?? true,
    });
    this.slugPreview.set(category.slug);
    this.isModalOpen.set(true);
  }

  closeModal(): void {
    this.isModalOpen.set(false);
    this.isEditMode.set(false);
    this.selectedCategoryId.set(null);
    this.modalParentId.set(null);
    this.categoryForm.reset();
  }

  onSubmit(): void {
    if (this.categoryForm.invalid) {
      this.categoryForm.markAllAsTouched();
      return;
    }

    const formValue = this.categoryForm.value;

    if (this.isEditMode()) {
      const categoryId = this.selectedCategoryId();
      if (!categoryId) return;

      const payload: UpdateCategoryPayload = {
        name: formValue.name,
        parent_id: formValue.parent_id ? Number(formValue.parent_id) : null,
        description: formValue.description,
        tax_rate: formValue.tax_rate !== null && formValue.tax_rate !== '' ? Number(formValue.tax_rate) : null,
        is_active: formValue.is_active,
      };

      this.catalogService.updateCategory(categoryId, payload).subscribe({
        next: () => {
          this.notificationService.success(
            'La categoría ha sido actualizada correctamente.',
            'Categoría Actualizada'
          );
          this.closeModal();
          this.loadCategories();
        },
        error: (err) => {
          const msg = err.error?.message || err.error?.error || 'Ocurrió un error al actualizar la categoría.';
          this.notificationService.error(msg, 'Error de Taxonomía');
        },
      });
    } else {
      const payload: CreateCategoryPayload = {
        name: formValue.name,
        parent_id: formValue.parent_id ? Number(formValue.parent_id) : null,
        description: formValue.description,
        tax_rate: formValue.tax_rate !== null && formValue.tax_rate !== '' ? Number(formValue.tax_rate) : null,
        is_active: formValue.is_active,
      };

      this.catalogService.createCategory(payload).subscribe({
        next: () => {
          this.notificationService.success(
            'La categoría ha sido registrada exitosamente en el catálogo.',
            'Categoría Creada'
          );
          this.closeModal();
          this.loadCategories();
        },
        error: (err) => {
          const msg = err.error?.message || err.error?.error || 'Ocurrió un error al registrar la categoría.';
          this.notificationService.error(msg, 'Error de Taxonomía');
        },
      });
    }
  }

  deleteCategory(category: Category): void {
    if (category.children && category.children.length > 0) {
      this.notificationService.warning(
        'No puede eliminar una categoría que contiene subcategorías asociadas.',
        'Operación Denegada'
      );
      return;
    }

    this.notificationService
      .confirm(
        '¿Eliminar categoría?',
        `¿Está seguro de eliminar la categoría "${category.name}"? Esta acción no se puede deshacer.`,
        'Sí, eliminar',
        true
      )
      .then((result: any) => {
        if (result?.isConfirmed) {
          this.catalogService.deleteCategory(category.id).subscribe({
            next: () => {
              this.notificationService.success(
                'La categoría ha sido removida del catálogo.',
                'Categoría Eliminada'
              );
              this.loadCategories();
            },
            error: (err) => {
              const msg = err.error?.message || err.error?.error || 'No se pudo eliminar la categoría.';
              this.notificationService.error('No se puede eliminar la categoría', msg);
            },
          });
        }
      });
  }

  private slugify(text: string): string {
    return text
      .toString()
      .toLowerCase()
      .trim()
      .normalize('NFD')
      .replace(/[\u0300-\u036f]/g, '')
      .replace(/\s+/g, '-')
      .replace(/[^\w-]+/g, '')
      .replace(/--+/g, '-');
  }

  private flattenTree(nodes: Category[]): Category[] {
    let result: Category[] = [];
    for (const node of nodes) {
      result.push(node);
      if (node.children && node.children.length > 0) {
        result = result.concat(this.flattenTree(node.children));
      }
    }
    return result;
  }
}