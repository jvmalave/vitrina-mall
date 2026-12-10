import { Component, OnInit, inject, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { SuperAdminApiService } from '../../services/superadmin-api.service';
import { NotificationService } from '../../core/services/notification.service';
import { TaxRateItem } from '../../models/superadmin.models';

@Component({
  selector: 'app-tax-rate-governance',
  standalone: true,
  imports: [CommonModule, FormsModule],
  templateUrl: './tax-rate-governance.component.html',
})
export class TaxRateGovernanceComponent implements OnInit {
  readonly api = inject(SuperAdminApiService);
  private readonly notify = inject(NotificationService);

  readonly isLoading = signal<boolean>(false);
  readonly isSubmitting = signal<boolean>(false);

  // Formulario de creación de nueva alícuota
  newCode = '';
  newName = '';
  newRate: number | null = null;
  newIsDefault = false;
  newEffectiveFrom = new Date().toISOString().slice(0, 10);

  // Modal / Edición de reforma legal
  readonly editingRate = signal<TaxRateItem | null>(null);
  editName = '';
  editRate = 0;
  editIsDefault = false;
  editEffectiveFrom = '';
  propagateToTenants = true;

  ngOnInit(): void {
    this.refreshRates();
  }

  refreshRates(): void {
    this.isLoading.set(true);
    this.api.loadTaxRates().subscribe({
      next: () => this.isLoading.set(false),
      error: (err) => {
        this.isLoading.set(false);
        this.notify.error('Error de Catálogo', err?.error?.message || 'No se pudo cargar el catálogo tributario.');
      },
    });
  }

  onCreateRate(): void {
    if (!this.newCode.trim() || !this.newName.trim() || this.newRate === null || this.newRate < 0 || this.newRate > 100) {
      this.notify.warning('Datos Incompletos', 'Complete código, nombre y un porcentaje válido entre 0% y 100%.');
      return;
    }

    this.isSubmitting.set(true);
    this.api
      .createTaxRate({
        code: this.newCode.trim().toUpperCase(),
        name: this.newName.trim(),
        rate: Number(this.newRate),
        is_default: this.newIsDefault,
        effective_from: this.newEffectiveFrom,
      })
      .subscribe({
        next: (res) => {
          this.isSubmitting.set(false);
          this.notify.success('Alícuota Publicada', res.message || 'Alícuota creada exitosamente.');
          this.newCode = '';
          this.newName = '';
          this.newRate = null;
          this.newIsDefault = false;
          this.refreshRates();
        },
        error: (err) => {
          this.isSubmitting.set(false);
          this.notify.error('Error de Registro', err?.error?.message || 'Error al registrar la alícuota.');
        },
      });
  }

  openEditModal(item: TaxRateItem): void {
    this.editingRate.set(item);
    this.editName = item.name;
    this.editRate = parseFloat(item.rate);
    this.editIsDefault = item.is_default;
    this.editEffectiveFrom = item.effective_from;
    this.propagateToTenants = true;
  }

  closeEditModal(): void {
    this.editingRate.set(null);
  }

  onSaveEdit(): void {
    const target = this.editingRate();
    if (!target) return;

    this.isSubmitting.set(true);
    this.api
      .updateTaxRate(target.id, {
        name: this.editName.trim(),
        rate: Number(this.editRate),
        is_default: this.editIsDefault,
        effective_from: this.editEffectiveFrom,
        propagate_to_tenants: this.propagateToTenants,
      })
      .subscribe({
        next: (res) => {
          this.isSubmitting.set(false);
          const prop = res.data.propagation;
          const detail =
            prop && (prop.tenants_updated > 0 || prop.products_updated > 0)
              ? ` (Propagado a ${prop.tenants_updated} tiendas y ${prop.products_updated} productos)`
              : '';
          this.notify.success('Reforma Aplicada', (res.message || 'Alícuota actualizada.') + detail);
          this.closeEditModal();
          this.refreshRates();
        },
        error: (err) => {
          this.isSubmitting.set(false);
          this.notify.error('Error al Actualizar', err?.error?.message || 'No se pudo actualizar la alícuota.');
        },
      });
  }

  onToggleStatus(item: TaxRateItem): void {
    const nextState = !item.is_active;
    this.api.toggleTaxRateStatus(item.id, nextState).subscribe({
      next: (res) => {
        this.notify.success('Estado Actualizado', res.message || 'Estado tributario actualizado.');
        this.refreshRates();
      },
      error: (err) => {
        this.notify.error('Operación No Permitida', err?.error?.message || 'No se puede cambiar el estado de esta alícuota.');
      },
    });
  }
}
