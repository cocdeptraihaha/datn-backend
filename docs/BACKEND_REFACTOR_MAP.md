# Đối chiếu file backend tại 42c45cd

[Kế hoạch R0–R8](BACKEND_REFACTOR_PLAN.md) · [Bằng chứng R0](BACKEND_REFACTOR_BASELINE.md) · 364 file PHP trong app · 48 đường dẫn mới dự kiến · 316 đường dẫn giữ nguyên.

Đây là phân loại sơ bộ phục vụ duyệt thiết kế. Dòng giữ đường dẫn vẫn có thể cần sửa import. R0 kiểm tra lại bằng route:list, middleware, alias, binding và nơi dùng thực tế. Cột route lấy từ tên class xuất hiện trong các file routes. Các lớp dự kiến tạo mới được mô tả riêng trong kế hoạch.

## Xác minh tại R0 (19/12/2026)

- 364 dòng khớp 1-1 với 364 file PHP tại HEAD `42c45cd`; 62 Services, 86 Models (gồm Concerns), 40 controller `Api/Tenant`. 48 đường dẫn đổi gồm 36 controller, 4 request, 8 service; 48 đường dẫn đích chưa tồn tại tại HEAD và không trùng FQCN.
- Route action mapping: `php artisan route:list --json` có 292 route (110 admin, 37 tenant, 118 superadmin, 23 central, 4 closure), 39/40 controller `Tenant` có route; `TenantAdminController` không có route và không được tham chiếu tại HEAD. 36 controller đổi khớp middleware đích: 26 đích `Merchant/*` đều có `InitializeTenancyForAdmin`; 10 đích `Storefront/*` đều có `InitializeTenancyByDomain`. Không đổi middleware.
- Giữ nguyên theo bảng: `InvoiceController` (admin 6 + tenant 1), `PaymentNoticeController` (admin 1 + tenant 1), `TenantCategoryController` (admin 6 + tenant 1; `index` dùng ở cả hai), `TenantAdminController`.
- Nơi gọi ngoài routes cần sửa cùng lượt ở R5: `tests/Feature/OrderRefundAndCodSettlementTest.php` (import `CodSettlementController`, `OrderRefundController`) và `tests/Feature/Contract/PaymentReconciliationContractTest.php` (import `PaymentReconciliationController`).
- 4 request đổi chỉ được dùng trong `TenantAdminProductController`; an toàn khi chuyển ở R5. Service đổi không có binding thủ công hoặc chuỗi FQCN trong providers/config/database/routes; tham chiếu chính cần cập nhật khi chuyển: `SitePageService` trong 2 request và `TemplateService`, `SitePageDiff` trong test, `ProductVariantService` trong `TenantAdminProductController`.
- Không cần sửa dòng phân loại nào. Dòng `Services/Tenant/ProductVariantService.php → Services/Catalog/ProductVariantService.php` đúng với HEAD (nguồn tồn tại, đích chưa có). Khoảng trống test và số liệu đầy đủ ghi ở [BACKEND_REFACTOR_BASELINE.md](BACKEND_REFACTOR_BASELINE.md).

| Đợt | Hiện tại trong app | Đích trong app | Lý do hoặc bước kiểm tra |
|---|---|---|---|
| R0 | [Console/Commands/AggregateTenantDailyMetrics.php](../app/Console/Commands/AggregateTenantDailyMetrics.php) | Giữ | Giữ cấu trúc |
| R0 | [Console/Commands/CheckBankHubDelivery.php](../app/Console/Commands/CheckBankHubDelivery.php) | Giữ | Giữ cấu trúc |
| R0 | [Console/Commands/ExpireBankHubPayments.php](../app/Console/Commands/ExpireBankHubPayments.php) | Giữ | Giữ cấu trúc |
| R0 | [Console/Commands/LiftExpiredSuspensions.php](../app/Console/Commands/LiftExpiredSuspensions.php) | Giữ | Giữ cấu trúc |
| R0 | [Console/Commands/ProcessSubscriptions.php](../app/Console/Commands/ProcessSubscriptions.php) | Giữ | Giữ cấu trúc |
| R0 | [Console/Commands/PublishDueAnnouncements.php](../app/Console/Commands/PublishDueAnnouncements.php) | Giữ | Giữ cấu trúc |
| R0 | [Console/Commands/RebaseTenantDomains.php](../app/Console/Commands/RebaseTenantDomains.php) | Giữ | Giữ cấu trúc |
| R0 | [Console/Commands/RebuildProductEmbeddings.php](../app/Console/Commands/RebuildProductEmbeddings.php) | Giữ | Giữ cấu trúc |
| R0 | [Console/Commands/ReplenishTenantPool.php](../app/Console/Commands/ReplenishTenantPool.php) | Giữ | Giữ cấu trúc |
| R0 | [Console/Commands/SeedDemoCatalog.php](../app/Console/Commands/SeedDemoCatalog.php) | Giữ | Giữ cấu trúc |
| R0 | [Console/Commands/SeedFullDemo.php](../app/Console/Commands/SeedFullDemo.php) | Giữ | Giữ cấu trúc |
| R0 | [Console/Commands/VerifySitePageIsolation.php](../app/Console/Commands/VerifySitePageIsolation.php) | Giữ | Giữ cấu trúc |
| R0 | [Exceptions/CheckoutException.php](../app/Exceptions/CheckoutException.php) | Giữ | Giữ cấu trúc |
| R0 | [Exceptions/SitePageVersionConflict.php](../app/Exceptions/SitePageVersionConflict.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/AppInstallController.php](../app/Http/Controllers/Api/AppInstallController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/AuthController.php](../app/Http/Controllers/Api/AuthController.php) | Giữ | Giữ cấu trúc |
| R3 | [Http/Controllers/Api/BankHubIpnController.php](../app/Http/Controllers/Api/BankHubIpnController.php) | Giữ | Rà đối soát, giữ giao thức IPN |
| R0 | [Http/Controllers/Api/MerchantStoreController.php](../app/Http/Controllers/Api/MerchantStoreController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/MerchantSubscriptionInvoiceController.php](../app/Http/Controllers/Api/MerchantSubscriptionInvoiceController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SaasWebhookController.php](../app/Http/Controllers/Api/SaasWebhookController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/StaffInvitationAcceptanceController.php](../app/Http/Controllers/Api/StaffInvitationAcceptanceController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SubscriptionController.php](../app/Http/Controllers/Api/SubscriptionController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SuperAdmin/AnalyticsController.php](../app/Http/Controllers/Api/SuperAdmin/AnalyticsController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SuperAdmin/AnnouncementController.php](../app/Http/Controllers/Api/SuperAdmin/AnnouncementController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SuperAdmin/AuditLogController.php](../app/Http/Controllers/Api/SuperAdmin/AuditLogController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SuperAdmin/BackupController.php](../app/Http/Controllers/Api/SuperAdmin/BackupController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SuperAdmin/ComponentController.php](../app/Http/Controllers/Api/SuperAdmin/ComponentController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SuperAdmin/CouponController.php](../app/Http/Controllers/Api/SuperAdmin/CouponController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SuperAdmin/FeatureFlagController.php](../app/Http/Controllers/Api/SuperAdmin/FeatureFlagController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SuperAdmin/OwnershipTransferController.php](../app/Http/Controllers/Api/SuperAdmin/OwnershipTransferController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SuperAdmin/PaymentMonitoringController.php](../app/Http/Controllers/Api/SuperAdmin/PaymentMonitoringController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SuperAdmin/PlatformAccessController.php](../app/Http/Controllers/Api/SuperAdmin/PlatformAccessController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SuperAdmin/PlatformResourceController.php](../app/Http/Controllers/Api/SuperAdmin/PlatformResourceController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SuperAdmin/PlatformSecurityController.php](../app/Http/Controllers/Api/SuperAdmin/PlatformSecurityController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SuperAdmin/PlatformSettingController.php](../app/Http/Controllers/Api/SuperAdmin/PlatformSettingController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SuperAdmin/SandboxBillingController.php](../app/Http/Controllers/Api/SuperAdmin/SandboxBillingController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SuperAdmin/SuperAdminAppController.php](../app/Http/Controllers/Api/SuperAdmin/SuperAdminAppController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SuperAdmin/SuperAdminDashboardController.php](../app/Http/Controllers/Api/SuperAdmin/SuperAdminDashboardController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SuperAdmin/SuperAdminPlanController.php](../app/Http/Controllers/Api/SuperAdmin/SuperAdminPlanController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SuperAdmin/SuperAdminPlatformInvoiceController.php](../app/Http/Controllers/Api/SuperAdmin/SuperAdminPlatformInvoiceController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SuperAdmin/SuperAdminSubscriptionController.php](../app/Http/Controllers/Api/SuperAdmin/SuperAdminSubscriptionController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SuperAdmin/SuperAdminTenantController.php](../app/Http/Controllers/Api/SuperAdmin/SuperAdminTenantController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SuperAdmin/SuperAdminUserController.php](../app/Http/Controllers/Api/SuperAdmin/SuperAdminUserController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SuperAdmin/SupportAccessController.php](../app/Http/Controllers/Api/SuperAdmin/SupportAccessController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SuperAdmin/SupportTicketController.php](../app/Http/Controllers/Api/SuperAdmin/SupportTicketController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SuperAdmin/SystemHealthController.php](../app/Http/Controllers/Api/SuperAdmin/SystemHealthController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SuperAdmin/TemplateController.php](../app/Http/Controllers/Api/SuperAdmin/TemplateController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SuperAdmin/TenantDomainController.php](../app/Http/Controllers/Api/SuperAdmin/TenantDomainController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SuperAdmin/TenantExportController.php](../app/Http/Controllers/Api/SuperAdmin/TenantExportController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SuperAdmin/TransactionController.php](../app/Http/Controllers/Api/SuperAdmin/TransactionController.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Controllers/Api/SuperAdmin/UnmatchedPaymentController.php](../app/Http/Controllers/Api/SuperAdmin/UnmatchedPaymentController.php) | Giữ | Giữ cấu trúc |
| R5 | [Http/Controllers/Api/Tenant/AdminAccessController.php](../app/Http/Controllers/Api/Tenant/AdminAccessController.php) | `Http/Controllers/Api/Merchant/AdminAccessController.php` | Route admin |
| R5 | [Http/Controllers/Api/Tenant/BankHubCheckoutController.php](../app/Http/Controllers/Api/Tenant/BankHubCheckoutController.php) | `Http/Controllers/Api/Storefront/BankHubCheckoutController.php` | Route tenant |
| R5 | [Http/Controllers/Api/Tenant/BankHubConnectionController.php](../app/Http/Controllers/Api/Tenant/BankHubConnectionController.php) | `Http/Controllers/Api/Merchant/BankHubConnectionController.php` | Route admin |
| R5 | [Http/Controllers/Api/Tenant/CodSettlementController.php](../app/Http/Controllers/Api/Tenant/CodSettlementController.php) | `Http/Controllers/Api/Merchant/CodSettlementController.php` | Route admin |
| R5 | [Http/Controllers/Api/Tenant/CustomerAccountController.php](../app/Http/Controllers/Api/Tenant/CustomerAccountController.php) | `Http/Controllers/Api/Storefront/CustomerAccountController.php` | Route tenant |
| R5 | [Http/Controllers/Api/Tenant/CustomerAuthController.php](../app/Http/Controllers/Api/Tenant/CustomerAuthController.php) | `Http/Controllers/Api/Storefront/CustomerAuthController.php` | Route tenant |
| R5 | [Http/Controllers/Api/Tenant/CustomerController.php](../app/Http/Controllers/Api/Tenant/CustomerController.php) | `Http/Controllers/Api/Merchant/CustomerController.php` | Route admin |
| R5 | [Http/Controllers/Api/Tenant/DashboardController.php](../app/Http/Controllers/Api/Tenant/DashboardController.php) | `Http/Controllers/Api/Merchant/DashboardController.php` | Route admin |
| R5 | [Http/Controllers/Api/Tenant/DiscountController.php](../app/Http/Controllers/Api/Tenant/DiscountController.php) | `Http/Controllers/Api/Merchant/DiscountController.php` | Route admin |
| R5 | [Http/Controllers/Api/Tenant/FulfillmentController.php](../app/Http/Controllers/Api/Tenant/FulfillmentController.php) | `Http/Controllers/Api/Merchant/FulfillmentController.php` | Route admin |
| R5 | [Http/Controllers/Api/Tenant/InventoryController.php](../app/Http/Controllers/Api/Tenant/InventoryController.php) | `Http/Controllers/Api/Merchant/InventoryController.php` | Route admin |
| R5 | [Http/Controllers/Api/Tenant/InvoiceController.php](../app/Http/Controllers/Api/Tenant/InvoiceController.php) | Giữ | Route admin, tenant · giữ, rà theo action |
| R5 | [Http/Controllers/Api/Tenant/LocationController.php](../app/Http/Controllers/Api/Tenant/LocationController.php) | `Http/Controllers/Api/Merchant/LocationController.php` | Route admin |
| R5 | [Http/Controllers/Api/Tenant/OrderNotificationController.php](../app/Http/Controllers/Api/Tenant/OrderNotificationController.php) | `Http/Controllers/Api/Merchant/OrderNotificationController.php` | Route admin |
| R5 | [Http/Controllers/Api/Tenant/OrderRefundController.php](../app/Http/Controllers/Api/Tenant/OrderRefundController.php) | `Http/Controllers/Api/Merchant/OrderRefundController.php` | Route admin |
| R5 | [Http/Controllers/Api/Tenant/PaymentNoticeController.php](../app/Http/Controllers/Api/Tenant/PaymentNoticeController.php) | Giữ | Route admin, tenant · giữ, rà theo action |
| R5 | [Http/Controllers/Api/Tenant/PaymentReconciliationController.php](../app/Http/Controllers/Api/Tenant/PaymentReconciliationController.php) | `Http/Controllers/Api/Merchant/PaymentReconciliationController.php` | Route admin |
| R5 | [Http/Controllers/Api/Tenant/PaymentReportController.php](../app/Http/Controllers/Api/Tenant/PaymentReportController.php) | `Http/Controllers/Api/Merchant/PaymentReportController.php` | Route admin |
| R5 | [Http/Controllers/Api/Tenant/PaymentResumeController.php](../app/Http/Controllers/Api/Tenant/PaymentResumeController.php) | `Http/Controllers/Api/Storefront/PaymentResumeController.php` | Route tenant |
| R5 | [Http/Controllers/Api/Tenant/ProductSpecTemplateController.php](../app/Http/Controllers/Api/Tenant/ProductSpecTemplateController.php) | `Http/Controllers/Api/Merchant/ProductSpecTemplateController.php` | Route admin |
| R5 | [Http/Controllers/Api/Tenant/ReturnController.php](../app/Http/Controllers/Api/Tenant/ReturnController.php) | `Http/Controllers/Api/Merchant/ReturnController.php` | Route admin |
| R5 | [Http/Controllers/Api/Tenant/SitePageAdminController.php](../app/Http/Controllers/Api/Tenant/SitePageAdminController.php) | `Http/Controllers/Api/Merchant/SitePageAdminController.php` | Route admin |
| R5 | [Http/Controllers/Api/Tenant/SitePageController.php](../app/Http/Controllers/Api/Tenant/SitePageController.php) | `Http/Controllers/Api/Storefront/SitePageController.php` | Route tenant |
| R5 | [Http/Controllers/Api/Tenant/TenantAdminController.php](../app/Http/Controllers/Api/Tenant/TenantAdminController.php) | Giữ | Chưa thấy route trực tiếp, rà dashboard và nơi gọi động |
| R5 | [Http/Controllers/Api/Tenant/TenantAdminOrderController.php](../app/Http/Controllers/Api/Tenant/TenantAdminOrderController.php) | `Http/Controllers/Api/Merchant/OrderController.php` | Route admin |
| R1 → R5 | [Http/Controllers/Api/Tenant/TenantAdminProductController.php](../app/Http/Controllers/Api/Tenant/TenantAdminProductController.php) | `Http/Controllers/Api/Merchant/ProductController.php` | Route admin |
| R5 | [Http/Controllers/Api/Tenant/TenantAdminReviewController.php](../app/Http/Controllers/Api/Tenant/TenantAdminReviewController.php) | `Http/Controllers/Api/Merchant/ReviewController.php` | Route admin |
| R5 | [Http/Controllers/Api/Tenant/TenantAnnouncementController.php](../app/Http/Controllers/Api/Tenant/TenantAnnouncementController.php) | `Http/Controllers/Api/Merchant/AnnouncementController.php` | Route admin |
| R5 | [Http/Controllers/Api/Tenant/TenantAttributeController.php](../app/Http/Controllers/Api/Tenant/TenantAttributeController.php) | `Http/Controllers/Api/Merchant/AttributeController.php` | Route admin |
| R5 | [Http/Controllers/Api/Tenant/TenantCartController.php](../app/Http/Controllers/Api/Tenant/TenantCartController.php) | `Http/Controllers/Api/Storefront/CartController.php` | Route tenant |
| R5 | [Http/Controllers/Api/Tenant/TenantCategoryController.php](../app/Http/Controllers/Api/Tenant/TenantCategoryController.php) | Giữ | Route admin, tenant · giữ, rà theo action |
| R3 → R5 | [Http/Controllers/Api/Tenant/TenantCheckoutController.php](../app/Http/Controllers/Api/Tenant/TenantCheckoutController.php) | `Http/Controllers/Api/Storefront/CheckoutController.php` | Route tenant |
| R5 | [Http/Controllers/Api/Tenant/TenantInfoController.php](../app/Http/Controllers/Api/Tenant/TenantInfoController.php) | `Http/Controllers/Api/Storefront/InfoController.php` | Route tenant |
| R5 | [Http/Controllers/Api/Tenant/TenantMediaController.php](../app/Http/Controllers/Api/Tenant/TenantMediaController.php) | `Http/Controllers/Api/Merchant/MediaController.php` | Route admin |
| R5 | [Http/Controllers/Api/Tenant/TenantProductController.php](../app/Http/Controllers/Api/Tenant/TenantProductController.php) | `Http/Controllers/Api/Storefront/ProductController.php` | Route tenant |
| R5 | [Http/Controllers/Api/Tenant/TenantReviewController.php](../app/Http/Controllers/Api/Tenant/TenantReviewController.php) | `Http/Controllers/Api/Storefront/ReviewController.php` | Route tenant |
| R5 | [Http/Controllers/Api/Tenant/TenantStaffController.php](../app/Http/Controllers/Api/Tenant/TenantStaffController.php) | `Http/Controllers/Api/Merchant/StaffController.php` | Route admin |
| R5 | [Http/Controllers/Api/Tenant/TenantStaffInvitationController.php](../app/Http/Controllers/Api/Tenant/TenantStaffInvitationController.php) | `Http/Controllers/Api/Merchant/StaffInvitationController.php` | Route admin |
| R5 | [Http/Controllers/Api/Tenant/TenantSubscriptionController.php](../app/Http/Controllers/Api/Tenant/TenantSubscriptionController.php) | `Http/Controllers/Api/Merchant/SubscriptionController.php` | Route admin |
| R5 | [Http/Controllers/Api/Tenant/TenantSupportTicketController.php](../app/Http/Controllers/Api/Tenant/TenantSupportTicketController.php) | `Http/Controllers/Api/Merchant/SupportTicketController.php` | Route admin |
| R0 | [Http/Controllers/Controller.php](../app/Http/Controllers/Controller.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Middleware/AuthenticateCustomer.php](../app/Http/Middleware/AuthenticateCustomer.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Middleware/CheckTenantPermission.php](../app/Http/Middleware/CheckTenantPermission.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Middleware/CheckTenantRole.php](../app/Http/Middleware/CheckTenantRole.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Middleware/EnforceSupportAccess.php](../app/Http/Middleware/EnforceSupportAccess.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Middleware/EnforceTenantNotSuspended.php](../app/Http/Middleware/EnforceTenantNotSuspended.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Middleware/EnsureHostScope.php](../app/Http/Middleware/EnsureHostScope.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Middleware/EnsureIsSuperAdmin.php](../app/Http/Middleware/EnsureIsSuperAdmin.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Middleware/EnsureMaintenanceMode.php](../app/Http/Middleware/EnsureMaintenanceMode.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Middleware/EnsurePlatformPermission.php](../app/Http/Middleware/EnsurePlatformPermission.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Middleware/EnsureTenantOpenForSales.php](../app/Http/Middleware/EnsureTenantOpenForSales.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Middleware/IdempotencyMiddleware.php](../app/Http/Middleware/IdempotencyMiddleware.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Middleware/InitializeTenancyForAdmin.php](../app/Http/Middleware/InitializeTenancyForAdmin.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Middleware/RecordApiMetrics.php](../app/Http/Middleware/RecordApiMetrics.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Middleware/RestrictTokenActor.php](../app/Http/Middleware/RestrictTokenActor.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Middleware/ServerTiming.php](../app/Http/Middleware/ServerTiming.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Middleware/UseRequestedTenantHost.php](../app/Http/Middleware/UseRequestedTenantHost.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Requests/Api/AppInstallRequest.php](../app/Http/Requests/Api/AppInstallRequest.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Requests/Api/ForgotPasswordRequest.php](../app/Http/Requests/Api/ForgotPasswordRequest.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Requests/Api/LoginRequest.php](../app/Http/Requests/Api/LoginRequest.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Requests/Api/RegisterRequest.php](../app/Http/Requests/Api/RegisterRequest.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Requests/Api/ResetPasswordRequest.php](../app/Http/Requests/Api/ResetPasswordRequest.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Requests/Api/StaffInvitationAcceptRequest.php](../app/Http/Requests/Api/StaffInvitationAcceptRequest.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Requests/Api/StoreCreationRequest.php](../app/Http/Requests/Api/StoreCreationRequest.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Requests/Api/SubscriptionPlanRequest.php](../app/Http/Requests/Api/SubscriptionPlanRequest.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Requests/SuperAdmin/StorePlanRequest.php](../app/Http/Requests/SuperAdmin/StorePlanRequest.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Requests/SuperAdmin/ToggleSuperAdminRequest.php](../app/Http/Requests/SuperAdmin/ToggleSuperAdminRequest.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Requests/SuperAdmin/UpdatePlanRequest.php](../app/Http/Requests/SuperAdmin/UpdatePlanRequest.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Requests/SuperAdmin/UpdateTenantStatusRequest.php](../app/Http/Requests/SuperAdmin/UpdateTenantStatusRequest.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Requests/SuperAdmin/UpdateTenantSubscriptionRequest.php](../app/Http/Requests/SuperAdmin/UpdateTenantSubscriptionRequest.php) | Giữ | Giữ cấu trúc |
| R5 | [Http/Requests/Tenant/AddCartItemRequest.php](../app/Http/Requests/Tenant/AddCartItemRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/AdjustInventoryRequest.php](../app/Http/Requests/Tenant/AdjustInventoryRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/AssignProductImageRequest.php](../app/Http/Requests/Tenant/AssignProductImageRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/CreateSitePageRequest.php](../app/Http/Requests/Tenant/CreateSitePageRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/ListInventoryLevelsRequest.php](../app/Http/Requests/Tenant/ListInventoryLevelsRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/PlaceOrderRequest.php](../app/Http/Requests/Tenant/PlaceOrderRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/ProcessReturnRequest.php](../app/Http/Requests/Tenant/ProcessReturnRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/PublishSitePageRequest.php](../app/Http/Requests/Tenant/PublishSitePageRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/QuoteRequest.php](../app/Http/Requests/Tenant/QuoteRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/RecordCodCollectionRequest.php](../app/Http/Requests/Tenant/RecordCodCollectionRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/RestoreSitePageVersionRequest.php](../app/Http/Requests/Tenant/RestoreSitePageVersionRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/SaveSitePageDraftRequest.php](../app/Http/Requests/Tenant/SaveSitePageDraftRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/StoreAttributeRequest.php](../app/Http/Requests/Tenant/StoreAttributeRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/StoreAttributeValueRequest.php](../app/Http/Requests/Tenant/StoreAttributeValueRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/StoreCategoryRequest.php](../app/Http/Requests/Tenant/StoreCategoryRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/StoreDiscountRequest.php](../app/Http/Requests/Tenant/StoreDiscountRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/StoreInvoiceRequest.php](../app/Http/Requests/Tenant/StoreInvoiceRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/StoreLocationRequest.php](../app/Http/Requests/Tenant/StoreLocationRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/StoreMediaRequest.php](../app/Http/Requests/Tenant/StoreMediaRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/StoreProductRequest.php](../app/Http/Requests/Tenant/StoreProductRequest.php) | `Http/Requests/Merchant/StoreProductRequest.php` | Xác minh chỉ merchant dùng |
| R5 | [Http/Requests/Tenant/StoreProductVariantRequest.php](../app/Http/Requests/Tenant/StoreProductVariantRequest.php) | `Http/Requests/Merchant/StoreProductVariantRequest.php` | Xác minh chỉ merchant dùng |
| R5 | [Http/Requests/Tenant/StoreReviewRequest.php](../app/Http/Requests/Tenant/StoreReviewRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/StoreStaffInvitationRequest.php](../app/Http/Requests/Tenant/StoreStaffInvitationRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/StoreStaffRequest.php](../app/Http/Requests/Tenant/StoreStaffRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/UpdateAttributeRequest.php](../app/Http/Requests/Tenant/UpdateAttributeRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/UpdateCartItemRequest.php](../app/Http/Requests/Tenant/UpdateCartItemRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/UpdateCategoryRequest.php](../app/Http/Requests/Tenant/UpdateCategoryRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/UpdateCustomerAddressesRequest.php](../app/Http/Requests/Tenant/UpdateCustomerAddressesRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/UpdateCustomerProfileRequest.php](../app/Http/Requests/Tenant/UpdateCustomerProfileRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/UpdateDiscountRequest.php](../app/Http/Requests/Tenant/UpdateDiscountRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/UpdateFulfillmentStatusRequest.php](../app/Http/Requests/Tenant/UpdateFulfillmentStatusRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/UpdateLocationRequest.php](../app/Http/Requests/Tenant/UpdateLocationRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/UpdateLoyaltyPointsRequest.php](../app/Http/Requests/Tenant/UpdateLoyaltyPointsRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/UpdateMediaRequest.php](../app/Http/Requests/Tenant/UpdateMediaRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/UpdateOrderStatusRequest.php](../app/Http/Requests/Tenant/UpdateOrderStatusRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/UpdateProductImageRequest.php](../app/Http/Requests/Tenant/UpdateProductImageRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/UpdateProductRequest.php](../app/Http/Requests/Tenant/UpdateProductRequest.php) | `Http/Requests/Merchant/UpdateProductRequest.php` | Xác minh chỉ merchant dùng |
| R5 | [Http/Requests/Tenant/UpdateProductVariantRequest.php](../app/Http/Requests/Tenant/UpdateProductVariantRequest.php) | `Http/Requests/Merchant/UpdateProductVariantRequest.php` | Xác minh chỉ merchant dùng |
| R5 | [Http/Requests/Tenant/UpdateReviewStatusRequest.php](../app/Http/Requests/Tenant/UpdateReviewStatusRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R5 | [Http/Requests/Tenant/UpdateStaffMemberRequest.php](../app/Http/Requests/Tenant/UpdateStaffMemberRequest.php) | Giữ | Giữ đến khi rõ người gọi |
| R0 | [Http/Resources/AttributeResource.php](../app/Http/Resources/AttributeResource.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Resources/AttributeValueResource.php](../app/Http/Resources/AttributeValueResource.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Resources/CartItemResource.php](../app/Http/Resources/CartItemResource.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Resources/CartResource.php](../app/Http/Resources/CartResource.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Resources/CategoryResource.php](../app/Http/Resources/CategoryResource.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Resources/CustomerAccountResource.php](../app/Http/Resources/CustomerAccountResource.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Resources/CustomerResource.php](../app/Http/Resources/CustomerResource.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Resources/CustomerSummaryResource.php](../app/Http/Resources/CustomerSummaryResource.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Resources/DiscountResource.php](../app/Http/Resources/DiscountResource.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Resources/FulfillmentResource.php](../app/Http/Resources/FulfillmentResource.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Resources/InventoryLevelResource.php](../app/Http/Resources/InventoryLevelResource.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Resources/InvoiceResource.php](../app/Http/Resources/InvoiceResource.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Resources/LocationResource.php](../app/Http/Resources/LocationResource.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Resources/MediaResource.php](../app/Http/Resources/MediaResource.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Resources/OrderItemResource.php](../app/Http/Resources/OrderItemResource.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Resources/OrderResource.php](../app/Http/Resources/OrderResource.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Resources/OrderReturnResource.php](../app/Http/Resources/OrderReturnResource.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Resources/PaymentReconciliationResource.php](../app/Http/Resources/PaymentReconciliationResource.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Resources/PlanResource.php](../app/Http/Resources/PlanResource.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Resources/ProductImageResource.php](../app/Http/Resources/ProductImageResource.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Resources/ProductResource.php](../app/Http/Resources/ProductResource.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Resources/ProductVariantResource.php](../app/Http/Resources/ProductVariantResource.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Resources/ProductVariantSummaryResource.php](../app/Http/Resources/ProductVariantSummaryResource.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Resources/ReviewImageResource.php](../app/Http/Resources/ReviewImageResource.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Resources/ReviewResource.php](../app/Http/Resources/ReviewResource.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Resources/StaffInvitationResource.php](../app/Http/Resources/StaffInvitationResource.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Resources/StaffResource.php](../app/Http/Resources/StaffResource.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Resources/SubscriptionResource.php](../app/Http/Resources/SubscriptionResource.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Resources/TenantResource.php](../app/Http/Resources/TenantResource.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Resources/UserResource.php](../app/Http/Resources/UserResource.php) | Giữ | Giữ cấu trúc |
| R0 | [Http/Responses/ApiResponse.php](../app/Http/Responses/ApiResponse.php) | Giữ | Giữ cấu trúc |
| R0 | [Jobs/DispatchWebhookJob.php](../app/Jobs/DispatchWebhookJob.php) | Giữ | Giữ cấu trúc |
| R0 | [Jobs/FillTenantPool.php](../app/Jobs/FillTenantPool.php) | Giữ | Giữ cấu trúc |
| R0 | [Jobs/GenerateProductEmbedding.php](../app/Jobs/GenerateProductEmbedding.php) | Giữ | Giữ cấu trúc |
| R0 | [Jobs/SeedTenantSampleStore.php](../app/Jobs/SeedTenantSampleStore.php) | Giữ | Giữ cấu trúc |
| R0 | [Jobs/SeedTenantSitePages.php](../app/Jobs/SeedTenantSitePages.php) | Giữ | Giữ cấu trúc |
| R0 | [Mail/CustomerLoginOtpMail.php](../app/Mail/CustomerLoginOtpMail.php) | Giữ | Giữ cấu trúc |
| R0 | [Mail/OrderConfirmationMail.php](../app/Mail/OrderConfirmationMail.php) | Giữ | Giữ cấu trúc |
| R0 | [Mail/ResetPasswordMail.php](../app/Mail/ResetPasswordMail.php) | Giữ | Giữ cấu trúc |
| R0 | [Mail/StaffInvitationMail.php](../app/Mail/StaffInvitationMail.php) | Giữ | Giữ cấu trúc |
| R6 | [Models/Announcement.php](../app/Models/Announcement.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/AnnouncementDelivery.php](../app/Models/AnnouncementDelivery.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/App.php](../app/Models/App.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/AppInstallation.php](../app/Models/AppInstallation.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/Attribute.php](../app/Models/Attribute.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/AttributeValue.php](../app/Models/AttributeValue.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/AuditLog.php](../app/Models/AuditLog.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/BackupRun.php](../app/Models/BackupRun.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/BankHubConnection.php](../app/Models/BankHubConnection.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/BankHubPayment.php](../app/Models/BankHubPayment.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/Cart.php](../app/Models/Cart.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/CartItem.php](../app/Models/CartItem.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/Category.php](../app/Models/Category.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/CheckoutQuote.php](../app/Models/CheckoutQuote.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/CheckoutQuoteLine.php](../app/Models/CheckoutQuoteLine.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/CheckoutSubmission.php](../app/Models/CheckoutSubmission.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/CodSettlement.php](../app/Models/CodSettlement.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/CodSettlementItem.php](../app/Models/CodSettlementItem.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/Concerns/UsesCentralConnection.php](../app/Models/Concerns/UsesCentralConnection.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/Coupon.php](../app/Models/Coupon.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/CouponRedemption.php](../app/Models/CouponRedemption.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/Customer.php](../app/Models/Customer.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/CustomerAccount.php](../app/Models/CustomerAccount.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/CustomerEmailOtp.php](../app/Models/CustomerEmailOtp.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/CustomerSegment.php](../app/Models/CustomerSegment.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/Discount.php](../app/Models/Discount.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/DiscountRedemption.php](../app/Models/DiscountRedemption.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/FeatureFlag.php](../app/Models/FeatureFlag.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/Fulfillment.php](../app/Models/Fulfillment.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/InventoryLevel.php](../app/Models/InventoryLevel.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/InventoryMovement.php](../app/Models/InventoryMovement.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/InventoryReservation.php](../app/Models/InventoryReservation.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/Invoice.php](../app/Models/Invoice.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/Location.php](../app/Models/Location.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/Media.php](../app/Models/Media.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/Order.php](../app/Models/Order.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/OrderItem.php](../app/Models/OrderItem.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/OrderRefund.php](../app/Models/OrderRefund.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/OrderReturn.php](../app/Models/OrderReturn.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/OwnershipTransfer.php](../app/Models/OwnershipTransfer.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/PaymentEvent.php](../app/Models/PaymentEvent.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/PaymentNotice.php](../app/Models/PaymentNotice.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/PaymentNotification.php](../app/Models/PaymentNotification.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/PaymentReconciliation.php](../app/Models/PaymentReconciliation.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/PaymentReconciliationAudit.php](../app/Models/PaymentReconciliationAudit.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/PersonalAccessToken.php](../app/Models/PersonalAccessToken.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/Plan.php](../app/Models/Plan.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/PlatformInvoice.php](../app/Models/PlatformInvoice.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/PlatformLoginAttempt.php](../app/Models/PlatformLoginAttempt.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/PlatformSetting.php](../app/Models/PlatformSetting.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/PlatformSettingHistory.php](../app/Models/PlatformSettingHistory.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/Product.php](../app/Models/Product.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/ProductEmbedding.php](../app/Models/ProductEmbedding.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/ProductImage.php](../app/Models/ProductImage.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/ProductSpecTemplate.php](../app/Models/ProductSpecTemplate.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/ProductVariant.php](../app/Models/ProductVariant.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/PuckComponent.php](../app/Models/PuckComponent.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/PuckTemplate.php](../app/Models/PuckTemplate.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/PuckTemplateVersion.php](../app/Models/PuckTemplateVersion.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/Review.php](../app/Models/Review.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/ReviewImage.php](../app/Models/ReviewImage.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/SaasGatewayEvent.php](../app/Models/SaasGatewayEvent.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/SaasPaymentReconciliation.php](../app/Models/SaasPaymentReconciliation.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/SaasTransaction.php](../app/Models/SaasTransaction.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/SitePage.php](../app/Models/SitePage.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/SitePageVersion.php](../app/Models/SitePageVersion.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/StaffInvitation.php](../app/Models/StaffInvitation.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/StockTransfer.php](../app/Models/StockTransfer.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/StockTransferItem.php](../app/Models/StockTransferItem.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/Subscription.php](../app/Models/Subscription.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/SupportAccessSession.php](../app/Models/SupportAccessSession.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/SupportTicket.php](../app/Models/SupportTicket.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/SupportTicketMessage.php](../app/Models/SupportTicketMessage.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/SystemAlert.php](../app/Models/SystemAlert.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/SystemHealthSnapshot.php](../app/Models/SystemHealthSnapshot.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/Tenant.php](../app/Models/Tenant.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/TenantDailyMetric.php](../app/Models/TenantDailyMetric.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/TenantDomain.php](../app/Models/TenantDomain.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/TenantFeatureFlagOverride.php](../app/Models/TenantFeatureFlagOverride.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/TenantResourceOverride.php](../app/Models/TenantResourceOverride.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/TenantStatusHistory.php](../app/Models/TenantStatusHistory.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/User.php](../app/Models/User.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/UserTenant.php](../app/Models/UserTenant.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/VariantAttributeValue.php](../app/Models/VariantAttributeValue.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/Webhook.php](../app/Models/Webhook.php) | Giữ | Giữ namespace, tra connection |
| R6 | [Models/WebhookDelivery.php](../app/Models/WebhookDelivery.php) | Giữ | Giữ namespace, tra connection |
| R0 | [Observers/CategoryObserver.php](../app/Observers/CategoryObserver.php) | Giữ | Giữ cấu trúc |
| R0 | [Observers/ProductObserver.php](../app/Observers/ProductObserver.php) | Giữ | Giữ cấu trúc |
| R0 | [Observers/ProductVariantObserver.php](../app/Observers/ProductVariantObserver.php) | Giữ | Giữ cấu trúc |
| R0 | [Observers/UserPlatformGuardObserver.php](../app/Observers/UserPlatformGuardObserver.php) | Giữ | Giữ cấu trúc |
| R0 | [Policies/PlanPolicy.php](../app/Policies/PlanPolicy.php) | Giữ | Giữ cấu trúc |
| R0 | [Policies/PlatformInvoicePolicy.php](../app/Policies/PlatformInvoicePolicy.php) | Giữ | Giữ cấu trúc |
| R0 | [Policies/TenantPolicy.php](../app/Policies/TenantPolicy.php) | Giữ | Giữ cấu trúc |
| R0 | [Policies/UserPolicy.php](../app/Policies/UserPolicy.php) | Giữ | Giữ cấu trúc |
| R0 | [Providers/AppServiceProvider.php](../app/Providers/AppServiceProvider.php) | Giữ | Giữ cấu trúc |
| R0 | [Providers/TenancyServiceProvider.php](../app/Providers/TenancyServiceProvider.php) | Giữ | Giữ cấu trúc |
| R4 | [Services/BankHubService.php](../app/Services/BankHubService.php) | `Services/Payment/BankHubService.php` | Đề xuất gom theo nghiệp vụ |
| R3 | [Services/Checkout/CheckoutPricing.php](../app/Services/Checkout/CheckoutPricing.php) | Giữ | Giữ, kiểm tra đặt lặp |
| R3 | [Services/Checkout/CheckoutSubmissionService.php](../app/Services/Checkout/CheckoutSubmissionService.php) | Giữ | Giữ, kiểm tra đặt lặp |
| R3 | [Services/Checkout/DiscountService.php](../app/Services/Checkout/DiscountService.php) | Giữ | Giữ, kiểm tra đặt lặp |
| R3 | [Services/Checkout/OrderPlacementService.php](../app/Services/Checkout/OrderPlacementService.php) | Giữ | Giữ, kiểm tra đặt lặp |
| R3 | [Services/Checkout/QuoteService.php](../app/Services/Checkout/QuoteService.php) | Giữ | Giữ, kiểm tra đặt lặp |
| R3 | [Services/Checkout/ShippingPolicy.php](../app/Services/Checkout/ShippingPolicy.php) | Giữ | Giữ, kiểm tra đặt lặp |
| R3 | [Services/Checkout/TaxProfile.php](../app/Services/Checkout/TaxProfile.php) | Giữ | Giữ, kiểm tra đặt lặp |
| R4 | [Services/Customer/CustomerSessionService.php](../app/Services/Customer/CustomerSessionService.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/InventoryService.php](../app/Services/InventoryService.php) | `Services/Inventory/InventoryService.php` | Đề xuất gom theo nghiệp vụ |
| R4 | [Services/Invoices/InvoiceOperationException.php](../app/Services/Invoices/InvoiceOperationException.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Invoices/OrderInvoiceService.php](../app/Services/Invoices/OrderInvoiceService.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Orders/BankHubPaymentExpiryService.php](../app/Services/Orders/BankHubPaymentExpiryService.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Orders/CodCollectionService.php](../app/Services/Orders/CodCollectionService.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Orders/CodSettlementService.php](../app/Services/Orders/CodSettlementService.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Orders/OrderLifecycleService.php](../app/Services/Orders/OrderLifecycleService.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Orders/OrderRefundService.php](../app/Services/Orders/OrderRefundService.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Orders/PaymentNoticeService.php](../app/Services/Orders/PaymentNoticeService.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Orders/PaymentReportService.php](../app/Services/Orders/PaymentReportService.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Platform/AccountSecurityService.php](../app/Services/Platform/AccountSecurityService.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Platform/AnalyticsService.php](../app/Services/Platform/AnalyticsService.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Platform/AuditLogger.php](../app/Services/Platform/AuditLogger.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Platform/BackupService.php](../app/Services/Platform/BackupService.php) | Giữ | Rà trách nhiệm trước khi tách |
| R4 | [Services/Platform/BillingService.php](../app/Services/Platform/BillingService.php) | Giữ | Rà trách nhiệm trước khi tách |
| R4 | [Services/Platform/Contracts/DnsLookup.php](../app/Services/Platform/Contracts/DnsLookup.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Platform/Contracts/SslProbe.php](../app/Services/Platform/Contracts/SslProbe.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Platform/DomainService.php](../app/Services/Platform/DomainService.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Platform/FeatureFlagService.php](../app/Services/Platform/FeatureFlagService.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Platform/OwnershipTransferService.php](../app/Services/Platform/OwnershipTransferService.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Platform/PaymentMonitoringService.php](../app/Services/Platform/PaymentMonitoringService.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Platform/PlatformPermissionService.php](../app/Services/Platform/PlatformPermissionService.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Platform/PlatformSettingsService.php](../app/Services/Platform/PlatformSettingsService.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Platform/PlatformStatsService.php](../app/Services/Platform/PlatformStatsService.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Platform/QuotaService.php](../app/Services/Platform/QuotaService.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Platform/SupportAccessService.php](../app/Services/Platform/SupportAccessService.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Platform/SupportService.php](../app/Services/Platform/SupportService.php) | Giữ | Rà trách nhiệm trước khi tách |
| R4 | [Services/Platform/SystemDnsLookup.php](../app/Services/Platform/SystemDnsLookup.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Platform/SystemHealthService.php](../app/Services/Platform/SystemHealthService.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Platform/SystemProbe.php](../app/Services/Platform/SystemProbe.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Platform/SystemSslProbe.php](../app/Services/Platform/SystemSslProbe.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Platform/TemplateService.php](../app/Services/Platform/TemplateService.php) | Giữ | Rà trách nhiệm trước khi tách |
| R4 | [Services/Platform/TenantLifecycleService.php](../app/Services/Platform/TenantLifecycleService.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Platform/TenantMetricsService.php](../app/Services/Platform/TenantMetricsService.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/ReturnService.php](../app/Services/ReturnService.php) | `Services/Returns/ReturnService.php` | Đề xuất gom theo nghiệp vụ |
| R4 | [Services/Search/EmbeddingService.php](../app/Services/Search/EmbeddingService.php) | Giữ | Rà trách nhiệm trước khi tách |
| R4 | [Services/Search/HybridRankingService.php](../app/Services/Search/HybridRankingService.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Search/KeywordProductSearch.php](../app/Services/Search/KeywordProductSearch.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Search/ProductEmbeddingService.php](../app/Services/Search/ProductEmbeddingService.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Search/ProductSearchDocumentBuilder.php](../app/Services/Search/ProductSearchDocumentBuilder.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Search/ProductSearchService.php](../app/Services/Search/ProductSearchService.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Search/SearchQueryNormalizer.php](../app/Services/Search/SearchQueryNormalizer.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Search/SemanticProductSearch.php](../app/Services/Search/SemanticProductSearch.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Subscription/SubscriptionManager.php](../app/Services/Subscription/SubscriptionManager.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Subscription/SubscriptionService.php](../app/Services/Subscription/SubscriptionService.php) | Giữ | Rà trách nhiệm trước khi tách |
| R4 | [Services/Tenant/DashboardCache.php](../app/Services/Tenant/DashboardCache.php) | Giữ | Giữ, rà nơi gọi |
| R1 | [Services/Tenant/ProductVariantService.php](../app/Services/Tenant/ProductVariantService.php) | `Services/Catalog/ProductVariantService.php` | Tái dùng, chuyển sau pilot |
| R2 | [Services/Tenant/SitePageDiff.php](../app/Services/Tenant/SitePageDiff.php) | `Services/SitePage/SitePageDiff.php` | Gom sau khi tách validation |
| R2 | [Services/Tenant/SitePageService.php](../app/Services/Tenant/SitePageService.php) | `Services/SitePage/SitePageService.php` | Gom sau khi tách validation |
| R2 | [Services/Tenant/SitePageTheme.php](../app/Services/Tenant/SitePageTheme.php) | `Services/SitePage/SitePageTheme.php` | Gom sau khi tách validation |
| R4 | [Services/Tenant/StorefrontCache.php](../app/Services/Tenant/StorefrontCache.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/Tenant/TenantPoolService.php](../app/Services/Tenant/TenantPoolService.php) | Giữ | Giữ, rà nơi gọi |
| R4 | [Services/VNPayService.php](../app/Services/VNPayService.php) | `Services/Payment/VNPayService.php` | Đề xuất gom theo nghiệp vụ |
| R0 | [Support/Money.php](../app/Support/Money.php) | Giữ | Giữ cấu trúc |
| R0 | [Support/StaffPermissionCatalog.php](../app/Support/StaffPermissionCatalog.php) | Giữ | Giữ cấu trúc |
| R0 | [Support/TenantDomains.php](../app/Support/TenantDomains.php) | Giữ | Giữ cấu trúc |
| R0 | [Support/TenantStoreUrl.php](../app/Support/TenantStoreUrl.php) | Giữ | Giữ cấu trúc |
| R0 | [Tenancy/DatabaseTenancyBootstrapper.php](../app/Tenancy/DatabaseTenancyBootstrapper.php) | Giữ | Giữ cấu trúc |
