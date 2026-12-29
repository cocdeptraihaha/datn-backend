<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Merchant\AdminAccessController;
use App\Http\Controllers\Api\Merchant\AfterSaleController;
use App\Http\Controllers\Api\Merchant\AiAssistantController;
use App\Http\Controllers\Api\Merchant\AiDescriptionController;
use App\Http\Controllers\Api\Merchant\AiLayoutController;
use App\Http\Controllers\Api\Merchant\AiSettingsController;
use App\Http\Controllers\Api\Merchant\AnnouncementController;
use App\Http\Controllers\Api\Merchant\AttributeController;
use App\Http\Controllers\Api\Merchant\BankHubConnectionController;
use App\Http\Controllers\Api\Merchant\CodSettlementController;
use App\Http\Controllers\Api\Merchant\CustomerController;
use App\Http\Controllers\Api\Merchant\DashboardController;
use App\Http\Controllers\Api\Merchant\DiscountController;
use App\Http\Controllers\Api\Merchant\FulfillmentController;
use App\Http\Controllers\Api\Merchant\InventoryController;
use App\Http\Controllers\Api\Merchant\LocationController;
use App\Http\Controllers\Api\Merchant\MediaController;
use App\Http\Controllers\Api\Merchant\OrderController;
use App\Http\Controllers\Api\Merchant\OrderNotificationController;
use App\Http\Controllers\Api\Merchant\OrderRefundController;
use App\Http\Controllers\Api\Merchant\OrderServiceRequestController;
use App\Http\Controllers\Api\Merchant\PaymentReconciliationController;
use App\Http\Controllers\Api\Merchant\PaymentReportController;
use App\Http\Controllers\Api\Merchant\ProductController;
use App\Http\Controllers\Api\Merchant\ProductSpecTemplateController;
use App\Http\Controllers\Api\Merchant\RealtimeController;
use App\Http\Controllers\Api\Merchant\ReturnController;
use App\Http\Controllers\Api\Merchant\ReviewController;
use App\Http\Controllers\Api\Merchant\SitePageAdminController;
use App\Http\Controllers\Api\Merchant\StaffController;
use App\Http\Controllers\Api\Merchant\StaffInvitationController;
use App\Http\Controllers\Api\Merchant\SubscriptionController;
use App\Http\Controllers\Api\Merchant\SupportTicketController;
use App\Http\Controllers\Api\SuperAdmin\PlatformResourceController;
use App\Http\Controllers\Api\Tenant\InvoiceController;
use App\Http\Controllers\Api\Tenant\PaymentNoticeController;
use App\Http\Controllers\Api\Tenant\TenantCategoryController;
use Illuminate\Support\Facades\Route;

Route::get('/access-context', [AdminAccessController::class, 'show']);

Route::get('/ai/settings', [AiSettingsController::class, 'show']);
Route::put('/ai/settings', [AiSettingsController::class, 'update'])->middleware('tenant.role:owner');
Route::get('/ai/overview', [AiAssistantController::class, 'overview'])->middleware('throttle:ai');
Route::post('/ai/chat', [AiAssistantController::class, 'chat'])->middleware('throttle:ai');
Route::post('/ai/description', [AiDescriptionController::class, 'store'])->middleware('throttle:ai');
Route::post('/ai/layout', [AiLayoutController::class, 'store'])->middleware('throttle:ai');

Route::get('/feature-flags', [PlatformResourceController::class, 'adminFlags']);
Route::get('realtime/announcements', [RealtimeController::class, '__invoke'])
    ->defaults('topic', 'announcements');

Route::get('realtime/orders', [RealtimeController::class, '__invoke'])
    ->middleware('tenant.permission:orders.view')
    ->defaults('topic', 'orders');

Route::get('/announcements', [AnnouncementController::class, 'index']);
Route::get('/subscription', [SubscriptionController::class, 'show']);
Route::get('/subscription/entitlements', [SubscriptionController::class, 'entitlements']);
Route::patch('/subscription/renewal-reminders', [SubscriptionController::class, 'updateRenewalReminders'])
    ->middleware('tenant.role:owner');

Route::middleware('tenant.permission:orders.view')->group(function () {
    Route::get('/support-tickets', [SupportTicketController::class, 'index']);
    Route::post('/support-tickets', [SupportTicketController::class, 'store']);
    Route::get('/support-tickets/{ticket}', [SupportTicketController::class, 'show']);
    Route::post('/support-tickets/{ticket}/messages', [SupportTicketController::class, 'reply']);
});

Route::middleware('tenant.permission:site_pages.manage')->prefix('site-pages')->group(function () {
    Route::get('/', [SitePageAdminController::class, 'index']);
    Route::post('/', [SitePageAdminController::class, 'store'])->middleware('tenant.subscription');
    Route::get('/{slug}/versions', [SitePageAdminController::class, 'versions']);
    Route::post('/{slug}/versions/{version}/restore', [SitePageAdminController::class, 'restoreVersion'])
        ->whereNumber('version');
    Route::get('/{slug}', [SitePageAdminController::class, 'show']);
    Route::put('/{slug}/draft', [SitePageAdminController::class, 'updateDraft']);
    Route::post('/{slug}/publish', [SitePageAdminController::class, 'publish']);
});

Route::middleware('tenant.permission:staff.manage')->group(function () {
    Route::get('/staff', [StaffController::class, 'index']);

    Route::get('/staff/invitations', [StaffInvitationController::class, 'index']);
    Route::post('/staff/invitations', [StaffInvitationController::class, 'store']);
    Route::post('/staff/invitations/{invitation}/resend', [StaffInvitationController::class, 'resend']);
    Route::delete('/staff/invitations/{invitation}', [StaffInvitationController::class, 'revoke']);

    Route::put('/staff/{staff}', [StaffController::class, 'update']);
    Route::delete('/staff/{staff}', [StaffController::class, 'destroy']);
});

Route::get('/dashboard', [DashboardController::class, 'index'])->middleware('tenant.permission:dashboard.view');

Route::middleware('tenant.role:owner')->prefix('payments/sepay-bank-hub')->group(function () {
    Route::get('/', [BankHubConnectionController::class, 'show']);
    Route::post('/link', [BankHubConnectionController::class, 'link'])->middleware('throttle:5,1');
    Route::post('/unlink', [BankHubConnectionController::class, 'unlink'])->middleware('throttle:5,1');
});

Route::middleware('tenant.permission:categories.view')->group(function () {
    Route::get('/categories', [TenantCategoryController::class, 'index']);
    Route::get('/categories/{category}', [TenantCategoryController::class, 'show']);
});
Route::middleware('tenant.permission:categories.manage')->group(function () {
    Route::post('/categories', [TenantCategoryController::class, 'store'])->middleware('tenant.subscription');
    Route::put('/categories/{category}', [TenantCategoryController::class, 'update']);
    Route::patch('/categories/{category}', [TenantCategoryController::class, 'update']);
    Route::delete('/categories/{category}', [TenantCategoryController::class, 'destroy']);
});

Route::middleware('tenant.permission:attributes.view')->group(function () {
    Route::get('/attributes', [AttributeController::class, 'index']);
    Route::get('/attributes/{attribute}', [AttributeController::class, 'show']);
});
Route::middleware('tenant.permission:attributes.manage')->group(function () {
    Route::post('/attributes', [AttributeController::class, 'store'])->middleware('tenant.subscription');
    Route::put('/attributes/{attribute}', [AttributeController::class, 'update']);
    Route::patch('/attributes/{attribute}', [AttributeController::class, 'update']);
    Route::delete('/attributes/{attribute}', [AttributeController::class, 'destroy']);
    Route::post('/attributes/{id}/values', [AttributeController::class, 'storeValue'])->middleware('tenant.subscription');
    Route::put('/attributes/values/{valueId}', [AttributeController::class, 'updateValue']);
    Route::delete('/attributes/values/{valueId}', [AttributeController::class, 'destroyValue']);
});

Route::middleware('tenant.permission:products.view')->group(function () {
    Route::get('/products', [ProductController::class, 'index']);
    Route::get('/products/{product}', [ProductController::class, 'show']);
    Route::get('/products/{id}/related', [ProductController::class, 'related'])->whereNumber('id');
    Route::get('/product-spec-templates', [ProductSpecTemplateController::class, 'index']);
});
Route::middleware('tenant.permission:products.create')->post('/products', [ProductController::class, 'store']);
Route::post('/product-spec-templates', [ProductSpecTemplateController::class, 'store'])->middleware('tenant.subscription');
Route::middleware('tenant.permission:products.update')->group(function () {
    Route::patch('/product-spec-templates/{template}', [ProductSpecTemplateController::class, 'update'])->whereNumber('template');
    Route::put('/products/{product}', [ProductController::class, 'update']);
    Route::patch('/products/{product}', [ProductController::class, 'update']);
    Route::post('/products/{id}/variants', [ProductController::class, 'storeVariant'])->middleware('tenant.subscription');
    Route::put('/products/{id}/variants/{variantId}', [ProductController::class, 'updateVariant']);
    Route::post('/products/{id}/images', [MediaController::class, 'assignToProduct']);
    Route::patch('/products/{id}/images/{imageId}', [MediaController::class, 'updateProductImage']);
    Route::delete('/products/{id}/images/{imageId}', [MediaController::class, 'destroyProductImage']);
});
Route::middleware('tenant.permission:products.delete')->group(function () {
    Route::delete('/product-spec-templates/{template}', [ProductSpecTemplateController::class, 'destroy'])
        ->whereNumber('template');
    Route::delete('/products/{product}', [ProductController::class, 'destroy']);
    Route::delete('/products/{id}/variants/{variantId}', [ProductController::class, 'destroyVariant']);
});

Route::get('/reviews', [ReviewController::class, 'index'])->middleware('tenant.permission:reviews.view');
Route::put('/reviews/{id}/status', [ReviewController::class, 'updateStatus'])->middleware('tenant.permission:reviews.moderate');

Route::middleware('tenant.permission:orders.view')->group(function () {
    Route::get('/orders', [OrderController::class, 'index']);
    Route::get('/orders/{id}', [OrderController::class, 'show']);
    Route::get('/orders/{id}/requests', [OrderServiceRequestController::class, 'index'])->whereNumber('id');
    Route::get('/order-notifications', [OrderNotificationController::class, 'index']);
    Route::get('/order-notifications/{id}', [OrderNotificationController::class, 'show'])->whereNumber('id');
    Route::put('/order-notifications/{id}/read', [OrderNotificationController::class, 'read'])->whereNumber('id');
});
Route::put('/orders/{id}/status', [OrderController::class, 'updateStatus'])->middleware('tenant.permission:orders.update_status');
Route::post('/orders/{id}/requests/{requestId}/decision', [OrderServiceRequestController::class, 'decide'])
    ->middleware('tenant.permission:orders.update_status')->whereNumber('id')->whereNumber('requestId');

// COD money events are separate from the order status: collection is staff
// work, remittance is an owner/admin reconciliation step.
Route::post('/orders/{id}/cod/collection', [OrderController::class, 'recordCodCollection'])
    ->middleware('tenant.permission:orders.update_status');
Route::post('/orders/{id}/cod/remittance', [OrderController::class, 'recordCodRemittance'])
    ->middleware('tenant.role:owner,admin');

// Payment reconciliation exceptions are sensitive: only order viewers can list
// or inspect them, and the resource never exposes a foreign account number or
// raw content. Resolving an exception is order work gated separately.
Route::middleware('tenant.permission:orders.view')->group(function () {
    Route::get('/payment-reconciliations', [PaymentReconciliationController::class, 'index']);
    Route::get('/payment-reconciliations/{id}', [PaymentReconciliationController::class, 'show']);
});
Route::patch('/payment-reconciliations/{id}', [PaymentReconciliationController::class, 'update'])
    ->middleware('tenant.permission:orders.update_status');

// Refund requests are order work; approving, rejecting and confirming money are
// the owner's decision and never delegated to staff.
Route::get('/refunds', [OrderRefundController::class, 'index'])
    ->middleware('tenant.permission:orders.view');
Route::post('/orders/{id}/refunds', [OrderRefundController::class, 'store'])
    ->middleware('tenant.permission:orders.update_status');
Route::middleware('tenant.role:owner')->group(function () {
    Route::post('/refunds/{id}/recipient-link', [OrderRefundController::class, 'resendRecipientLink'])->middleware('throttle:5,1');
    Route::get('/refunds/{id}/recipient', [OrderRefundController::class, 'recipient']);
    Route::post('/refunds/{id}/approve', [OrderRefundController::class, 'approve']);
    Route::post('/refunds/{id}/reject', [OrderRefundController::class, 'reject']);
    Route::post('/refunds/{id}/confirm', [OrderRefundController::class, 'confirm']);
});

// COD settlement batches are a reconciliation step reserved for owner/admin.
Route::middleware('tenant.role:owner,admin')->group(function () {
    Route::get('/cod-settlements', [CodSettlementController::class, 'index']);
    Route::post('/cod-settlements', [CodSettlementController::class, 'store']);
});

Route::get('/payment-notices', [PaymentNoticeController::class, 'index'])
    ->middleware('tenant.permission:orders.view');

Route::middleware('tenant.role:owner,admin')->group(function () {
    Route::get('/payment-report', [PaymentReportController::class, 'index']);
    Route::get('/payment-report/export', [PaymentReportController::class, 'export']);
});

Route::get('/media', [MediaController::class, 'index'])->middleware('tenant.permission:media.view');
Route::middleware('tenant.permission:media.upload')->group(function () {
    Route::post('/media', [MediaController::class, 'store']);
    Route::put('/media/{media}', [MediaController::class, 'update']);
    Route::delete('/media/{media}', [MediaController::class, 'destroy']);
});

Route::middleware('tenant.permission:locations.view')->group(function () {
    Route::get('/locations', [LocationController::class, 'index']);
    Route::get('/locations/{location}', [LocationController::class, 'show']);
});
Route::middleware('tenant.permission:locations.manage')->group(function () {
    Route::post('/locations', [LocationController::class, 'store'])->middleware('tenant.subscription');
    Route::put('/locations/{location}', [LocationController::class, 'update']);
    Route::patch('/locations/{location}', [LocationController::class, 'update']);
    Route::delete('/locations/{location}', [LocationController::class, 'destroy']);
});

Route::middleware('tenant.permission:inventory.view')->group(function () {
    Route::get('/inventory/levels', [InventoryController::class, 'levels']);
    Route::get('/inventory/movements', [InventoryController::class, 'movements']);
});
Route::post('/inventory/adjust', [InventoryController::class, 'adjust'])->middleware('tenant.permission:inventory.adjust');

Route::apiResource('discounts', DiscountController::class)->middleware('tenant.permission:discounts.manage')
    ->middlewareFor('store', 'tenant.subscription');

Route::middleware('tenant.permission:customers.view')->group(function () {
    Route::get('/customers', [CustomerController::class, 'index']);
    Route::get('/customers/{customer}', [CustomerController::class, 'show']);
});
Route::post('/customers/{customer}/loyalty-points', [CustomerController::class, 'updateLoyaltyPoints'])->middleware('tenant.permission:customers.manage');

Route::middleware('tenant.permission:fulfillments.view')->group(function () {
    Route::get('/fulfillments', [FulfillmentController::class, 'index']);
    Route::get('/fulfillments/{id}', [FulfillmentController::class, 'show']);
});
Route::put('/fulfillments/{id}/status', [FulfillmentController::class, 'updateStatus'])->middleware('tenant.permission:fulfillments.update_status');

// Invoice actions carry distinct permissions so a viewer cannot create, print
// or void one. Owner/admin keep the wildcard; staff have none by default.
Route::middleware('tenant.permission:invoices.view')->group(function () {
    Route::get('/invoices', [InvoiceController::class, 'index']);
    Route::get('/invoices/{invoice}', [InvoiceController::class, 'show']);
});
Route::post('/invoices', [InvoiceController::class, 'store'])
    ->middleware('tenant.permission:invoices.create');
Route::middleware('tenant.permission:invoices.print')->group(function () {
    Route::get('/invoices/{invoice}/print', [InvoiceController::class, 'print']);
    Route::get('/invoices/{invoice}/pdf', [InvoiceController::class, 'pdf']);
});
Route::post('/invoices/{invoice}/void', [InvoiceController::class, 'void'])
    ->middleware('tenant.permission:invoices.void');

Route::get('/returns', [ReturnController::class, 'index'])->middleware('tenant.permission:returns.view');
Route::post('/orders/{orderId}/returns', [ReturnController::class, 'processReturn'])->middleware('tenant.permission:returns.process');
Route::post('/returns/{returnId}/restock', [ReturnController::class, 'restockReturn'])->middleware('tenant.permission:returns.restock');

Route::middleware('tenant.permission:returns.view')->group(function () {
    Route::get('/after-sales', [AfterSaleController::class, 'index']);
    Route::get('/after-sales/report', [AfterSaleController::class, 'report']);
    Route::get('/after-sales/evidence/{id}', [AfterSaleController::class, 'evidenceFile'])->whereNumber('id');
    Route::get('/after-sales/{id}', [AfterSaleController::class, 'show'])->whereNumber('id');
});
Route::middleware('tenant.permission:returns.process')->group(function () {
    Route::post('/after-sales/{id}/decision', [AfterSaleController::class, 'decision'])->whereNumber('id');
    Route::post('/after-sales/{id}/mark-received', [AfterSaleController::class, 'markReceived'])->whereNumber('id');
    Route::post('/after-sales/{id}/inspect', [AfterSaleController::class, 'inspect'])->whereNumber('id');
    Route::post('/after-sales/{id}/exchange/ship', [AfterSaleController::class, 'shipReplacement'])->whereNumber('id');
    Route::post('/after-sales/{id}/exchange/delivered', [AfterSaleController::class, 'confirmReplacementDelivered'])->whereNumber('id');
});
Route::middleware('tenant.role:owner')->group(function () {
    Route::post('/after-sales/evidence', [AfterSaleController::class, 'uploadReceipt']);
    Route::post('/after-sales/{id}/propose-conversion', [AfterSaleController::class, 'proposeConversion'])->whereNumber('id');
    Route::patch('/after-sales/{id}/refund-amount', [AfterSaleController::class, 'adjustRefundAmount'])->whereNumber('id');
    Route::post('/after-sales/{id}/refund/start', [AfterSaleController::class, 'startRefund'])->whereNumber('id');
    Route::post('/after-sales/{id}/refund/confirm', [AfterSaleController::class, 'confirmRefund'])->whereNumber('id');
    Route::post('/after-sales/{id}/refund/failure', [AfterSaleController::class, 'reportRefundFailure'])->whereNumber('id');
    Route::post('/after-sales/{id}/refund/reconcile', [AfterSaleController::class, 'reconcileRefund'])->whereNumber('id');
});
