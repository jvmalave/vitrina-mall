import { Routes } from '@angular/router';
import { SaasDashboardComponent } from './components/dashboard/saas-dashboard.component';
import { CommunitiesProvisioningComponent } from './components/communities-provisioning/communities-provisioning.component';
import { TenantLifecycleComponent } from './components/lifecycle/tenant-lifecycle.component';
import { ForensicAuditComponent } from './components/forensic-audit/forensic-audit.component';
import { ExchangeRateGovernanceComponent } from './components/exchange-rate-governance/exchange-rate-governance.component';
import { TaxRateGovernanceComponent } from './components/tax-rate-governance/tax-rate-governance.component';
import { AiGovernanceComponent } from './components/ai-governance/ai-governance.component';

/**
 * Definición de Rutas de la Consola Central SuperAdmin
 */
export const appRoutes: Routes = [
  {
    path: '',
    pathMatch: 'full',
    redirectTo: 'dashboard',
  },
  {
    path: 'dashboard',
    component: SaasDashboardComponent,
    title: 'Dashboard Ejecutivo SaaS · Vitrina Mall',
  },
  {
    path: 'provisioning',
    component: CommunitiesProvisioningComponent,
    title: 'Gobernanza Bi-Nivel & Aprovisionamiento · Vitrina Mall',
  },
  {
    path: 'lifecycle',
    component: TenantLifecycleComponent,
    title: 'Ciclo de Vida y Suscripciones · Vitrina Mall',
  },
  {
    path: 'tax-rates',
    component: TaxRateGovernanceComponent,
    title: 'Gobernanza Tributaria IVA · Vitrina Mall',
  },
  {
    path: 'exchange-rates',
    component: ExchangeRateGovernanceComponent,
    title: 'Gobernanza Cambiaria BCV · Vitrina Mall',
  },
  {
    path: 'ai-governance',
    component: AiGovernanceComponent,
    title: 'Gobernanza Créditos IA · Vitrina Mall',
  },
  {
    path: 'forensic-audit',
    component: ForensicAuditComponent,
    title: 'Visor Forense WORM & Hash Chaining · Vitrina Mall',
  },
  {
    path: '**',
    redirectTo: 'dashboard',
  },
];
