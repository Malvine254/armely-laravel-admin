<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\QuickBooksPaymentController;
use App\Http\Controllers\QuoteOrderInvoiceController;
use App\Http\Controllers\ActivityController;
use App\Http\Controllers\MessageController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\StripeController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\SearchProfileController;
use App\Http\Controllers\ProductSourcingRequestController;
use App\Http\Controllers\ProductDiscoveryController;
use App\Http\Controllers\AdminImportedProductController;
use App\Http\Controllers\BehaviorEventController;
use App\Http\Controllers\PriceAlertSubscriptionController;
use App\Http\Controllers\EmailPreferenceController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::prefix('v1')->group(function () {
    Route::post('/stripe/webhook', [StripeController::class, 'webhook']);
    // Auth endpoints
    Route::get('/auth/registration-config', [AuthController::class, 'registrationConfig']);
    Route::post('/auth/register', [AuthController::class, 'register'])->middleware(['security.ip', 'throttle:security-registration']);
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware(['security.ip', 'throttle:security-login']);
    Route::post('/auth/logout', [AuthController::class, 'logout'])->middleware(['auth:sanctum', 'active.user']);
    Route::post('/auth/end-impersonation', [AuthController::class, 'endImpersonation'])->middleware('auth:sanctum');
    Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword'])
        ->middleware(['security.ip', 'throttle:security-password_reset_request']);
    Route::post('/auth/reset-password', [AuthController::class, 'resetPassword'])
        ->middleware(['security.ip', 'throttle:security-password_reset_completion']);
    Route::post('/auth/activate', [AuthController::class, 'activateAccount'])->middleware(['security.ip', 'throttle:security-verification']);
    Route::post('/auth/resend-activation', [AuthController::class, 'resendActivation'])->middleware(['security.ip', 'throttle:security-verification']);
    Route::get('/profile-pictures/{path}', [AuthController::class, 'profilePicture'])
        ->where('path', 'profile-pictures/.*')
        ->middleware('throttle:120,1');
    // Signed rather than bearer-authenticated: an <img> tag cannot send an Authorization header.
    Route::get('/messages/assistant/attachments/{attachmentId}', [MessageController::class, 'showAssistantAttachment'])
        ->name('assistant.attachment')
        ->middleware(['signed:relative', 'throttle:120,1']);
    Route::get('/auth/me', [AuthController::class, 'me'])->middleware(['auth:sanctum', 'active.user']);
    Route::match(['put', 'post'], '/auth/update-profile', [AuthController::class, 'updateProfile'])->middleware(['auth:sanctum', 'active.user']);
    Route::delete('/auth/account', [AuthController::class, 'deleteAccount'])->middleware(['auth:sanctum', 'active.user']);
    Route::put('/auth/change-password', [AuthController::class, 'changePassword'])->middleware(['auth:sanctum', 'active.user']);

    // Image proxy — serves external product images through our server to avoid CORS/CSP issues
    Route::get('/img-proxy', [ProductController::class, 'imageProxy'])->middleware('throttle:600,1');

    // Products endpoints
    Route::get('/product-discovery', [ProductDiscoveryController::class, 'search'])->middleware('throttle:10,1');
    Route::get('/product-discovery/details', [ProductDiscoveryController::class, 'details'])->middleware('throttle:10,1');
    Route::get('/product-discovery/products/{productId}/content', [ProductDiscoveryController::class, 'content'])->whereNumber('productId')->middleware('throttle:100,1');
    Route::get('/products', [ProductController::class, 'index']);
    Route::get('/products/featured', [ProductController::class, 'featured']);
    Route::get('/products/popular-categories', [ProductController::class, 'popularCategories']);
    Route::get('/products/{productId}', [ProductController::class, 'show']);
    Route::get('/products/{productId}/related', [ProductController::class, 'related']);
    Route::get('/products/sku/{skuNo}', [ProductController::class, 'getBySku']);
    
    // Vendors endpoints
    Route::get('/vendors', [ProductController::class, 'vendors']);
    Route::get('/categories', [ProductController::class, 'categories']);
    Route::get('/menu-categories', [ProductController::class, 'menuCategories']);
    Route::get('/pricing/settings', [QuoteOrderInvoiceController::class, 'getPricingSettings']);
    Route::get('/search-profile', [SearchProfileController::class, 'show']);
    Route::post('/search-profile/terms', [SearchProfileController::class, 'track'])->middleware('throttle:60,1');
    Route::post('/behavior/product-view', [BehaviorEventController::class, 'trackProductView'])->middleware('throttle:120,1');
    Route::post('/behavior/cart-snapshot', [BehaviorEventController::class, 'syncCartSnapshot'])->middleware('throttle:120,1');
    Route::post('/behavior/cart-event', [BehaviorEventController::class, 'trackCartEvent'])->middleware('throttle:180,1');
    Route::post('/behavior/favorite-event', [BehaviorEventController::class, 'trackFavoriteEvent'])->middleware('throttle:120,1');
    Route::get('/behavior/price-alert-subscriptions', [PriceAlertSubscriptionController::class, 'index'])
        ->middleware('throttle:security-price_alert');
    Route::post('/behavior/price-alert-subscriptions', [PriceAlertSubscriptionController::class, 'upsert'])
        ->middleware('throttle:security-price_alert');
    Route::delete('/behavior/price-alert-subscriptions/{productId}', [PriceAlertSubscriptionController::class, 'deactivate'])
        ->middleware('throttle:security-price_alert');
    Route::get('/behavior/email-preferences', [EmailPreferenceController::class, 'show'])->middleware(['auth:sanctum', 'active.user', 'throttle:60,1']);
    Route::put('/behavior/email-preferences', [EmailPreferenceController::class, 'update'])->middleware(['auth:sanctum', 'active.user', 'throttle:60,1']);
    // GET only shows a confirmation page: mail security scanners open every
    // link in a message, so a GET must never change preferences. POST applies
    // the change (also used by RFC 8058 one-click List-Unsubscribe-Post).
    Route::get('/behavior/unsubscribe/{token}', [EmailPreferenceController::class, 'confirmUnsubscribe'])->middleware('throttle:30,1');
    Route::post('/behavior/unsubscribe/{token}', [EmailPreferenceController::class, 'unsubscribe'])
        ->middleware('throttle:security-email_unsubscribe');

    // Reviews endpoints (public read, auth write)
    Route::get('/products/reviews/stats', [ReviewController::class, 'stats']);
    Route::get('/products/{productId}/reviews', [ReviewController::class, 'index']);
    Route::get('/shares/public/cart/{token}', [QuoteOrderInvoiceController::class, 'getPublicSharedCart']);
    Route::middleware(['auth:sanctum', 'active.user'])->group(function () {
        Route::get('/cart', [\App\Http\Controllers\CartController::class, 'show']);
        Route::put('/cart', [\App\Http\Controllers\CartController::class, 'update'])->middleware('throttle:120,1');
        Route::post('/cart/merge', [\App\Http\Controllers\CartController::class, 'merge'])->middleware('throttle:60,1');
        Route::post('/product-sourcing-requests', [ProductSourcingRequestController::class, 'store'])
            ->middleware('throttle:10,1');
        Route::post('/products/{productId}/reviews', [ReviewController::class, 'store']);
        Route::delete('/products/{productId}/reviews/{reviewId}', [ReviewController::class, 'destroy']);
    });

    // Quotes endpoints (protected)
    Route::middleware(['auth:sanctum', 'active.user'])->group(function () {
        Route::get('/quotes', [QuoteOrderInvoiceController::class, 'getQuotes']);
        Route::post('/quotes', [QuoteOrderInvoiceController::class, 'createQuote']);
        Route::post('/shares/product', [QuoteOrderInvoiceController::class, 'shareProduct']);
        Route::post('/shares/cart', [QuoteOrderInvoiceController::class, 'shareCart']);
        Route::post('/shares/cart/send-email', [QuoteOrderInvoiceController::class, 'sendCartShareEmail'])
            ->middleware('throttle:security-cart_share_email');
        Route::get('/shares/cart/{messageId}', [QuoteOrderInvoiceController::class, 'getSharedCart']);
        Route::get('/quotes/{quoteId}', [QuoteOrderInvoiceController::class, 'getQuote']);
        Route::get('/quotes/{quoteId}/pdf', [QuoteOrderInvoiceController::class, 'downloadQuotePdf']);
        Route::post('/quotes/{quoteId}/cancel', [QuoteOrderInvoiceController::class, 'cancelQuote']);
        Route::post('/quotes/{quoteId}/convert-to-order', [QuoteOrderInvoiceController::class, 'convertQuoteToOrder']);
    });

    // Orders endpoints (protected)
    Route::middleware(['auth:sanctum', 'active.user'])->group(function () {
        Route::get('/orders', [QuoteOrderInvoiceController::class, 'getOrders']);
        Route::get('/orders/shipping/live', [QuoteOrderInvoiceController::class, 'getLiveShipping']);
        Route::get('/orders/{orderNumber}', [QuoteOrderInvoiceController::class, 'getOrder']);
        Route::post('/orders/{orderNumber}/cancel', [QuoteOrderInvoiceController::class, 'cancelOrder']);
        Route::post('/orders/{orderNumber}/mark-delivered', [QuoteOrderInvoiceController::class, 'markOrderDelivered']);
    });

    // Invoices endpoints (protected)
    Route::middleware(['auth:sanctum', 'active.user'])->group(function () {
        Route::post('/purchase-conversions', \App\Http\Controllers\PurchaseConversionController::class);
        Route::get('/invoices', [QuoteOrderInvoiceController::class, 'getInvoices']);
        Route::get('/invoices/{invoiceNumber}', [QuoteOrderInvoiceController::class, 'getInvoice']);
        Route::get('/invoices/{invoiceNumber}/pdf', [QuoteOrderInvoiceController::class, 'downloadInvoicePdf']);
        Route::post('/invoices/combine', [QuoteOrderInvoiceController::class, 'combineInvoices']);
        Route::middleware(\App\Http\Middleware\EnsurePaymentsEnabled::class)->group(function () {
            Route::post('/invoices/{invoiceNumber}/pay', [QuickBooksPaymentController::class, 'createInvoiceCheckoutSession']);
            Route::post('/invoices/{invoiceNumber}/pay-default', [QuickBooksPaymentController::class, 'payInvoiceWithDefaultCard']);
            Route::post('/invoices/pay-multiple', [QuickBooksPaymentController::class, 'createBulkInvoiceCheckoutSession']);
            Route::post('/invoices/pay-multiple-default', [QuickBooksPaymentController::class, 'payBulkInvoicesWithDefaultCard']);
        });
    });

    // Saved payment methods (protected)
    Route::middleware(['auth:sanctum', 'active.user'])->group(function () {
        Route::get('/payment-methods', [QuickBooksPaymentController::class, 'listSavedPaymentMethods']);
        Route::post('/payment-methods/consent', [QuickBooksPaymentController::class, 'updatePaymentMethodConsent']);
        Route::post('/payment-methods/setup-intent', [QuickBooksPaymentController::class, 'createSetupIntent']);
        Route::post('/payment-methods/attach', [QuickBooksPaymentController::class, 'attachPaymentMethod']);
        Route::put('/payment-methods/default', [QuickBooksPaymentController::class, 'updateDefaultPaymentMethod']);
        Route::delete('/payment-methods/{paymentMethodId}', [QuickBooksPaymentController::class, 'removePaymentMethod']);
    });

    // Activities endpoints (protected)
    Route::middleware(['auth:sanctum', 'active.user'])->group(function () {
        Route::get('/activities', [ActivityController::class, 'getActivities']);
        Route::post('/activities/log', [ActivityController::class, 'logActivity']);
    });

    // Messages endpoints (protected)
    Route::middleware(['auth:sanctum', 'active.user'])->group(function () {
        Route::get('/messages', [MessageController::class, 'getMessages']);
        Route::get('/messages/chats', [MessageController::class, 'getChatSessions']);
        Route::post('/messages/chats', [MessageController::class, 'createChatSession']);
        Route::post('/messages/chats/bulk-delete', [MessageController::class, 'bulkDeleteChatSessions']);
        Route::get('/messages/chats/{chatSessionId}', [MessageController::class, 'getChatSessionMessages']);
        Route::delete('/messages/chats/{chatSessionId}', [MessageController::class, 'deleteChatSession']);
        Route::post('/messages/chats/{chatSessionId}/escalate', [MessageController::class, 'escalateChatSession']);
        Route::post('/messages/assistant/chat', [MessageController::class, 'assistantChat'])->middleware('throttle:30,1');
        Route::post('/messages/assistant/attachments', [MessageController::class, 'uploadAssistantAttachment'])->middleware('throttle:20,1');
        Route::get('/messages/unread-count', [MessageController::class, 'getUnreadCount']);
        Route::post('/messages/{id}/read', [MessageController::class, 'markAsRead']);
        Route::post('/messages/mark-all-read', [MessageController::class, 'markAllAsRead']);
        Route::delete('/messages/{id}', [MessageController::class, 'deleteMessage']);
    });

    // Admin endpoints (protected & requires admin role)
    Route::middleware(['auth:sanctum', 'active.user', 'admin.role'])->group(function () {
        Route::get('/admin/security/overview', [\App\Http\Controllers\SecurityCenterController::class, 'overview']);
        Route::post('/admin/security/events/search', [\App\Http\Controllers\SecurityCenterController::class, 'history']);
        Route::post('/admin/security/sessions/search', [\App\Http\Controllers\SecurityCenterController::class, 'sessions']);
        Route::delete('/admin/security/sessions/{id}', [\App\Http\Controllers\SecurityCenterController::class, 'revokeSession'])->whereNumber('id');
        Route::post('/admin/security/accounts/{id}/revoke-tokens', [\App\Http\Controllers\SecurityCenterController::class, 'revokeAccountTokens'])->whereNumber('id');
        Route::get('/admin/security/incidents', [\App\Http\Controllers\SecurityIncidentController::class, 'index']);
        Route::post('/admin/security/incidents', [\App\Http\Controllers\SecurityIncidentController::class, 'store']);
        Route::get('/admin/security/incidents/{id}/entries', [\App\Http\Controllers\SecurityIncidentController::class, 'entries'])->whereNumber('id');
        Route::post('/admin/security/incidents/{id}/entries', [\App\Http\Controllers\SecurityIncidentController::class, 'update'])->whereNumber('id');
        Route::get('/admin/security/domain-policies', [\App\Http\Controllers\SecurityDomainPolicyController::class, 'index']);
        Route::put('/admin/security/domain-policies', [\App\Http\Controllers\SecurityDomainPolicyController::class, 'update']);
        Route::get('/admin/security/domain-feed-status', [\App\Http\Controllers\SecurityDomainPolicyController::class, 'feedStatus']);
        Route::get('/admin/security/domain-policy-history', [\App\Http\Controllers\SecurityDomainPolicyController::class, 'history']);
        Route::get('/admin/security/ip-restrictions', [\App\Http\Controllers\SecurityIpRestrictionController::class, 'index']);
        Route::post('/admin/security/ip-restrictions', [\App\Http\Controllers\SecurityIpRestrictionController::class, 'store']);
        Route::post('/admin/security/ip-restrictions/{id}/revoke', [\App\Http\Controllers\SecurityIpRestrictionController::class, 'revoke'])->whereNumber('id');
        Route::get('/admin/security/alerts', [\App\Http\Controllers\SecurityAlertController::class, 'index']);
        Route::get('/admin/security/alerts/{id}/acknowledgements', [\App\Http\Controllers\SecurityAlertController::class, 'acknowledgements'])->whereNumber('id');
        Route::post('/admin/security/alerts/{id}/acknowledge', [\App\Http\Controllers\SecurityAlertController::class, 'acknowledge'])->whereNumber('id');
        Route::get('/admin/security/alert-settings', [\App\Http\Controllers\SecurityAlertController::class, 'settings']);
        Route::put('/admin/security/alert-settings', [\App\Http\Controllers\SecurityAlertController::class, 'updateSettings']);
        Route::get('/admin/security/alert-settings/history', [\App\Http\Controllers\SecurityAlertController::class, 'settingsHistory']);
        // Dashboard stats
        Route::get('/admin/dashboard/stats', [AdminController::class, 'getDashboardStats']);
        Route::get('/admin/products', [AdminImportedProductController::class, 'all']);
        Route::post('/admin/products/process-content', [AdminImportedProductController::class, 'processContent'])->middleware('throttle:60,1');
        Route::get('/admin/products/content-runs/current', [AdminImportedProductController::class, 'contentRunCurrent']);
        Route::post('/admin/products/content-runs', [AdminImportedProductController::class, 'contentRunStart'])->middleware('throttle:10,1');
        Route::post('/admin/products/content-runs/work', [AdminImportedProductController::class, 'contentRunWork'])->middleware('throttle:120,1');
        Route::post('/admin/products/content-runs/{run}/stop', [AdminImportedProductController::class, 'contentRunStop'])->whereNumber('run');
        Route::get('/admin/products/content-runs/{run}/items', [AdminImportedProductController::class, 'contentRunItems'])->whereNumber('run');
        Route::post('/admin/products/enrich-content', [AdminImportedProductController::class, 'enrichContent'])->middleware('throttle:2,1');
        Route::post('/admin/products/{product}/enrich-content', [AdminImportedProductController::class, 'enrichContent'])->whereNumber('product')->middleware('throttle:20,1');
        Route::get('/admin/imported-products', [AdminImportedProductController::class, 'index']);
        Route::get('/admin/imported-products/supplier-search', [AdminImportedProductController::class, 'supplierSearch']);
        Route::post('/admin/imported-products/import', [AdminImportedProductController::class, 'importSupplierProduct']);
        Route::put('/admin/imported-products/{product}', [AdminImportedProductController::class, 'update']);
        Route::put('/admin/imported-products/{product}/storefront-pin', [AdminImportedProductController::class, 'updateStorefrontPin']);
        Route::post('/admin/imported-products/{product}/enrich-image', [AdminImportedProductController::class, 'enrichImage']);
        
        // Customer management
        Route::get('/admin/customers', [AdminController::class, 'getCustomers']);
        Route::get('/admin/customer-companies', [AdminController::class, 'getCustomerCompanies']);
        Route::post('/admin/customers/invite', [AdminController::class, 'inviteCustomerUser']);
        Route::put('/admin/customers/users/{userId}', [AdminController::class, 'updateCustomerUser']);
        Route::post('/admin/customers/users/{userId}/special-pricing', [AdminController::class, 'setUserSpecialPricing']);
        Route::post('/admin/customers/users/{userId}/approve', [AdminController::class, 'approveCustomerUser']);
        Route::post('/admin/customers/{companyId}/approve', [AdminController::class, 'approveCustomer']);
        Route::post('/admin/customers/bulk-approve', [AdminController::class, 'bulkApproveCustomers']);
        Route::post('/admin/customers/bulk-delete', [AdminController::class, 'bulkDeleteUsers']);
        Route::post('/admin/customers/bulk-suspend', [AdminController::class, 'bulkSuspendUsers']);
        Route::post('/admin/customers/resend-invite', [AdminController::class, 'resendCustomerInvite']);
        Route::post('/admin/customers/users/{userId}/impersonate', [AdminController::class, 'impersonateCustomerUser']);

        // Quote management
        Route::get('/admin/quotes/stats', [AdminController::class, 'getQuoteStats']);
        Route::get('/admin/quotes/pending', [AdminController::class, 'getPendingQuotes']);
        Route::get('/admin/quotes/approved', [AdminController::class, 'getApprovedQuotes']);
        Route::get('/admin/quotes/rejected', [AdminController::class, 'getRejectedQuotes']);
        Route::get('/admin/quotes', [AdminController::class, 'getQuotes']);
        Route::get('/admin/quotes/{quoteId}', [AdminController::class, 'getQuoteDetails']);
        Route::post('/admin/quotes/{quoteId}/approve', [AdminController::class, 'approveQuote']);
        Route::post('/admin/quotes/{quoteId}/reject', [AdminController::class, 'rejectQuote']);
        Route::post('/admin/quotes/bulk-delete', [AdminController::class, 'bulkDeleteQuotes']);

        // Order management
        Route::get('/admin/orders', [AdminController::class, 'getAllOrders']);
        Route::get('/admin/orders/tracking', [AdminController::class, 'getConfirmedOrdersTracking']);
        Route::post('/admin/orders/bulk-delete', [AdminController::class, 'bulkDeleteOrders']);
        Route::get('/admin/orders/{orderNumber}/status', [AdminController::class, 'getOrderStatus']);
        Route::post('/admin/orders/{orderNumber}/cancel', [AdminController::class, 'adminCancelOrder']);

        // Reports
        Route::get('/admin/reports/revenue', [AdminController::class, 'getRevenueReport']);
        Route::get('/admin/reports/top-customers', [AdminController::class, 'getTopCustomers']);

        // Settings
        Route::get('/admin/settings', [AdminController::class, 'getSettings']);
        Route::post('/admin/settings/profile', [AdminController::class, 'updateProfile']);
        Route::post('/admin/settings/api', [AdminController::class, 'updateApiConfig']);
        Route::get('/admin/settings/api/test', [AdminController::class, 'testApiConnection']);
        Route::get('/admin/settings/catalog/status', [AdminController::class, 'getCatalogOperationsStatus']);
        Route::post('/admin/settings/catalog/run', [AdminController::class, 'runCatalogOperation']);
        Route::post('/admin/settings/catalog/start-worker', [AdminController::class, 'startProductsSyncWorker']);
        Route::post('/admin/settings/catalog/stop-all', [AdminController::class, 'stopAllBackgroundJobs']);
        Route::post('/admin/settings/email', [AdminController::class, 'updateEmailSettings']);
        Route::post('/admin/settings/price-sync', [AdminController::class, 'updatePriceSyncSettings']);
        Route::post('/admin/settings/price-sync/run-now', [AdminController::class, 'runPriceSyncNow']);
        Route::get('/admin/settings/price-sync/state', [AdminController::class, 'getPriceSyncRunState']);
        Route::get('/admin/settings/lifecycle/metrics', [AdminController::class, 'getLifecycleCampaignMetrics']);
        Route::get('/admin/settings/runtime/health', [AdminController::class, 'getRuntimeHealth']);
        Route::post('/admin/settings/system', [AdminController::class, 'updateSystemSettings']);


        // Activity Logs
        Route::get('/admin/logs/admins', [AdminController::class, 'getAdminActivityLogs']);
        Route::get('/admin/logs/users', [AdminController::class, 'getUserActivityLogs']);
        Route::post('/admin/logs/bulk-delete', [AdminController::class, 'bulkDeleteActivityLogs']);

        // Admin User Management
        Route::get('/admin/accounts/{account}', [\App\Http\Controllers\AdminAccountController::class, 'show']);
        Route::put('/admin/accounts/{account}', [\App\Http\Controllers\AdminAccountController::class, 'update']);
        Route::post('/admin/accounts/{account}/reset-password', [\App\Http\Controllers\AdminAccountController::class, 'sendReset'])->middleware('throttle:10,1');
        Route::get('/admin/users', [AdminController::class, 'getAdminUsers']);
        Route::post('/admin/users', [AdminController::class, 'createAdminUser']);
        Route::post('/admin/users/{userId}/resend-credentials', [AdminController::class, 'resendAdminCredentials']);
        Route::post('/admin/users/{userId}/suspend', [AdminController::class, 'suspendAdminUser']);
        Route::post('/admin/users/{userId}/activate', [AdminController::class, 'activateAdminUser']);
        Route::put('/admin/users/{userId}/permissions', [AdminController::class, 'updateAdminPermissions']);
        Route::put('/admin/users/{userId}/role', [AdminController::class, 'updateAdminRole']);
        Route::post('/admin/users/bulk-suspend', [AdminController::class, 'bulkSuspendAdmins']);
        Route::post('/admin/users/bulk-activate', [AdminController::class, 'bulkActivateAdmins']);
        Route::post('/admin/users/bulk-delete', [AdminController::class, 'bulkDeleteAdmins']);
        Route::delete('/admin/users/{userId}', [AdminController::class, 'deleteAdminUser']);

        // Admin Chat (escalated sessions inbox)
        Route::get('/admin/chats', [MessageController::class, 'adminGetEscalatedChats']);
        Route::get('/admin/chats/unread-count', [MessageController::class, 'adminGetEscalatedCount']);
        Route::get('/admin/chats/{chatSessionId}', [MessageController::class, 'adminGetChatSession']);
        Route::post('/admin/chats/{chatSessionId}/reply', [MessageController::class, 'adminReplyToChat']);
        Route::post('/admin/chats/{chatSessionId}/resolve', [MessageController::class, 'adminResolveChat']);

        // Invoice Management
        Route::get('/admin/invoices/stats', [AdminController::class, 'getInvoiceStats']);
        Route::get('/admin/invoices', [AdminController::class, 'getInvoices']);
        Route::post('/admin/invoices/bulk-delete', [AdminController::class, 'bulkDeleteInvoices']);
        Route::post('/admin/invoices/bulk-mark-paid', [AdminController::class, 'bulkMarkInvoicesPaid']);
        Route::post('/admin/invoices/bulk-cancel', [AdminController::class, 'bulkCancelInvoices']);
        Route::put('/admin/invoices/{invoiceId}', [AdminController::class, 'updateInvoiceCharges']);
        Route::get('/admin/invoices/{status}', [AdminController::class, 'getInvoicesByStatus']);
        Route::post('/admin/invoices/{invoiceId}/mark-paid', [AdminController::class, 'markInvoiceAsPaid']);
        Route::post('/admin/invoices/{invoiceId}/resubmit-tdsynnex', [AdminController::class, 'resubmitInvoiceOrderToTdSynnex']);
        Route::post('/admin/invoices/{invoiceId}/send-reminder', [AdminController::class, 'sendInvoiceReminder']);
        Route::get('/admin/invoices/{invoiceId}/pdf', [AdminController::class, 'downloadInvoicePdf']);
    });
});
