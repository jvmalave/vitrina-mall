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
  readonly existingValues = signal<Array<{ id: number; value: string; hex_color: string | null }>>([]);
  readonly newValueColors = signal<Array<string | null>>([null]);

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
    this.existingValues.set([]);
    this.attributeForm.reset({ name: '' });
    this.valuesFormArray.clear();
    this.newValueColors.set([]);
    this.addValueField();
    this.isModalOpen.set(true);
  }

  openEditModal(attribute: Attribute): void {
    this.isEditMode.set(true);
    this.selectedAttributeId.set(attribute.id);
    this.existingValues.set(
      (attribute.values || []).map((v) => ({
        id: v.id,
        value: v.value,
        hex_color: v.hex_color ?? null,
      }))
    );
    this.attributeForm.reset({ name: attribute.name });
    this.valuesFormArray.clear();
    this.newValueColors.set([]);
    this.addValueField(false);
    this.isModalOpen.set(true);
  }

  closeModal(): void {
    this.isModalOpen.set(false);
    this.isEditMode.set(false);
    this.selectedAttributeId.set(null);
    this.existingValues.set([]);
    this.attributeForm.reset();
    this.valuesFormArray.clear();
    this.newValueColors.set([]);
    this.addValueField();
  }

  addValueField(required = true): void {
    const validators = required ? [Validators.required] : [];
    this.valuesFormArray.push(this.fb.control('', validators));
    this.newValueColors.update((colors) => [...colors, null]);
  }

  removeValueField(index: number): void {
    if (this.valuesFormArray.length > 1) {
      this.valuesFormArray.removeAt(index);
      this.newValueColors.update((colors) => colors.filter((_, i) => i !== index));
    }
  }

  isColorAttribute(): boolean {
    const name = String(this.attributeForm.get('name')?.value || '').trim().toLowerCase();
    if (/\b(color|colores|tono|tonos)\b/.test(name)) {
      return true;
    }
    return this.existingValues().some((v) => Boolean(v.hex_color));
  }

  setNewValueColor(index: number, color: string | null): void {
    this.newValueColors.update((colors) => colors.map((c, i) => (i === index ? color : c)));
  }

  setExistingValueColor(valueName: string, color: string | null): void {
    this.existingValues.update((list) =>
      list.map((item) => (item.value === valueName ? { ...item, hex_color: color } : item))
    );
  }

  onSubmit(): void {
    if (this.attributeForm.invalid) {
      this.attributeForm.markAllAsTouched();
      return;
    }

    const formValue = this.attributeForm.value;
    const rawValues: string[] = formValue.values || [];
    const newColors = this.newValueColors();
    const valuesArray: string[] = [];
    const valueColors: Record<string, string | null> = {};

    for (const item of this.existingValues()) {
      valueColors[item.value] = item.hex_color;
    }

    rawValues.forEach((raw: string, idx: number) => {
      const trimmed = (raw || '').trim();
      if (trimmed.length > 0) {
        valuesArray.push(trimmed);
        if (newColors[idx]) {
          valueColors[trimmed] = newColors[idx];
        }
      }
    });

    const hasColors = Object.keys(valueColors).length > 0;

    if (this.isEditMode()) {
      const attributeId = this.selectedAttributeId();
      if (!attributeId) return;

      const payload: UpdateAttributePayload = {
        name: formValue.name,
        values: valuesArray,
        ...(hasColors ? { value_colors: valueColors } : {}),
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
        ...(hasColors ? { value_colors: valueColors } : {}),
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