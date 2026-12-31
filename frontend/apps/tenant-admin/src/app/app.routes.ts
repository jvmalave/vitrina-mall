import { Route } from '@angular/router';
import { authGuard } from './core/guards/auth.guard';
import { roleGuard } from './core/guards/role.guard';

export const routes: Route[] = [
  // Ruta pública: Login
  {
    path: 'login',
    loadComponent: () =>
      import('./features/auth/login/login.component').then((m) => m.LoginComponent),
  },

  // Ruta pública de contingencia: 403 Forbidden
  {
    path: 'forbidden',
    loadComponent: () =>
      import('./features/forbidden/forbidden.component').then((m) => m.ForbiddenComponent),
  },

  // Rutas operativas protegidas: Catálogo e Inventario (owner, manager, staff)
  {
    path: 'products',
    canActivate: [authGuard, roleGuard],
    data: { roles: ['owner', 'manager', 'staff'] },
    children: [
      {
        path: '',
        loadComponent: () =>
          import('./features/products/product-list/product-list.component').then(
            (m) => m.ProductListComponent
          ),
      },
      {
        path: 'create',
        loadComponent: () =>
          import('./features/products/product-form/product-form.component').then(
            (m) => m.ProductFormComponent
          ),
      },
      {
        path: 'edit/:id',
        loadComponent: () =>
          import('./features/products/product-form/product-form.component').then(
            (m) => m.ProductFormComponent
          ),
      },
    ],
  },

  {
    path: 'categories',
    canActivate: [authGuard, roleGuard],
    data: { roles: ['owner', 'manager'] },
    loadComponent: () =>
      import('./features/categories/category-tree/category-tree.component').then(
        (m) => m.CategoryTreeComponent
      ),
  },

  {
    path: 'attributes',
    canActivate: [authGuard, roleGuard],
    data: { roles: ['owner', 'manager'] },
    loadComponent: () =>
      import(
        './features/attributes/attribute-dictionary/attribute-dictionary.component'
      ).then((m) => m.AttributeDictionaryComponent),
  },

  // Ruta administrativa restringida: Restringida a owner y manager (RN-E05-01.1)
  {
    path: 'settings',
    canActivate: [authGuard, roleGuard],
    data: { roles: ['owner', 'manager'] },
    loadComponent: () =>
      import('./features/settings/settings.component').then((m) => m.SettingsComponent),
  },

  // Ruta de gestión reactiva de inventario en lote (US-E05-02)
  {
    path: 'inventory',
    canActivate: [authGuard, roleGuard],
    data: { roles: ['owner', 'manager', 'staff'] },
    loadComponent: () =>
      import('./features/inventory/inventory.component').then(
        (m) => m.InventoryComponent
      ),
  },

  {
    path: 'purchasing',
    canActivate: [authGuard, roleGuard],
    data: { roles: ['owner', 'manager'] },
    loadComponent: () =>
      import('./features/purchasing/purchasing.component').then(
        (m) => m.PurchasingComponent
      ),
  },
  {
    path: 'ai-studio',
    canActivate: [authGuard, roleGuard],
    data: { roles: ['owner', 'manager'] },
    loadComponent: () =>
      import('./features/ai-studio/ai-studio.component').then(
        (m) => m.AiStudioComponent
      ),
  },
  // Ruta de gestión de métricas operativas y alertas de stock crítico (US-E05-03)
  {
    path: 'dashboard',
    canActivate: [authGuard, roleGuard],
    data: {roles: ['owner', 'manager']},
    loadComponent: () =>
      import('./features/dashboard/dashboard.component').then(m => m.DashboardComponent)
  },

  // Fragmento a incorporar dentro del arreglo de rutas protegidas de apps/tenant-admin:
  {
    path: 'coupons',
    canActivate: [authGuard, roleGuard],
    data: {
      roles: ['owner', 'manager'],
      breadcrumb: 'Promociones y Cupones',
    },
    loadComponent: () =>
      import('./features/coupons/coupon-form.component').then(
        (m) => m.CouponFormComponent
      ),
  },

  {
    path: 'flash-sales',
    loadComponent: () =>
      import('./features/flash-sales/flash-sales.component').then(
        (m) => m.FlashSalesComponent
      ),
    canActivate: [authGuard, roleGuard],
    data: { roles: ['owner', 'manager'] },
  },

  {
    path: 'pos',
    canActivate: [authGuard, roleGuard],
    data: { roles: ['owner', 'manager', 'staff'] },
    loadComponent: () =>
      import('./features/pos/pos.component').then((m) => m.PosComponent),
  },

  {
    path: 'customers',
    canActivate: [authGuard, roleGuard],
    data: { roles: ['owner', 'manager', 'staff'] },
    loadComponent: () =>
      import('./features/customers/customers.component').then((m) => m.CustomersComponent),
  },

  {
    path: 'orders',
    loadComponent: () =>
      import('./features/orders/orders-admin.component').then((m) => m.OrdersAdminComponent),
    canActivate: [authGuard, roleGuard],
    data: { roles: ['owner', 'manager'] },
  },

  // Bandeja Unificada de Comunicaciones: Q&A Público (Etapa 1) y Mensajería Privada (Etapa 2)
  {
    path: 'communications',
    loadComponent: () =>
      import('./features/communications/communications-inbox.component').then(
        (m) => m.CommunicationsInboxComponent
      ),
    canActivate: [authGuard, roleGuard],
    data: { roles: ['owner', 'manager', 'staff'] },
  },

  // Gestión de seguridad y contraseña propia (owner, manager, staff - US-E01-05)
  {
    path: 'security',
    canActivate: [authGuard, roleGuard],
    data: { roles: ['owner', 'manager', 'staff'] },
    loadComponent: () =>
      import('./features/auth/security/account-security.component').then(
        (m) => m.AccountSecurityComponent
      ),
  },

  // Redirección por defecto
  {
    path: '',
    pathMatch: 'full',
    redirectTo: 'products',
  },

  // Comodín
  {
    path: '**',
    redirectTo: 'products',
  },
];