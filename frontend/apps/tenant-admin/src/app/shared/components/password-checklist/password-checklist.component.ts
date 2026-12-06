import { Component, computed, input } from '@angular/core';
import { CommonModule } from '@angular/common';

export interface PasswordRuleStatus {
  validLength: boolean;
  onlyAllowedChars: boolean;
  hasUppercase: boolean;
  hasLowercase: boolean;
  hasNumber: boolean;
  hasAllowedSpecial: boolean;
  isComplete: boolean;
}

export function evaluatePasswordPolicy(password: string): PasswordRuleStatus {
  const validLength = password.length >= 6 && password.length <= 10;
  const onlyAllowedChars = password.length > 0 && /^[A-Za-z0-9*._-]+$/.test(password);
  const hasUppercase = /[A-Z]/.test(password);
  const hasLowercase = /[a-z]/.test(password);
  const hasNumber = /[0-9]/.test(password);
  const hasAllowedSpecial = /[*._-]/.test(password);

  return {
    validLength,
    onlyAllowedChars,
    hasUppercase,
    hasLowercase,
    hasNumber,
    hasAllowedSpecial,
    isComplete:
      validLength &&
      onlyAllowedChars &&
      hasUppercase &&
      hasLowercase &&
      hasNumber &&
      hasAllowedSpecial,
  };
}

@Component({
  selector: 'app-password-checklist',
  standalone: true,
  imports: [CommonModule],
  template: `
    <div class="p-3 rounded-3 bg-light border small">
      <div class="fw-semibold text-dark mb-2">Requisitos de seguridad de la contraseña:</div>
      <ul class="list-unstyled mb-0 d-flex flex-column gap-1">
        <li [class.text-success]="status().validLength" [class.text-muted]="!status().validLength">
          <span class="me-1">{{ status().validLength ? '✅' : '○' }}</span>
          Longitud estricta de <strong>6 a 10 caracteres</strong> ({{ password().length }}/10)
        </li>
        <li [class.text-success]="status().hasUppercase" [class.text-muted]="!status().hasUppercase">
          <span class="me-1">{{ status().hasUppercase ? '✅' : '○' }}</span>
          Al menos una letra <strong>mayúscula (A-Z)</strong>
        </li>
        <li [class.text-success]="status().hasLowercase" [class.text-muted]="!status().hasLowercase">
          <span class="me-1">{{ status().hasLowercase ? '✅' : '○' }}</span>
          Al menos una letra <strong>minúscula (a-z)</strong>
        </li>
        <li [class.text-success]="status().hasNumber" [class.text-muted]="!status().hasNumber">
          <span class="me-1">{{ status().hasNumber ? '✅' : '○' }}</span>
          Al menos un <strong>número (0-9)</strong>
        </li>
        <li
          [class.text-success]="status().hasAllowedSpecial && status().onlyAllowedChars"
          [class.text-danger]="password().length > 0 && !status().onlyAllowedChars"
          [class.text-muted]="password().length === 0 || (!status().hasAllowedSpecial && status().onlyAllowedChars)"
        >
          <span class="me-1">{{ status().hasAllowedSpecial && status().onlyAllowedChars ? '✅' : '○' }}</span>
          Al menos un símbolo permitido: <code>*</code>, <code>.</code>, <code>_</code> o <code>-</code> (sin otros símbolos)
        </li>
      </ul>
    </div>
  `,
})
export class PasswordChecklistComponent {
  readonly password = input.required<string>();
  readonly status = computed(() => evaluatePasswordPolicy(this.password()));
}
