<?php

use App\Http\Controllers\Api\AppInstallController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BankHubIpnController;
use App\Http\Controllers\Api\MerchantStoreController;
use App\Http\Controllers\Api\MerchantSubscriptionInvoiceController;
use App\Http\Controllers\Api\SaasWebhookController;
use App\Http\Controllers\Api\StaffInvitationAcceptanceController;
use App\Http\Controllers\Api\SubscriptionController;
use App\Http\Controllers\Api\SuperAdmin\AnalyticsController;
use App\Http\Controllers\Api\SuperAdmin\AnnouncementController;
use App\Http\Controllers\Api\SuperAdmin\AuditLogController;
use App\Http\Controllers\Api\SuperAdmin\BackupController;
use App\Http\Controllers\Api\SuperAdmin\ComponentController;
use App\Http\Controllers\Api\SuperAdmin\CouponController;
use App\Http\Controllers\Api\SuperAdmin\FeatureFlagController;
use App\Http\Controllers\Api\SuperAdmin\OwnershipTransferController;
use App\Http\Controllers\Api\SuperAdmin\PaymentMonitoringController;
use App\Http\Controllers\Api\SuperAdmin\PlatformAccessController;
use App\Http\Controllers\Api\SuperAdmin\PlatformResourceController;
use App\Http\Controllers\Api\SuperAdmin\PlatformSecurityController;
use App\Http\Controllers\Api\SuperAdmin\PlatformSettingController;
use App\Http\Controllers\Api\SuperAdmin\SandboxBillingController;
use App\Http\Controllers\Api\SuperAdmin\SuperAdminAppController;
use App\Http\Controllers\Api\SuperAdmin\SuperAdminDashboardController;
use App\Http\Controllers\Api\SuperAdmin\SuperAdminPlanController;
use App\Http\Controllers\Api\SuperAdmin\SuperAdminPlatformInvoiceController;
use App\Http\Controllers\Api\SuperAdmin\SuperAdminSubscriptionController;
use App\Http\Controllers\Api\SuperAdmin\SuperAdminTenantController;
use App\Http\Controllers\Api\SuperAdmin\SuperAdminUserController;
use App\Http\Controllers\Api\SuperAdmin\SupportAccessController;
use App\Http\Controllers\Api\SuperAdmin\SupportTicketController;
use App\Http\Controllers\Api\SuperAdmin\SystemHealthController;
use App\Http\Controllers\Api\SuperAdmin\TemplateController;
use App\Http\Controllers\Api\SuperAdmin\TenantDomainController;
use App\Http\Controllers\Api\SuperAdmin\TenantExportController;
use App\Http\Controllers\Api\SuperAdmin\TransactionController;
use App\Http\Controllers\Api\SuperAdmin\UnmatchedPaymentController;
use App\Http\Middleware\EnforceSupportAccess;
use App\Http\Middleware\InitializeTenancyForAdmin;
use Illuminate\Support\Facades\Route;

// The default `api` middleware group already applies throttle:api.

Route::post('/webhooks/sepay-bank-hub', BankHubIpnController::class);
Route::middleware('host.scope:auth')->post('/webhooks/sepay-saas', SaasWebhookController::class);

// Central / Platform API routes
Route::prefix('auth')->group(function () {
    Route::middleware('host.scope:auth')->group(function () {
        Route::post('/login', [AuthController::class, 'login']);
        Route::post('/password/forgot', [AuthController::class, 'forgotPassword']);
        Route::post('/password/reset', [AuthController::class, 'resetPassword']);

        // Chấp nhận lời mời nhân viên bằng POST; mở link không tạo membership.
        Route::post('/staff-invitations/accept', StaffInvitationAcceptanceController::class);
    });

    Route::middleware('host.scope:admin')->group(function () {
        Route::post('/register', [AuthController::class, 'register']);
    });

    Route::middleware(['auth:sanctum', 'token.actor:merchant', 'host.scope:auth'])->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
    });

    // Idempotent logout: succeeds even when the token is missing or already revoked.
    Route::middleware('host.scope:auth')->post('/logout', [AuthController::class, 'logout']);

    Route::middleware(['auth:sanctum', 'token.actor:merchant', 'host.scope:admin'])->group(function () {
        Route::get('/stores', [MerchantStoreController::class, 'index']);
        Route::post('/stores', [AuthController::class, 'createStore']);
        Route::patch('/stores/{storeId}', [MerchantStoreController::class, 'update']);
        Route::delete('/stores/{storeId}', [MerchantStoreController::class, 'destroy']);
    });
});

// Merchant subscription: account-level plan required before creating a store.
Route::middleware(['auth:sanctum', 'token.actor:merchant', 'host.scope:admin'])
    ->prefix('subscription')
    ->group(function () {
        Route::get('/', [SubscriptionController::class, 'show']);
        Route::get('/plans', [SubscriptionController::class, 'plans']);
        Route::post('/trial', [SubscriptionController::class, 'trial']);
        Route::post('/subscribe', [SubscriptionController::class, 'subscribe']);

        Route::get('/invoices', [MerchantSubscriptionInvoiceController::class, 'index']);
        Route::post('/invoices', [MerchantSubscriptionInvoiceController::class, 'store']);
        Route::get('/invoices/{invoice}', [MerchantSubscriptionInvoiceController::class, 'show']);
        Route::get('/invoices/{invoice}/payment-instructions', [MerchantSubscriptionInvoiceController::class, 'instructions']);
    });

// Merchant admin APIs run on the root host and resolve the tenant from the user.
Route::middleware([
    'host.scope:admin',
    'auth:sanctum',
    'token.actor:merchant',
    InitializeTenancyForAdmin::class,
    EnforceSupportAccess::class,
    'platform.maintenance:merchant_admin',
    'tenant.writable',
    'tenant.role:owner,admin,staff',
])->prefix('admin')->group(base_path('routes/admin.php'));

// Super Admin APIs
Route::middleware(['host.scope:platform', 'auth:sanctum', 'token.actor:merchant', 'superadmin'])->prefix('superadmin')->group(function () {
    Route::get('/access-context', [PlatformAccessController::class, 'show']);
    Route::get('/roles', [PlatformAccessController::class, 'roles'])->middleware('platform.permission:platform.view');

    Route::get('/dashboard', [SuperAdminDashboardController::class, 'index'])->middleware('platform.permission:platform.view');
    Route::get('/analytics', [AnalyticsController::class, 'report'])->middleware('platform.permission:platform.view');

    // Audit logs (append-only; no write endpoints)
    Route::middleware('platform.permission:audit.view')->group(function () {
        Route::get('/audit-logs', [AuditLogController::class, 'index']);
        Route::get('/audit-logs/{auditLog}', [AuditLogController::class, 'show']);
    });

    // Tenant management
    Route::middleware('platform.permission:tenants.view')->group(function () {
        Route::get('/tenants', [SuperAdminTenantController::class, 'index']);
        // Must stay before /tenants/{id}
        Route::get('/tenants/export', TenantExportController::class);
        Route::get('/tenants/{id}', [SuperAdminTenantController::class, 'show']);
        Route::get('/tenants/{id}/subscriptions', [SuperAdminTenantController::class, 'subscriptions']);
        Route::get('/tenants/{id}/status-history', [SuperAdminTenantController::class, 'statusHistory']);
        Route::get('/tenants/{id}/domains', [TenantDomainController::class, 'forTenant']);
        Route::get('/domains', [TenantDomainController::class, 'index']);
        Route::get('/tenants/{id}/transfer-owner/preview', [OwnershipTransferController::class, 'preview']);
        Route::get('/tenants/{id}/usage', [PlatformResourceController::class, 'forTenant']);
        Route::get('/tenants/{id}/feature-flags', [PlatformResourceController::class, 'tenantFlags']);
    });

    Route::middleware('platform.permission:tenants.manage')->group(function () {
        Route::post('/tenants', [SuperAdminTenantController::class, 'store']);
        Route::put('/tenants/{id}/status', [SuperAdminTenantController::class, 'updateStatus']);
        Route::post('/tenants/{id}/domains', [TenantDomainController::class, 'store']);
        Route::post('/domains/{domain}/verify', [TenantDomainController::class, 'verify']);
        Route::post('/domains/{domain}/check-ssl', [TenantDomainController::class, 'checkSsl']);
        Route::delete('/domains/{domain}', [TenantDomainController::class, 'destroy']);
        Route::post('/tenants/{id}/transfer-owner', [OwnershipTransferController::class, 'execute']);
    });

    // Subscriptions & SaaS Plans
    Route::middleware('platform.permission:subscriptions.view')->group(function () {
        Route::get('/subscriptions', [SuperAdminSubscriptionController::class, 'index']);
        Route::get('/plans', [SuperAdminPlanController::class, 'index']);
        Route::get('/plans/{plan}', [SuperAdminPlanController::class, 'show']);
    });

    Route::middleware('platform.permission:subscriptions.manage')->group(function () {
        Route::post('/tenants/{id}/subscription', [SuperAdminTenantController::class, 'updateSubscription']);
        Route::post('/subscriptions/{subscription}/renew', [SuperAdminSubscriptionController::class, 'renew']);
        Route::post('/subscriptions/{subscription}/cancel', [SuperAdminSubscriptionController::class, 'cancel']);
        Route::post('/subscriptions/{subscription}/expire', [SuperAdminSubscriptionController::class, 'expire']);

        Route::post('/plans', [SuperAdminPlanController::class, 'store']);
        Route::put('/plans/{plan}', [SuperAdminPlanController::class, 'update']);
        Route::delete('/plans/{plan}', [SuperAdminPlanController::class, 'destroy']);
    });

    // Apps (platform OAuth clients)
    Route::middleware('platform.permission:apps.view')->group(function () {
        Route::get('/apps', [SuperAdminAppController::class, 'index']);
        Route::get('/apps/{app}', [SuperAdminAppController::class, 'show']);
    });

    Route::middleware('platform.permission:apps.manage')->group(function () {
        Route::post('/apps', [SuperAdminAppController::class, 'store']);
        Route::put('/apps/{app}', [SuperAdminAppController::class, 'update']);
        Route::delete('/apps/{app}', [SuperAdminAppController::class, 'destroy']);
    });

    // Billing & Invoices (sandbox SePay SaaS)
    Route::middleware('platform.permission:billing.view')->group(function () {
        Route::get('/invoices', [SuperAdminPlatformInvoiceController::class, 'index']);
        Route::get('/invoices/{invoice}', [SuperAdminPlatformInvoiceController::class, 'show']);
        Route::get('/invoices/{invoice}/pdf', [SuperAdminPlatformInvoiceController::class, 'pdf']);
        Route::get('/invoices/{invoice}/reconcile', [SuperAdminPlatformInvoiceController::class, 'reconcile']);
        Route::get('/invoices/{invoice}/payment-instructions', [SuperAdminPlatformInvoiceController::class, 'paymentInstructions']);
        Route::get('/transactions', [TransactionController::class, 'index']);
        Route::get('/transactions/{transaction}', [TransactionController::class, 'show']);
        Route::get('/coupons', [CouponController::class, 'index']);
        Route::get('/coupons/{coupon}', [CouponController::class, 'show']);
        Route::get('/billing/reconciliation', [TransactionController::class, 'reconciliation']);
    });

    Route::middleware('platform.permission:billing.manage')->group(function () {
        Route::post('/invoices', [SuperAdminPlatformInvoiceController::class, 'store']);
        Route::post('/invoices/{invoice}/pay', [SuperAdminPlatformInvoiceController::class, 'pay']);
        Route::post('/invoices/{invoice}/refund', [SuperAdminPlatformInvoiceController::class, 'refund']);
        Route::post('/billing/sepay-sandbox/events', [SandboxBillingController::class, 'event']);
        Route::post('/coupons', [CouponController::class, 'store']);
        Route::put('/coupons/{coupon}', [CouponController::class, 'update']);
        Route::delete('/coupons/{coupon}', [CouponController::class, 'destroy']);
    });

    // Platform users & security
    Route::middleware('platform.permission:users.view')->group(function () {
        Route::get('/users', [SuperAdminUserController::class, 'index']);
        Route::get('/users/{user}', [PlatformSecurityController::class, 'show']);
        Route::get('/users/{user}/sessions', [PlatformSecurityController::class, 'sessions']);
        Route::get('/security/login-attempts', [PlatformSecurityController::class, 'loginAttempts']);
    });

    Route::middleware('platform.permission:users.manage')->group(function () {
        Route::post('/users', [SuperAdminUserController::class, 'store']);
        Route::put('/users/{user}', [SuperAdminUserController::class, 'update']);
        Route::put('/users/{user}/super-admin', [SuperAdminUserController::class, 'toggleSuperAdmin']);
        Route::post('/users/{user}/verify-email', [PlatformSecurityController::class, 'verifyEmail']);
        Route::put('/users/{user}/lock', [PlatformSecurityController::class, 'lock']);
        Route::post('/users/{user}/unlock', [PlatformSecurityController::class, 'unlock']);
        Route::delete('/users/{user}/sessions/{tokenId}', [PlatformSecurityController::class, 'revokeSession'])->whereNumber('tokenId');
        Route::delete('/users/{user}/sessions', [PlatformSecurityController::class, 'revokeAllSessions']);
    });

    Route::put('/users/{user}/platform-role', [PlatformSecurityController::class, 'updateRole'])->middleware('platform.permission:roles.manage');

    // Settings
    Route::middleware('platform.permission:settings.view')->group(function () {
        Route::get('/settings', [PlatformSettingController::class, 'index']);
        Route::get('/settings/history', [PlatformSettingController::class, 'history']);
    });
    Route::middleware('platform.permission:settings.manage')->group(function () {
        Route::put('/settings', [PlatformSettingController::class, 'update']);
        Route::post('/settings/history/{history}/restore', [PlatformSettingController::class, 'restore'])->whereNumber('history');
        Route::post('/settings/test-email', [PlatformSettingController::class, 'testEmail']);
    });

    // Templates & components (Puck)
    Route::middleware('platform.permission:templates.view')->group(function () {
        Route::get('/templates', [TemplateController::class, 'index']);
        Route::get('/templates/{template}', [TemplateController::class, 'show']);
        Route::get('/components', [ComponentController::class, 'index']);
    });
    Route::middleware('platform.permission:templates.manage')->group(function () {
        Route::post('/templates', [TemplateController::class, 'store']);
        Route::put('/templates/{template}', [TemplateController::class, 'update']);
        Route::delete('/templates/{template}', [TemplateController::class, 'destroy']);
        Route::post('/templates/{template}/publish', [TemplateController::class, 'publish']);
        Route::post('/templates/{template}/hide', [TemplateController::class, 'hide']);
        Route::post('/templates/{template}/set-default', [TemplateController::class, 'setDefault']);
        Route::post('/templates/{template}/versions/{version}/restore', [TemplateController::class, 'restoreVersion'])->whereNumber('version');
        Route::put('/components/{component}', [ComponentController::class, 'update']);
    });

    // Payment monitoring (shop VietQR/SePay)
    Route::middleware('platform.permission:operations.view')->group(function () {
        Route::get('/payment-monitoring', [PaymentMonitoringController::class, 'index']);
        Route::get('/payment-monitoring/{tenantId}', [PaymentMonitoringController::class, 'show']);
        Route::get('/payments/unmatched', [UnmatchedPaymentController::class, 'index']);
        Route::get('/resources', [PlatformResourceController::class, 'overview']);
        Route::get('/resources/{id}', [PlatformResourceController::class, 'forTenant']);
    });

    Route::middleware('platform.permission:operations.manage')->group(function () {
        Route::put('/tenants/{id}/limits', [PlatformResourceController::class, 'updateLimits']);
        Route::put('/tenants/{id}/feature-flags', [PlatformResourceController::class, 'updateTenantFlags']);
    });

    // Support tickets
    Route::middleware('platform.permission:tickets.view')->group(function () {
        Route::get('/support-tickets', [SupportTicketController::class, 'index']);
        Route::get('/support-tickets/{ticket}', [SupportTicketController::class, 'show']);
    });
    Route::middleware('platform.permission:tickets.manage')->group(function () {
        Route::post('/support-tickets/{ticket}/assign', [SupportTicketController::class, 'assign']);
        Route::post('/support-tickets/{ticket}/messages', [SupportTicketController::class, 'message']);
        Route::post('/support-tickets/{ticket}/close', [SupportTicketController::class, 'close']);
        Route::post('/support-tickets/{ticket}/reopen', [SupportTicketController::class, 'reopen']);
    });

    // Announcements
    Route::middleware('platform.permission:announcements.view')->group(function () {
        Route::get('/announcements', [AnnouncementController::class, 'index']);
        Route::get('/announcements/{announcement}', [AnnouncementController::class, 'show']);
    });
    Route::middleware('platform.permission:announcements.manage')->group(function () {
        Route::post('/announcements', [AnnouncementController::class, 'store']);
        Route::post('/announcements/{announcement}/publish', [AnnouncementController::class, 'publish']);
        Route::post('/announcements/{announcement}/revoke', [AnnouncementController::class, 'revoke']);
    });

    // Feature flags
    Route::middleware('platform.permission:flags.view')->group(function () {
        Route::get('/feature-flags', [FeatureFlagController::class, 'index']);
        Route::get('/feature-flags/{featureFlag}', [FeatureFlagController::class, 'show']);
    });
    Route::middleware('platform.permission:flags.manage')->group(function () {
        Route::post('/feature-flags', [FeatureFlagController::class, 'store']);
        Route::put('/feature-flags/{featureFlag}', [FeatureFlagController::class, 'update']);
        Route::delete('/feature-flags/{featureFlag}', [FeatureFlagController::class, 'destroy']);
    });

    // System health & backups
    Route::get('/system-health', [SystemHealthController::class, 'index'])->middleware('platform.permission:system.health.view');
    Route::post('/system-health/check', [SystemHealthController::class, 'check'])->middleware('platform.permission:system.health.view');
    Route::middleware('platform.permission:backups.view')->group(function () {
        Route::get('/backups', [BackupController::class, 'index']);
        Route::get('/backups/{backup}', [BackupController::class, 'show']);
    });
    Route::middleware('platform.permission:backups.manage')->group(function () {
        Route::post('/backups', [BackupController::class, 'store']);
        Route::post('/backups/{backup}/restore-drill', [BackupController::class, 'restoreDrill']);
    });

    // Controlled support access (impersonation)
    Route::middleware('platform.permission:support.access')->group(function () {
        Route::get('/support-access', [SupportAccessController::class, 'index']);
        Route::post('/support-access', [SupportAccessController::class, 'store']);
        Route::get('/support-access/{supportAccess}', [SupportAccessController::class, 'show']);
        Route::get('/support-access/{supportAccess}/workspace', [SupportAccessController::class, 'workspace']);
        Route::post('/support-access/{supportAccess}/end', [SupportAccessController::class, 'end']);
    });
});

// App installation API
Route::post('/apps/install', [AppInstallController::class, 'install']);
