import { Component, OnInit, inject, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import {
  FormArray,
  FormBuilder,
  FormGroup,
  ReactiveFormsModule,
  Validators,
} from '@angular/forms';
import { CategoryAttributeService } from '../../../core/services/category-attribute.service';
import { NotificationService } from '../../../core/services/notification.service';
import {
  Attribute,
  CreateAttributePayload,
  UpdateAttributePayload,
} from '../../../core/models/catalog.model';

@Component({
  selector: 'app-attribute-dictionary',
  standalone: true,
  imports: [CommonModule, ReactiveFormsModule],
  templateUrl: './attribute-dictionary.component.html',
  styleUrls: ['./attribute-dictionary.component.scss'],
})
export class AttributeDictionaryComponent implements OnInit {
  private readonly catalogService = inject(CategoryAttributeService);
  private readonly notificationService = inject(NotificationService);
  private readonly fb = inject(FormBuilder);

  readonly attributes = this.catalogService.attributesSignal;
  readonly isLoading = this.catalogService.loadingSignal;

  readonly isModalOpen = signal<boolean>(false);
  readonly isEditMode = signal<boolean>(false);
  readonly selectedAttributeId = signal<number | null>(null);

  attributeForm: FormGroup = this.fb.group({
    name: ['', [Validators.required, Validators.minLength(2)]],
    values: this.fb.array([this.fb.control('', [Validators.required])]),
  });

  // Getter principal y alias para compatibilidad estricta con pruebas unitarias
  get valuesFormArray(): FormArray {
    return this.attributeForm.get('values') as FormArray;
  }

  get valuesArray(): FormArray {
    return this.valuesFormArray;
  }

  ngOnInit(): void {
    this.loadAttributes();
  }

  loadAttributes(): void {
    this.catalogService.loadAttributes().subscribe({
      error: () => {
        this.notificationService.error(
          'No se pudo recuperar el diccionario de atributos.',
          'Error de Conexión'
        );
      },
    });
  }

  openCreateModal(): void {
    this.isEditMode.set(false);
    this.selectedAttributeId.set(null);
    this.attributeForm.reset({ name: '' });
    this.valuesFormArray.clear();
    this.addValueField();
    this.isModalOpen.set(true);
  }

  openEditModal(attribute: Attribute): void {
    this.isEditMode.set(true);
    this.selectedAttributeId.set(attribute.id);
    this.attributeForm.reset({ name: attribute.name });
    this.valuesFormArray.clear();
    this.addValueField();
    this.isModalOpen.set(true);
  }

  closeModal(): void {
    this.isModalOpen.set(false);
    this.isEditMode.set(false);
    this.selectedAttributeId.set(null);
    this.attributeForm.reset();
    this.valuesFormArray.clear();
    this.addValueField();
  }

  addValueField(): void {
    this.valuesFormArray.push(this.fb.control('', [Validators.required]));
  }

  removeValueField(index: number): void {
    if (this.valuesFormArray.length > 1) {
      this.valuesFormArray.removeAt(index);
    }
  }

  onSubmit(): void {
    if (this.attributeForm.invalid) {
      this.attributeForm.markAllAsTouched();
      return;
    }

    const formValue = this.attributeForm.value;
    const valuesArray = (formValue.values || [])
      .map((v: string) => v.trim())
      .filter((v: string) => v.length > 0);

    if (this.isEditMode()) {
      const attributeId = this.selectedAttributeId();
      if (!attributeId) return;

      const payload: UpdateAttributePayload = {
        name: formValue.name,
        values: valuesArray,
      };

      this.catalogService.updateAttribute(attributeId, payload).subscribe({
        next: () => {
          this.notificationService.success(
            'El atributo ha sido actualizado exitosamente.',
            'Atributo Actualizado'
          );
          this.closeModal();
          this.loadAttributes();
        },
        error: (err) => {
          const msg = err.error?.message || err.error?.error || 'No se pudo actualizar el atributo.';
          this.notificationService.error(msg, 'Error de Operación');
        },
      });
    } else {
      const payload: CreateAttributePayload = {
        name: formValue.name,
        values: valuesArray,
      };

      this.catalogService.createAttribute(payload).subscribe({
        next: () => {
          this.notificationService.success(
            'El atributo y sus valores han sido incorporados al catálogo.',
            'Atributo Registrado'
          );
          this.closeModal();
          this.loadAttributes();
        },
        error: (err) => {
          const msg = err.error?.message || err.error?.error || 'No se pudo registrar el atributo.';
          this.notificationService.error(msg, 'Error de Operación');
        },
      });
    }
  }

  deleteAttribute(attribute: Attribute): void {
    this.notificationService
      .confirm(
        '¿Eliminar atributo?',
        `¿Desea eliminar el atributo "${attribute.name}"? Esta acción será denegada si existen variantes con stock activo.`,
        'Sí, eliminar',
        true
      )
      .then((result: any) => {
        if (result?.isConfirmed) {
          this.catalogService.deleteAttribute(attribute.id).subscribe({
            next: () => {
              this.notificationService.success(
                'El atributo ha sido eliminado del catálogo.',
                'Atributo Eliminado'
              );
              this.loadAttributes();
            },
            error: (err) => {
              const msg =
                err.status === 422
                  ? err.error?.error || 'No se puede eliminar: el atributo está vinculado a variantes con existencias activas.'
                  : 'Error de servidor al intentar eliminar el atributo.';
              this.notificationService.error('No se puede eliminar el atributo', 'Este atributo está siendo usado por productos con inventario activo. Quítalo de esos productos o agota su stock antes de eliminarlo.');
            },
          });
        }
      });
  }

  // Alias para compatibilidad con arnés de pruebas unitarias
  confirmDelete(attribute: Attribute): void {
    this.deleteAttribute(attribute);
  }
}