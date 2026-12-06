import {
  ChangeDetectionStrategy,
  Component,
  OnInit,
  inject,
  signal,
} from '@angular/core';
import { CommonModule } from '@angular/common';
import {
  FormBuilder,
  FormGroup,
  ReactiveFormsModule,
  Validators,
} from '@angular/forms';
import Swal from 'sweetalert2';
import { SuperAdminApiService } from '../../services/superadmin-api.service';

@Component({
  selector: 'app-exchange-rate-governance',
  standalone: true,
  imports: [CommonModule, ReactiveFormsModule],
  templateUrl: './exchange-rate-governance.component.html',
  styleUrls: ['./exchange-rate-governance.component.scss'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ExchangeRateGovernanceComponent implements OnInit {
  private readonly fb = inject(FormBuilder);
  public readonly api = inject(SuperAdminApiService);

  public manualRateForm!: FormGroup;
  public readonly isSubmitting = signal<boolean>(false);
  public readonly isSyncing = signal<boolean>(false);
  public readonly showManualForm = signal<boolean>(true);

  ngOnInit(): void {
    const today = new Date().toISOString().slice(0, 10);

    this.manualRateForm = this.fb.group({
      rate_ves: [
        '',
        [
          Validators.required,
          Validators.pattern(/^\d{1,8}([.,]\d{1,4})?$/),
        ],
      ],
      operation_date: [today, [Validators.required]],
      value_date: [today, [Validators.required]],
    });

    this.refreshStatus();
  }

  public refreshStatus(): void {
    this.api.loadBcvExchangeRateStatus().subscribe({
      next: (res) => {
        if (res.data.active_alert) {
          this.showManualForm.set(true);
        }
        if (res.data.current_rate && !this.manualRateForm.get('rate_ves')?.value) {
          this.manualRateForm.patchValue({
            rate_ves: res.data.current_rate.rate_ves,
          });
        }
      },
      error: () => {
        // Manejado silenciosamente en estado inicial
      },
    });
  }

  public toggleManualForm(): void {
    this.showManualForm.update((v) => !v);
  }

  public onTriggerAutoSync(): void {
    this.isSyncing.set(true);
    this.api.triggerBcvAutoSync().subscribe({
      next: (res) => {
        this.isSyncing.set(false);
        Swal.fire({
          icon: 'success',
          title: 'Sincronización BCV Exitosa',
          text: res.message || 'Tasa oficial actualizada desde el portal del BCV.',
        });
      },
      error: (err) => {
        this.isSyncing.set(false);
        this.refreshStatus();
        const msg =
          err?.error?.message ||
          'El portal del BCV no respondió o cambió su estructura. Utilice la carga manual de contingencia.';
        Swal.fire({
          icon: 'error',
          title: 'Fallo en Escaneo Automático BCV',
          text: msg,
        });
      },
    });
  }

  public onSubmitManualRate(): void {
    if (this.manualRateForm.invalid) {
      this.manualRateForm.markAllAsTouched();
      Swal.fire({
        icon: 'warning',
        title: 'Datos Inválidos',
        text: 'Verifique que la tasa BCV sea un número positivo de hasta 4 decimales (ej. 914.0218) y las fechas sean válidas.',
      });
      return;
    }

    const raw = this.manualRateForm.value;
    const normalizedRate = String(raw.rate_ves).replace(',', '.').trim();

    this.isSubmitting.set(true);
    this.api
      .saveManualBcvRate({
        rate_ves: normalizedRate,
        operation_date: raw.operation_date,
        value_date: raw.value_date,
      })
      .subscribe({
        next: (res) => {
          this.isSubmitting.set(false);
          Swal.fire({
            icon: 'success',
            title: 'Tasa Oficial BCV Actualizada',
            text:
              res.message ||
              'La tasa de contingencia fue registrada, la caché Redis invalidada y la alerta resuelta.',
          });
        },
        error: (err) => {
          this.isSubmitting.set(false);
          const errorMsg =
            err?.error?.message ||
            'No se pudo registrar la tasa oficial BCV de contingencia.';
          Swal.fire({
            icon: 'error',
            title: 'Error de Registro',
            text: errorMsg,
          });
        },
      });
  }
}
