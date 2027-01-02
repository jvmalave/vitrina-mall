import { Route } from '@angular/router';

export const appRoutes: Route[] = [
  {
    path: '',
    pathMatch: 'full',
    loadComponent: () =>
      import('./components/product-grid/product-grid.component').then(
        (m) => m.ProductGridComponent
      ),
  },
  {
    path: 'p/:slug',
    loadComponent: () =>
      import('./components/product-detail/product-detail.component').then(
        (m) => m.ProductDetailComponent
      ),
  },
  {
    path: 'products/:slug',
    loadComponent: () =>
      import('./components/product-detail/product-detail.component').then(
        (m) => m.ProductDetailComponent
      ),
  },
  {
    path: 'messages',
    loadComponent: () =>
      import('./components/customer-messages/customer-messages.component').then(
        (m) => m.CustomerMessagesComponent
      ),
  },
  {
    path: 'messages/:conversationId',
    loadComponent: () =>
      import('./components/customer-messages/customer-messages.component').then(
        (m) => m.CustomerMessagesComponent
      ),
  },
  {
    path: 'credit-approval/:token',
    loadComponent: () =>
      import('./components/credit-approval/credit-approval.component').then(
        (m) => m.CreditApprovalComponent
      ),
  },
  {
    path: 'checkout',
    loadComponent: () =>
      import('./components/checkout/checkout.component').then((m) => m.CheckoutComponent),
  },
  {
    path: '**',
    redirectTo: '',
  },
];
