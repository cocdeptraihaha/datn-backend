<?php

declare(strict_types=1);

use App\Http\Controllers\Api\SuperAdmin\PlatformResourceController;
use App\Http\Controllers\Api\Tenant\AdminAccessController;
use App\Http\Controllers\Api\Tenant\BankHubConnectionController;
use App\Http\Controllers\Api\Tenant\CodSettlementController;
use App\Http\Controllers\Api\Tenant\CustomerController;
use App\Http\Controllers\Api\Tenant\DashboardController;
use App\Http\Controllers\Api\Tenant\DiscountController;
use App\Http\Controllers\Api\Tenant\FulfillmentController;
use App\Http\Controllers\Api\Tenant\InventoryController;
use App\Http\Controllers\Api\Tenant\InvoiceController;
use App\Http\Controllers\Api\Tenant\LocationController;
use App\Http\Controllers\Api\Tenant\OrderNotificationController;
use App\Http\Controllers\Api\Tenant\OrderRefundController;
use App\Http\Controllers\Api\Tenant\PaymentNoticeController;
use App\Http\Controllers\Api\Tenant\PaymentReconciliationController;
use App\Http\Controllers\Api\Tenant\PaymentReportController;
use App\Http\Controllers\Api\Tenant\ProductSpecTemplateController;
use App\Http\Controllers\Api\Tenant\ReturnController;
use App\Http\Controllers\Api\Tenant\SitePageAdminController;
use App\Http\Controllers\Api\Tenant\TenantAdminOrderController;
use App\Http\Controllers\Api\Tenant\TenantAdminProductController;
use App\Http\Controllers\Api\Tenant\TenantAdminReviewController;
use App\Http\Controllers\Api\Tenant\TenantAnnouncementController;
use App\Http\Controllers\Api\Tenant\TenantAttributeController;
use App\Http\Controllers\Api\Tenant\TenantCategoryController;
use App\Http\Controllers\Api\Tenant\TenantMediaController;
use App\Http\Controllers\Api\Tenant\TenantStaffController;
use App\Http\Controllers\Api\Tenant\TenantStaffInvitationController;
use App\Http\Controllers\Api\Tenant\TenantSubscriptionController;
use App\Http\Controllers\Api\Tenant\TenantSupportTicketController;
use Illuminate\Support\Facades\Route;

Route::get('/access-context', [AdminAccessController::class, 'show']);

Route::get('/feature-flags', [PlatformResourceController::class, 'adminFlags']);
Route::get('/announcements', [TenantAnnouncementController::class, 'index']);
Route::get('/subscription', [TenantSubscriptionController::class, 'show']);

Route::middleware('tenant.permission:orders.view')->group(function () {
    Route::get('/support-tickets', [TenantSupportTicketController::class, 'index']);
    Route::post('/support-tickets', [TenantSupportTicketController::class, 'store']);
    Route::get('/support-tickets/{ticket}', [TenantSupportTicketController::class, 'show']);
    Route::post('/support-tickets/{ticket}/messages', [TenantSupportTicketController::class, 'reply']);
});

Route::middleware('tenant.permission:site_pages.manage')->prefix('site-pages')->group(function () {
    Route::get('/', [SitePageAdminController::class, 'index']);
    Route::post('/', [SitePageAdminController::class, 'store']);
    Route::get('/{slug}/versions', [SitePageAdminController::class, 'versions']);
    Route::post('/{slug}/versions/{version}/restore', [SitePageAdminController::class, 'restoreVersion'])
        ->whereNumber('version');
    Route::get('/{slug}', [SitePageAdminController::class, 'show']);
    Route::put('/{slug}/draft', [SitePageAdminController::class, 'updateDraft']);
    Route::post('/{slug}/publish', [SitePageAdminController::class, 'publish']);
});

Route::middleware('tenant.permission:staff.manage')->group(function () {
    Route::get('/staff', [TenantStaffController::class, 'index']);

    // Đặt các route literal trước `/staff/{staff}` để không bị model binding nuốt.
    Route::get('/staff/invitations', [TenantStaffInvitationController::class, 'index']);
    Route::post('/staff/invitations', [TenantStaffInvitationController::class, 'store']);
    Route::post('/staff/invitations/{invitation}/resend', [TenantStaffInvitationController::class, 'resend']);
    Route::delete('/staff/invitations/{invitation}', [TenantStaffInvitationController::class, 'revoke']);

    Route::put('/staff/{staff}', [TenantStaffController::class, 'update']);
    Route::delete('/staff/{staff}', [TenantStaffController::class, 'destroy']);
});

Route::get('/dashboard', [DashboardController::class, 'index'])->middleware('tenant.permission:dashboard.view');

Route::middleware('tenant.role:owner')->prefix('payments/sepay-bank-hub')->group(function () {
    Route::get('/', [BankHubConnectionController::class, 'show']);
    Route::post('/link', [BankHubConnectionController::class, 'link'])->middleware('throttle:5,1');
});

Route::middleware('tenant.permission:categories.view')->group(function () {
    Route::get('/categories', [TenantCategoryController::class, 'index']);
    Route::get('/categories/{category}', [TenantCategoryController::class, 'show']);
});
Route::middleware('tenant.permission:categories.manage')->group(function () {
    Route::post('/categories', [TenantCategoryController::class, 'store']);
    Route::put('/categories/{category}', [TenantCategoryController::class, 'update']);
    Route::patch('/categories/{category}', [TenantCategoryController::class, 'update']);
    Route::delete('/categories/{category}', [TenantCategoryController::class, 'destroy']);
});

Route::middleware('tenant.permission:attributes.view')->group(function () {
    Route::get('/attributes', [TenantAttributeController::class, 'index']);
    Route::get('/attributes/{attribute}', [TenantAttributeController::class, 'show']);
});
Route::middleware('tenant.permission:attributes.manage')->group(function () {
    Route::post('/attributes', [TenantAttributeController::class, 'store']);
    Route::put('/attributes/{attribute}', [TenantAttributeController::class, 'update']);
    Route::patch('/attributes/{attribute}', [TenantAttributeController::class, 'update']);
    Route::delete('/attributes/{attribute}', [TenantAttributeController::class, 'destroy']);
    Route::post('/attributes/{id}/values', [TenantAttributeController::class, 'storeValue']);
    Route::delete('/attributes/values/{valueId}', [TenantAttributeController::class, 'destroyValue']);
});

Route::middleware('tenant.permission:products.view')->group(function () {
    Route::get('/products', [TenantAdminProductController::class, 'index']);
    Route::get('/products/{product}', [TenantAdminProductController::class, 'show']);
    Route::get('/product-spec-templates', [ProductSpecTemplateController::class, 'index']);
});
Route::middleware('tenant.permission:products.create')->post('/products', [TenantAdminProductController::class, 'store']);
Route::post('/product-spec-templates', [ProductSpecTemplateController::class, 'store']);
Route::middleware('tenant.permission:products.update')->group(function () {
    Route::patch('/product-spec-templates/{template}', [ProductSpecTemplateController::class, 'update'])->whereNumber('template');
    Route::put('/products/{product}', [TenantAdminProductController::class, 'update']);
    Route::patch('/products/{product}', [TenantAdminProductController::class, 'update']);
    Route::post('/products/{id}/variants', [TenantAdminProductController::class, 'storeVariant']);
    Route::put('/products/{id}/variants/{variantId}', [TenantAdminProductController::class, 'updateVariant']);
    Route::post('/products/{id}/images', [TenantMediaController::class, 'assignToProduct']);
    Route::patch('/products/{id}/images/{imageId}', [TenantMediaController::class, 'updateProductImage']);
    Route::delete('/products/{id}/images/{imageId}', [TenantMediaController::class, 'destroyProductImage']);
});
Route::middleware('tenant.permission:products.delete')->group(function () {
    Route::delete('/product-spec-templates/{template}', [ProductSpecTemplateController::class, 'destroy'])
        ->whereNumber('template');
    Route::delete('/products/{product}', [TenantAdminProductController::class, 'destroy']);
    Route::delete('/products/{id}/variants/{variantId}', [TenantAdminProductController::class, 'destroyVariant']);
});

Route::get('/reviews', [TenantAdminReviewController::class, 'index'])->middleware('tenant.permission:reviews.view');
Route::put('/reviews/{id}/status', [TenantAdminReviewController::class, 'updateStatus'])->middleware('tenant.permission:reviews.moderate');

Route::middleware('tenant.permission:orders.view')->group(function () {
    Route::get('/orders', [TenantAdminOrderController::class, 'index']);
    Route::get('/orders/{id}', [TenantAdminOrderController::class, 'show']);
    Route::get('/order-notifications', [OrderNotificationController::class, 'index']);
    Route::get('/order-notifications/{id}', [OrderNotificationController::class, 'show'])->whereNumber('id');
    Route::put('/order-notifications/{id}/read', [OrderNotificationController::class, 'read'])->whereNumber('id');
});
Route::put('/orders/{id}/status', [TenantAdminOrderController::class, 'updateStatus'])->middleware('tenant.permission:orders.update_status');

// COD money events are separate from the order status: collection is staff
// work, remittance is an owner/admin reconciliation step.
Route::post('/orders/{id}/cod/collection', [TenantAdminOrderController::class, 'recordCodCollection'])
    ->middleware('tenant.permission:orders.update_status');
Route::post('/orders/{id}/cod/remittance', [TenantAdminOrderController::class, 'recordCodRemittance'])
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

Route::get('/media', [TenantMediaController::class, 'index'])->middleware('tenant.permission:media.view');
Route::middleware('tenant.permission:media.upload')->group(function () {
    Route::post('/media', [TenantMediaController::class, 'store']);
    Route::put('/media/{media}', [TenantMediaController::class, 'update']);
    Route::delete('/media/{media}', [TenantMediaController::class, 'destroy']);
});

Route::middleware('tenant.permission:locations.view')->group(function () {
    Route::get('/locations', [LocationController::class, 'index']);
    Route::get('/locations/{location}', [LocationController::class, 'show']);
});
Route::middleware('tenant.permission:locations.manage')->group(function () {
    Route::post('/locations', [LocationController::class, 'store']);
    Route::put('/locations/{location}', [LocationController::class, 'update']);
    Route::patch('/locations/{location}', [LocationController::class, 'update']);
    Route::delete('/locations/{location}', [LocationController::class, 'destroy']);
});

Route::middleware('tenant.permission:inventory.view')->group(function () {
    Route::get('/inventory/levels', [InventoryController::class, 'levels']);
});
Route::post('/inventory/adjust', [InventoryController::class, 'adjust'])->middleware('tenant.permission:inventory.adjust');

Route::apiResource('discounts', DiscountController::class)->middleware('tenant.permission:discounts.manage');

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
