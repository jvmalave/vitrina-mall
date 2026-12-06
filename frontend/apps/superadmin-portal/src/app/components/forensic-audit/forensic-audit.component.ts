import { Component, OnInit, inject, signal, computed } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { SuperAdminApiService } from '../../services/superadmin-api.service';
import { NotificationService } from '../../core/services/notification.service';
import { AuditTrailLogItem } from '../../models/superadmin.models';

/**
 * Semilla Génesis de 64 ceros hexadecimales definida en US-E03-02
 */
export const GENESIS_HASH_SEED =
  '0000000000000000000000000000000000000000000000000000000000000000';

/**
 * Componente Standalone: Visor Forense WORM y Verificador de Cadena Criptográfica HMAC-SHA256
 * Cubre las Historias de Usuario US-E03-01 y US-E03-02.
 *
 * Cumple con el Principio de Responsabilidad Única (SRP - SOLID) separando:
 * - Lógica reactiva, serialización canónica visual y verificación de cadena: forensic-audit.component.ts
 * - Estructura de presentación: forensic-audit.component.html
 * - Estilos encapsulados: forensic-audit.component.scss
 * - Notificaciones institucionales delegadas a NotificationService
 */
@Component({
  selector: 'vitrina-sa-forensic-audit',
  standalone: true,
  imports: [CommonModule, FormsModule],
  templateUrl: './forensic-audit.component.html',
  styleUrl: './forensic-audit.component.scss',
})
export class ForensicAuditComponent implements OnInit {
  private readonly apiService = inject(SuperAdminApiService);
  private readonly notificationService = inject(NotificationService);

  // Signals globales expuestos desde el servicio central
  readonly auditLogs = this.apiService.auditLogsSignal;
  readonly verificationResult = this.apiService.verificationResultSignal;

  // Signals locales para filtros e inspección de JSONB
  readonly searchQuerySignal = signal<string>('');
  readonly selectedActionSignal = signal<string>('');
  readonly selectedTenantUuidSignal = signal<string>('');
  readonly selectedLogSignal = signal<AuditTrailLogItem | null>(null);
  readonly isLoadingLogs = signal<boolean>(false);
  readonly isVerifyingChain = signal<boolean>(false);

  // Computed Signal que filtra reactivamente los registros de auditoría en memoria
  readonly filteredLogs = computed(() => {
    const logs = this.auditLogs();
    const query = this.searchQuerySignal().toLowerCase().trim();
    const action = this.selectedActionSignal();
    const tenantUuid = this.selectedTenantUuidSignal().toLowerCase().trim();

    return logs.filter((item) => {
      const matchesAction = !action || item.action === action;
      const matchesTenant =
        !tenantUuid || (item.tenant_id ?? '').toLowerCase().includes(tenantUuid);
      const matchesQuery =
        !query ||
        item.id.toLowerCase().includes(query) ||
        item.entity_type.toLowerCase().includes(query) ||
        (item.entity_id ?? '').toLowerCase().includes(query) ||
        (item.ip_address ?? '').toLowerCase().includes(query) ||
        item.entry_hash.toLowerCase().includes(query);

      return matchesAction && matchesTenant && matchesQuery;
    });
  });

  ngOnInit(): void {
    this.reloadAuditLogs();
  }

  /**
   * Consulta GET /api/v1/saas/audit/logs
   */
  reloadAuditLogs(): void {
    this.isLoadingLogs.set(true);
    const action = this.selectedActionSignal() || undefined;
    const tenantUuid = this.selectedTenantUuidSignal().trim() || undefined;

    this.apiService.loadAuditLogs(action, tenantUuid).subscribe({
      next: (res) => {
        this.isLoadingLogs.set(false);
        if (res.data.length > 0 && !this.selectedLogSignal()) {
          this.selectedLogSignal.set(res.data[0]);
        }
      },
      error: () => {
        this.isLoadingLogs.set(false);
      },
    });
  }

  /**
   * Ejecuta POST /api/v1/saas/audit/verify-chain (US-E03-02)
   * Recorre secuencialmente la tabla audit.trail_logs validando cada firma HMAC-SHA256.
   */
  onVerifyChainIntegrity(): void {
    this.isVerifyingChain.set(true);

    this.apiService.verifyForensicChain().subscribe({
      next: (res) => {
        this.isVerifyingChain.set(false);
        const result = res.data;

        if (result.is_intact) {
          this.notificationService.success(
            'Cadena Criptográfica 100% Íntegra',
            `Se verificaron matemáticamente ${result.total_verified} registros WORM sin discrepancias de hash.`
          );
        } else {
          this.notificationService.error(
            '¡Ruptura Criptográfica Detectada!',
            `El registro ${result.compromised_id} presenta adulteración o discontinuidad en su firma HMAC-SHA256.`
          );
        }
      },
      error: (err) => {
        this.isVerifyingChain.set(false);
        const msg =
          err?.error?.message ||
          err?.error?.error ||
          'Fallo al ejecutar la verificación criptográfica de la cadena WORM.';
        this.notificationService.error('Alerta Forense', msg);
      },
    });
  }

  onSearchQueryChange(val: string): void {
    this.searchQuerySignal.set(val);
  }

  onActionFilterChange(action: string): void {
    this.selectedActionSignal.set(action);
  }

  onTenantFilterChange(tenantUuid: string): void {
    this.selectedTenantUuidSignal.set(tenantUuid);
  }

  applyServerFilters(): void {
    this.reloadAuditLogs();
  }

  resetFilters(): void {
    this.searchQuerySignal.set('');
    this.selectedActionSignal.set('');
    this.selectedTenantUuidSignal.set('');
    this.reloadAuditLogs();
  }

  onSelectLogForInspection(log: AuditTrailLogItem): void {
    this.selectedLogSignal.set(log);
  }

  closeInspector(): void {
    this.selectedLogSignal.set(null);
  }

  isGenesisHash(hash: string): boolean {
    return hash === GENESIS_HASH_SEED;
  }

  shortHash(value: string | null | undefined): string {
    if (!value) {
      return 'N/A';
    }
    if (value.length <= 16) {
      return value;
    }
    return `${value.slice(0, 8)}…${value.slice(-6)}`;
  }

  formatEntityName(entityType: string): string {
    if (!entityType) {
      return 'Sistema';
    }
    const parts = entityType.split('\\');
    return parts[parts.length - 1];
  }

  resolveActionBadgeClass(action: string): string {
    const upper = (action || '').toUpperCase();
    if (
      upper.includes('SUSPEND') ||
      upper.includes('DELETE') ||
      upper.includes('FAILED') ||
      upper.includes('BREACH')
    ) {
      return 'badge-suspended';
    }
    if (upper.includes('UPDATE')) {
      return 'badge-past-due';
    }
    return 'badge-active';
  }

  /**
   * Formatea objetos JSONB ordenando recursivamente sus claves A-Z (RN-E03-02.1)
   */
  formatCanonicalJson(state: Record<string, unknown> | null | undefined): string {
    if (!state || Object.keys(state).length === 0) {
      return '// Sin estado registrado (null)';
    }
    const sorted = this.sortKeysRecursively(state);
    return JSON.stringify(sorted, null, 2);
  }

  private sortKeysRecursively(obj: unknown): unknown {
    if (Array.isArray(obj)) {
      return obj.map((item) => this.sortKeysRecursively(item));
    }
    if (obj !== null && typeof obj === 'object') {
      const record = obj as Record<string, unknown>;
      return Object.keys(record)
        .sort()
        .reduce<Record<string, unknown>>((acc, key) => {
          acc[key] = this.sortKeysRecursively(record[key]);
          return acc;
        }, {});
    }
    return obj;
  }
}
