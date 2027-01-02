<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Admin\AiStudioAdminController;
use App\Http\Controllers\Api\V1\Admin\PurchasingAdminController;
use App\Http\Controllers\Api\V1\SaaS\AiGovernanceAdminController;
use App\Http\Controllers\Api\V1\AttributeController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CartController;
use App\Http\Controllers\Api\V1\CartCouponController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\CheckoutController;

use App\Http\Controllers\Api\V1\CouponAdminController;
use App\Http\Controllers\Api\V1\FlashSaleAdminController;
use App\Http\Controllers\Api\V1\InventoryBatchController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ProductImageController;
use App\Http\Controllers\Api\V1\StorefrontCatalogController;
use App\Http\Controllers\Api\V1\TenantDashboardController;
use App\Http\Controllers\Api\V1\PwaManifestController;
use App\Http\Controllers\Api\V1\TenantSettingsController;
use App\Http\Controllers\Api\V1\OrderAdminController;
use App\Http\Controllers\Api\V1\PaymentWebhookController;
use App\Http\Controllers\Api\V1\SaaS\TenantProvisioningController;
use App\Http\Controllers\Api\V1\SaaS\TenantLifecycleController;
use App\Http\Controllers\Api\V1\SaaS\SaaSAnalyticsController;
use App\Http\Controllers\Api\V1\SaaS\ForensicAuditController;
use App\Http\Controllers\Api\V1\SaaS\ExchangeRateAdminController;
use App\Http\Controllers\Api\V1\SaaS\TaxRateAdminController;

use App\Http\Controllers\Api\V1\Admin\PushSubscriptionController;
use App\Http\Controllers\Api\V1\WebAuthnController;
use Illuminate\Support\Facades\Route;

Route::middleware(['tenant', 'tenant.rate_limit'])->prefix('v1')->group(function () {

    // ------------------------------------------------------------------------
    // Autenticación Desacoplada y Sesión (US-E01-04)
    // ------------------------------------------------------------------------
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::post('/auth/register', [AuthController::class, 'register']);
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/customer-logout', [AuthController::class, 'customerLogout']);
    Route::get('/auth/admin/me', [AuthController::class, 'adminMe']);
    Route::post('/auth/admin/logout', [AuthController::class, 'adminLogout']);
    Route::post('/auth/webauthn/login/options', [WebAuthnController::class, 'loginOptions']);
    Route::post('/auth/webauthn/login/verify', [WebAuthnController::class, 'loginVerify']);
    Route::post('/auth/forgot-password/request-pin', [AuthController::class, 'requestForgotPasswordPin']);
    Route::post('/auth/forgot-password/reset', [AuthController::class, 'resetForgottenPassword']);

    // ------------------------------------------------------------------------
    // Configuración e Identidad Pública de la Tienda (US-S3-03)
    // ------------------------------------------------------------------------
    Route::get('/tenant/settings', [TenantSettingsController::class, 'show']);
    Route::get('/pwa/admin-manifest.webmanifest', [PwaManifestController::class, 'adminManifest'])
        ->name('api.v1.pwa.admin-manifest');

    // ------------------------------------------------------------------------
    // Catálogo Público para Storefront PWA (US-E04-02 / US-E06-02)
    // ------------------------------------------------------------------------
    // Rutas canónicas consumidas por CatalogClientService en Angular
    Route::get('/products', [StorefrontCatalogController::class, 'index'])
        ->name('api.v1.products.index');

    Route::get('/products/{idOrSlug}', [StorefrontCatalogController::class, 'show'])
        ->name('api.v1.products.show');

    // Preguntas y Respuestas Públicas (Q&A) por producto (Etapa 1 - Módulo Híbrido)
    Route::get('/products/{idOrSlug}/questions', [\App\Http\Controllers\Api\V1\ProductQuestionPublicController::class, 'index'])
        ->name('api.v1.products.questions.index');
    Route::post('/products/{idOrSlug}/questions', [\App\Http\Controllers\Api\V1\ProductQuestionPublicController::class, 'store'])
        ->middleware(\App\Http\Middleware\EnsureCustomerAuthenticated::class)
        ->name('api.v1.products.questions.store');

    // Mensajería Privada Contextual del Comprador (Etapa 2 - Módulo Híbrido, cookie HttpOnly vitrina_customer_jwt)
    Route::middleware([\App\Http\Middleware\EnsureCustomerAuthenticated::class])
        ->prefix('conversations')
        ->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\V1\PrivateConversationPublicController::class, 'index'])
                ->name('api.v1.conversations.index');
            Route::get('/unread-count', [\App\Http\Controllers\Api\V1\PrivateConversationPublicController::class, 'unreadCount'])
                ->name('api.v1.conversations.unread-count');
            Route::post('/start', [\App\Http\Controllers\Api\V1\PrivateConversationPublicController::class, 'start'])
                ->name('api.v1.conversations.start');
            Route::get('/{id}/messages', [\App\Http\Controllers\Api\V1\PrivateConversationPublicController::class, 'messages'])
                ->name('api.v1.conversations.messages.index');
            Route::post('/{id}/messages', [\App\Http\Controllers\Api\V1\PrivateConversationPublicController::class, 'storeMessage'])
                ->name('api.v1.conversations.messages.store');
            Route::patch('/{id}/read', [\App\Http\Controllers\Api\V1\PrivateConversationPublicController::class, 'markRead'])
                ->name('api.v1.conversations.read');
            Route::get('/{id}/messages/{messageId}/attachment', [\App\Http\Controllers\Api\V1\PrivateConversationPublicController::class, 'attachment'])
                ->name('api.v1.conversations.messages.attachment');
        });

    // Alias canónico /catalog/products para compatibilidad con la especificación original
    Route::get('/catalog/products', [StorefrontCatalogController::class, 'index'])
        ->name('api.v1.catalog.products.index');

    Route::get('/catalog/products/{idOrSlug}', [StorefrontCatalogController::class, 'show'])
        ->name('api.v1.catalog.products.show');

    // ------------------------------------------------------------------------
    // Carrito de Compras Asíncrono para Invitados en Redis (US-E06-03 / US-E07-02)
    // ------------------------------------------------------------------------
    Route::prefix('cart')->group(function () {
        Route::get('/', [CartController::class, 'getSummary'])->name('cart.summary');
        Route::post('/items', [CartController::class, 'addItem'])->name('cart.items.add');
        Route::patch('/items/{variantId}', [CartController::class, 'updateItemQuantity'])->name('cart.items.update');
        Route::delete('/items/{variantId}', [CartController::class, 'removeItem'])->name('cart.items.remove');
        Route::delete('/', [CartController::class, 'clear'])->name('cart.clear');

        // Aplicación y desglose financiero de cupones con aritmética bcmath (US-E07-02)
        Route::post('/apply-coupon', [CartCouponController::class, 'apply'])->name('cart.apply-coupon');
    });

    // ------------------------------------------------------------------------
    // Checkout Transaccional y Creación de Órdenes (US-E08-01 - Modalidades Pro y Single)
    // ------------------------------------------------------------------------
    Route::prefix('checkout')->group(function () {
        Route::get('/payment-methods', [CheckoutController::class, 'paymentMethods']);
        Route::post('/orders', [CheckoutController::class, 'store'])->name('api.v1.checkout.orders.store');
        Route::get('/credit-applications/{token}', [\App\Http\Controllers\Api\V1\CreditApplicationPublicController::class, 'show'])->name('api.v1.checkout.credit-applications.show');
        Route::post('/credit-applications/{token}/down-payment', [\App\Http\Controllers\Api\V1\CreditApplicationPublicController::class, 'submitDownPayment'])->name('api.v1.checkout.credit-applications.down-payment');
    });

    // ------------------------------------------------------------------------
    // Módulo de Webhooks de Pago Criptográficos (US-E08-02 - Modalidad Pro)
    // ------------------------------------------------------------------------
    Route::post('/webhooks/{gateway}', [PaymentWebhookController::class, 'handle'])
        ->name('api.v1.webhooks.handle');

    // ------------------------------------------------------------------------
    // Módulo Administrativo de Órdenes y Validación Manual (US-E08-02 - Single)
    // ------------------------------------------------------------------------

    Route::prefix('admin/orders')->group(function () {
        Route::get('/', [OrderAdminController::class, 'index'])->name('api.v1.admin.orders.index');
        Route::get('/{id}', [OrderAdminController::class, 'show'])->name('api.v1.admin.orders.show');
        Route::get('/{id}/receipt', [OrderAdminController::class, 'receipt'])->name('api.v1.admin.orders.receipt');
        Route::patch('/{id}/verify-payment', [OrderAdminController::class, 'verifyPayment'])->name('api.v1.admin.orders.verify-payment');
    });

    // ------------------------------------------------------------------------
    // Rutas Administrativas Públicas / Semi-protegidas
    // ------------------------------------------------------------------------
    Route::prefix('admin/coupons')->group(function () {
        Route::get('/', [CouponAdminController::class, 'index'])->name('api.v1.admin.coupons.index');
        Route::post('/', [CouponAdminController::class, 'store'])->name('api.v1.admin.coupons.store');
        Route::post('/bulk-revoke', [CouponAdminController::class, 'bulkRevoke'])->name('api.v1.admin.coupons.bulk-revoke');
        Route::patch('/{coupon}/toggle', [CouponAdminController::class, 'toggle'])->name('api.v1.admin.coupons.toggle');
    });

    // ------------------------------------------------------------------------
    // Perímetro Protegido por JWT (Guardia Multi-Tenant: tenant.auth)
    // ------------------------------------------------------------------------
    Route::middleware(['tenant.auth'])->group(function () {

        // Ciclo de vida y seguridad de contraseñas (US-E01-05)
        Route::post('auth/force-change-password', [AuthController::class, 'forceChangePassword']);

        // Notificaciones Push PWA (Web Push VAPID)
        Route::prefix('admin/push')->group(function () {
            Route::get('/vapid-public-key', [PushSubscriptionController::class, 'publicKey']);
            Route::get('/status', [PushSubscriptionController::class, 'status']);
            Route::post('/subscribe', [PushSubscriptionController::class, 'subscribe']);
            Route::post('/unsubscribe', [PushSubscriptionController::class, 'unsubscribe']);
            Route::post('/test', [PushSubscriptionController::class, 'sendTest']);
        });
        Route::post('auth/password/request-pin', [AuthController::class, 'requestPasswordPin']);
        Route::post('auth/password/change', [AuthController::class, 'changePasswordWithPin']);
        Route::post('auth/logout', [AuthController::class, 'logout']);

        // Autenticación Biométrica WebAuthn / Passkeys
        Route::prefix('auth/webauthn')->group(function () {
            Route::get('/credentials', [WebAuthnController::class, 'listCredentials']);
            Route::post('/register/options', [WebAuthnController::class, 'registerOptions']);
            Route::post('/register/verify', [WebAuthnController::class, 'registerVerify']);
            Route::delete('/credentials/{id}', [WebAuthnController::class, 'deleteCredential']);
        });

        // Gestión taxonómica de categorías multinivel (US-E04-01)
        Route::get('categories', [CategoryController::class, 'index']);
        Route::post('categories', [CategoryController::class, 'store']);
        Route::put('categories/{id}', [CategoryController::class, 'update']);
        Route::delete('categories/{id}', [CategoryController::class, 'destroy']);

        // Diccionario de atributos y valores de variantes (US-E04-01)
        Route::get('attributes', [AttributeController::class, 'index']);
        Route::post('attributes', [AttributeController::class, 'store']);
        Route::put('attributes/{id}', [AttributeController::class, 'update']);
        Route::delete('attributes/{id}', [AttributeController::class, 'destroy']);

        // CRUD administrativo de productos base y variantes (Backoffice - US-E04-02)
        Route::apiResource('admin/products', ProductController::class)
            ->names('admin.products');

        // Rutas canónicas CU-E04-02 para creación, actualización y borrado autenticado en /api/v1/products
        Route::post('products', [ProductController::class, 'store'])->name('api.v1.products.store');
        Route::put('products/{product}', [ProductController::class, 'update'])->name('api.v1.products.update');
        Route::delete('products/{product}', [ProductController::class, 'destroy'])->name('api.v1.products.destroy');

        // Gestión multimedia y optimización WebP segregada (US-E04-03)
        Route::post('products/{productId}/images', [ProductImageController::class, 'store']);
        Route::delete('products/{productId}/images/{imageId}', [ProductImageController::class, 'destroy']);
        Route::patch('products/{productId}/images/{imageId}/default', [ProductImageController::class, 'setDefault']);
        Route::patch('products/{productId}/images/{imageId}/variant', [ProductImageController::class, 'updateVariant']);

        // Gestión reactiva de inventario en lote (US-E05-02)
        Route::get('admin/inventory', [InventoryBatchController::class, 'index'])->name('admin.inventory.index');
        Route::patch('admin/inventory', [InventoryBatchController::class, 'updateBatch'])->name('admin.inventory.update-batch');

        // Dashboard local de operaciones y alertas de stock bajo (US-E05-03)
        // Punto de Venta Rápido de Mostrador (POS Presencial)
        Route::post('admin/pos/coupons/eligible', [\App\Http\Controllers\Api\V1\PosOrderController::class, 'eligibleCoupons'])
            ->name('admin.pos.coupons.eligible');
        Route::post('admin/pos/coupons/validate', [\App\Http\Controllers\Api\V1\PosOrderController::class, 'validateCoupon'])
            ->name('admin.pos.coupons.validate');
        Route::post('admin/pos/orders', [\App\Http\Controllers\Api\V1\PosOrderController::class, 'store'])
            ->name('admin.pos.orders.store');
        Route::get('admin/pos/sessions/current', [\App\Http\Controllers\Api\V1\PosSessionController::class, 'current'])
            ->name('admin.pos.sessions.current');
        Route::get('admin/pos/sessions/history', [\App\Http\Controllers\Api\V1\PosSessionController::class, 'history'])
            ->name('admin.pos.sessions.history');
        Route::post('admin/pos/sessions/open', [\App\Http\Controllers\Api\V1\PosSessionController::class, 'open'])
            ->name('admin.pos.sessions.open');
        Route::post('admin/pos/sessions/{id}/close', [\App\Http\Controllers\Api\V1\PosSessionController::class, 'close'])
            ->name('admin.pos.sessions.close');

        // Bandeja Unificada de Comunicaciones: Preguntas y Respuestas Públicas (Etapa 1)
        Route::prefix('admin/questions')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\V1\ProductQuestionAdminController::class, 'index'])
                ->name('api.v1.admin.questions.index');
            Route::get('/pending-count', [\App\Http\Controllers\Api\V1\ProductQuestionAdminController::class, 'pendingCount'])
                ->name('api.v1.admin.questions.pending-count');
            Route::patch('/{id}/answer', [\App\Http\Controllers\Api\V1\ProductQuestionAdminController::class, 'answer'])
                ->name('api.v1.admin.questions.answer');
            Route::patch('/{id}/pin', [\App\Http\Controllers\Api\V1\ProductQuestionAdminController::class, 'togglePin'])
                ->name('api.v1.admin.questions.pin');
            Route::patch('/{id}/visibility', [\App\Http\Controllers\Api\V1\ProductQuestionAdminController::class, 'updateVisibility'])
                ->name('api.v1.admin.questions.visibility');
            Route::delete('/{id}', [\App\Http\Controllers\Api\V1\ProductQuestionAdminController::class, 'destroy'])
                ->name('api.v1.admin.questions.destroy');
        });

        // Bandeja Unificada de Comunicaciones: Mensajería Privada Contextual (Etapa 2)
        Route::prefix('admin/conversations')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\V1\PrivateConversationAdminController::class, 'index'])
                ->name('api.v1.admin.conversations.index');
            Route::get('/unread-summary', [\App\Http\Controllers\Api\V1\PrivateConversationAdminController::class, 'unreadSummary'])
                ->name('api.v1.admin.conversations.unread-summary');
            Route::get('/{id}/messages', [\App\Http\Controllers\Api\V1\PrivateConversationAdminController::class, 'messages'])
                ->name('api.v1.admin.conversations.messages.index');
            Route::post('/{id}/messages', [\App\Http\Controllers\Api\V1\PrivateConversationAdminController::class, 'storeMessage'])
                ->name('api.v1.admin.conversations.messages.store');
            Route::patch('/{id}/status', [\App\Http\Controllers\Api\V1\PrivateConversationAdminController::class, 'updateStatus'])
                ->name('api.v1.admin.conversations.status');
            Route::get('/{id}/messages/{messageId}/attachment', [\App\Http\Controllers\Api\V1\PrivateConversationAdminController::class, 'attachment'])
                ->name('api.v1.admin.conversations.messages.attachment');
        });

        // Asistente de Respuestas con IA (Etapa 3 - Plan Consolidado, Human-in-the-Loop)
        Route::get('admin/communications/ai-credits', [\App\Http\Controllers\Api\V1\CommunicationsAiAdminController::class, 'status'])
            ->name('api.v1.admin.communications.ai-credits');
        Route::post('admin/questions/{questionId}/ai-suggest', [\App\Http\Controllers\Api\V1\CommunicationsAiAdminController::class, 'suggestForQuestion'])
            ->name('api.v1.admin.questions.ai-suggest');
        Route::post('admin/conversations/{conversationId}/ai-suggest', [\App\Http\Controllers\Api\V1\CommunicationsAiAdminController::class, 'suggestForConversation'])
            ->name('api.v1.admin.conversations.ai-suggest');

        // Catálogo Configurable de Respuestas Rápidas por Comercio (Etapa 2 - Plan Crecimiento+)
        Route::prefix('admin/quick-replies')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\V1\QuickReplyTemplateAdminController::class, 'index'])
                ->name('api.v1.admin.quick-replies.index');
            Route::post('/', [\App\Http\Controllers\Api\V1\QuickReplyTemplateAdminController::class, 'store'])
                ->name('api.v1.admin.quick-replies.store');
            Route::put('/{id}', [\App\Http\Controllers\Api\V1\QuickReplyTemplateAdminController::class, 'update'])
                ->name('api.v1.admin.quick-replies.update');
            Route::delete('/{id}', [\App\Http\Controllers\Api\V1\QuickReplyTemplateAdminController::class, 'destroy'])
                ->name('api.v1.admin.quick-replies.destroy');
        });

        // Directorio de Clientes y Cuentas por Cobrar (Fiado / Crédito)
        Route::prefix('admin/credit-applications')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\V1\CreditApplicationAdminController::class, 'index'])->name('api.v1.admin.credit-applications.index');
        Route::post('/{id}/approve', [\App\Http\Controllers\Api\V1\CreditApplicationAdminController::class, 'approve'])->name('api.v1.admin.credit-applications.approve');
        Route::post('/{id}/reject', [\App\Http\Controllers\Api\V1\CreditApplicationAdminController::class, 'reject'])->name('api.v1.admin.credit-applications.reject');
    });

    Route::prefix('admin/customers')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\V1\CustomerAdminController::class, 'index']);
            Route::post('/', [\App\Http\Controllers\Api\V1\CustomerAdminController::class, 'store']);
            Route::post('/sync-orders', [\App\Http\Controllers\Api\V1\CustomerAdminController::class, 'syncFromOrders']);
            Route::post('/send-reminders', [\App\Http\Controllers\Api\V1\CustomerAdminController::class, 'runRemindersNow']);
            Route::post('/{id}/payments', [\App\Http\Controllers\Api\V1\CustomerAdminController::class, 'recordPayment']);
            Route::patch('/{id}/toggle-block', [\App\Http\Controllers\Api\V1\CustomerAdminController::class, 'toggleBlock']);
            Route::get('/{id}', [\App\Http\Controllers\Api\V1\CustomerAdminController::class, 'show']);
            Route::put('/{id}', [\App\Http\Controllers\Api\V1\CustomerAdminController::class, 'update']);
        });
        Route::get('admin/dashboard/summary', [TenantDashboardController::class, 'summary'])
            ->name('tenant.dashboard.summary');

        // Configuración comercial, fiscal, branding y métodos de pago por plan (US-S3-03 / CU-11)
        Route::get('admin/settings', [TenantSettingsController::class, 'adminShow'])
            ->name('tenant.settings.admin.show');
        Route::put('admin/settings', [TenantSettingsController::class, 'update'])
            ->name('tenant.settings.admin.update');
        Route::post('admin/settings/media', [TenantSettingsController::class, 'uploadMedia'])
            ->name('tenant.settings.admin.media');

        // Gestión de usuarios y roles del equipo de tienda (owner, manager, staff - RN-E05-01.1)
        Route::prefix('admin/users')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\V1\Admin\TenantUserController::class, 'index'])->name('tenant.users.admin.index');
            Route::post('/', [\App\Http\Controllers\Api\V1\Admin\TenantUserController::class, 'store'])->name('tenant.users.admin.store');
            Route::put('/{userId}', [\App\Http\Controllers\Api\V1\Admin\TenantUserController::class, 'update'])->name('tenant.users.admin.update');
            Route::patch('/{userId}/toggle-status', [\App\Http\Controllers\Api\V1\Admin\TenantUserController::class, 'toggleStatus'])->name('tenant.users.admin.toggle-status');
            Route::delete('/{userId}', [\App\Http\Controllers\Api\V1\Admin\TenantUserController::class, 'destroy'])->name('tenant.users.admin.destroy');
        });

        // Parametrización y gestión de Ventas Flash (US-E07-03)
        Route::prefix('admin/flash-sales')->group(function () {
            Route::get('/', [FlashSaleAdminController::class, 'index']);
            Route::get('/selector-products', [FlashSaleAdminController::class, 'selectorProducts']);
            Route::post('/', [FlashSaleAdminController::class, 'store']);
            Route::post('/batch', [FlashSaleAdminController::class, 'batch']);
            Route::post('/batch-revoke', [FlashSaleAdminController::class, 'batchRevoke']);
            Route::delete('/{variantId}', [FlashSaleAdminController::class, 'destroy']);
        });

        // Módulo de Compras, Proveedores y Cuentas por Pagar (v1.2.0)
        Route::prefix('admin/purchasing')->group(function () {
            Route::get('/overview', [PurchasingAdminController::class, 'overview']);
            Route::get('/suppliers', [PurchasingAdminController::class, 'suppliers']);
            Route::post('/suppliers', [PurchasingAdminController::class, 'storeSupplier']);
            Route::put('/suppliers/{supplierId}', [PurchasingAdminController::class, 'updateSupplier']);
            Route::get('/orders', [PurchasingAdminController::class, 'orders']);
            Route::post('/orders', [PurchasingAdminController::class, 'storeOrder']);
            Route::post('/orders/{orderId}/receive', [PurchasingAdminController::class, 'receiveOrder']);
            Route::post('/orders/{orderId}/notify-email', [PurchasingAdminController::class, 'notifyOrderEmail']);
            Route::get('/ledger', [PurchasingAdminController::class, 'ledger']);
            Route::post('/suppliers/{supplierId}/payments', [PurchasingAdminController::class, 'storePayment']);
        });
        // Módulo Vitrina AI Studio (v1.2.0)
        Route::prefix('admin/ai')->group(function () {
            Route::get('/credits-status', [AiStudioAdminController::class, 'creditsStatus']);
            Route::post('/generate-product-copy', [AiStudioAdminController::class, 'generateProductCopy']);
            Route::post('/analyze-business', [AiStudioAdminController::class, 'analyzeBusiness']);
        });
    });
});

// =========================================================================
// ÉPICA 2 & ÉPICA 3: GOBERNANZA GLOBAL SAAS (SUPERADMIN) & AUDITORÍA WORM
// =========================================================================
Route::prefix('v1/saas')->group(function (): void {
    Route::get('/communities', [TenantProvisioningController::class, 'communities']);
    Route::post('/communities', [TenantProvisioningController::class, 'storeCommunity']);
    Route::get('/tenants', [TenantProvisioningController::class, 'index']);
    Route::post('/tenants', [TenantProvisioningController::class, 'store']);
    Route::get('/plans', [TenantLifecycleController::class, 'plans']);
    Route::post('/tenants/{id}/suspend', [TenantLifecycleController::class, 'suspend']);
    Route::post('/tenants/{id}/reactivate', [TenantLifecycleController::class, 'reactivate']);
    Route::put('/communities/{id}', [TenantProvisioningController::class, 'updateCommunity']);
    Route::put('/tenants/{id}', [TenantProvisioningController::class, 'update']);
    Route::post('/tenants/{id}/subscription', [TenantLifecycleController::class, 'updateSubscription']);
    Route::get('/analytics/summary', [SaaSAnalyticsController::class, 'summary']);
    Route::get('/audit/logs', [ForensicAuditController::class, 'index']);
    Route::post('/audit/verify-chain', [ForensicAuditController::class, 'verifyChain']);
    Route::get('/exchange-rates/status', [ExchangeRateAdminController::class, 'status']);
    Route::post('/exchange-rates/manual', [ExchangeRateAdminController::class, 'storeManual']);
    Route::post('/exchange-rates/sync', [ExchangeRateAdminController::class, 'triggerSync']);

    // Gobernanza Tributaria Centralizada (Alícuotas IVA)
    Route::get('/tax-rates', [TaxRateAdminController::class, 'index']);
    Route::post('/tax-rates', [TaxRateAdminController::class, 'store']);
    Route::put('/tax-rates/{id}', [TaxRateAdminController::class, 'update']);
    Route::patch('/tax-rates/{id}/toggle-status', [TaxRateAdminController::class, 'toggleStatus']);
    // Gobernanza de Créditos IA (Vitrina AI Studio)
    Route::get('/ai/governance', [AiGovernanceAdminController::class, 'overview']);
    Route::put('/plans/{id}/ai-credits', [AiGovernanceAdminController::class, 'updatePlanQuota']);
    Route::post('/tenants/{id}/ai-credits', [AiGovernanceAdminController::class, 'updateTenantQuota']);
});
