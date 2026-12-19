# R5 route and action mapping

R5 moves 36 controllers (26 Merchant, 10 Storefront) and 4 requests per `docs/BACKEND_REFACTOR_MAP.md`. Route, middleware, name, URI and method are unchanged.

- Routes: 292 baseline / 292 after
- Non-action route keys (domain, method, uri, name, ordered middleware): identical
- Actions changed: 127 (Merchant 96, Storefront 31); unchanged: 165

## Controllers

| Old FQCN | New FQCN | Audience |
|---|---|---|
| `App\Http\Controllers\Api\Tenant\AdminAccessController` | `App\Http\Controllers\Api\Merchant\AdminAccessController` | Merchant |
| `App\Http\Controllers\Api\Tenant\BankHubConnectionController` | `App\Http\Controllers\Api\Merchant\BankHubConnectionController` | Merchant |
| `App\Http\Controllers\Api\Tenant\CodSettlementController` | `App\Http\Controllers\Api\Merchant\CodSettlementController` | Merchant |
| `App\Http\Controllers\Api\Tenant\CustomerController` | `App\Http\Controllers\Api\Merchant\CustomerController` | Merchant |
| `App\Http\Controllers\Api\Tenant\DashboardController` | `App\Http\Controllers\Api\Merchant\DashboardController` | Merchant |
| `App\Http\Controllers\Api\Tenant\DiscountController` | `App\Http\Controllers\Api\Merchant\DiscountController` | Merchant |
| `App\Http\Controllers\Api\Tenant\FulfillmentController` | `App\Http\Controllers\Api\Merchant\FulfillmentController` | Merchant |
| `App\Http\Controllers\Api\Tenant\InventoryController` | `App\Http\Controllers\Api\Merchant\InventoryController` | Merchant |
| `App\Http\Controllers\Api\Tenant\LocationController` | `App\Http\Controllers\Api\Merchant\LocationController` | Merchant |
| `App\Http\Controllers\Api\Tenant\OrderNotificationController` | `App\Http\Controllers\Api\Merchant\OrderNotificationController` | Merchant |
| `App\Http\Controllers\Api\Tenant\OrderRefundController` | `App\Http\Controllers\Api\Merchant\OrderRefundController` | Merchant |
| `App\Http\Controllers\Api\Tenant\PaymentReconciliationController` | `App\Http\Controllers\Api\Merchant\PaymentReconciliationController` | Merchant |
| `App\Http\Controllers\Api\Tenant\PaymentReportController` | `App\Http\Controllers\Api\Merchant\PaymentReportController` | Merchant |
| `App\Http\Controllers\Api\Tenant\ProductSpecTemplateController` | `App\Http\Controllers\Api\Merchant\ProductSpecTemplateController` | Merchant |
| `App\Http\Controllers\Api\Tenant\ReturnController` | `App\Http\Controllers\Api\Merchant\ReturnController` | Merchant |
| `App\Http\Controllers\Api\Tenant\SitePageAdminController` | `App\Http\Controllers\Api\Merchant\SitePageAdminController` | Merchant |
| `App\Http\Controllers\Api\Tenant\TenantAdminOrderController` | `App\Http\Controllers\Api\Merchant\OrderController` | Merchant |
| `App\Http\Controllers\Api\Tenant\TenantAdminProductController` | `App\Http\Controllers\Api\Merchant\ProductController` | Merchant |
| `App\Http\Controllers\Api\Tenant\TenantAdminReviewController` | `App\Http\Controllers\Api\Merchant\ReviewController` | Merchant |
| `App\Http\Controllers\Api\Tenant\TenantAnnouncementController` | `App\Http\Controllers\Api\Merchant\AnnouncementController` | Merchant |
| `App\Http\Controllers\Api\Tenant\TenantAttributeController` | `App\Http\Controllers\Api\Merchant\AttributeController` | Merchant |
| `App\Http\Controllers\Api\Tenant\TenantMediaController` | `App\Http\Controllers\Api\Merchant\MediaController` | Merchant |
| `App\Http\Controllers\Api\Tenant\TenantStaffController` | `App\Http\Controllers\Api\Merchant\StaffController` | Merchant |
| `App\Http\Controllers\Api\Tenant\TenantStaffInvitationController` | `App\Http\Controllers\Api\Merchant\StaffInvitationController` | Merchant |
| `App\Http\Controllers\Api\Tenant\TenantSubscriptionController` | `App\Http\Controllers\Api\Merchant\SubscriptionController` | Merchant |
| `App\Http\Controllers\Api\Tenant\TenantSupportTicketController` | `App\Http\Controllers\Api\Merchant\SupportTicketController` | Merchant |
| `App\Http\Controllers\Api\Tenant\BankHubCheckoutController` | `App\Http\Controllers\Api\Storefront\BankHubCheckoutController` | Storefront |
| `App\Http\Controllers\Api\Tenant\CustomerAccountController` | `App\Http\Controllers\Api\Storefront\CustomerAccountController` | Storefront |
| `App\Http\Controllers\Api\Tenant\CustomerAuthController` | `App\Http\Controllers\Api\Storefront\CustomerAuthController` | Storefront |
| `App\Http\Controllers\Api\Tenant\PaymentResumeController` | `App\Http\Controllers\Api\Storefront\PaymentResumeController` | Storefront |
| `App\Http\Controllers\Api\Tenant\SitePageController` | `App\Http\Controllers\Api\Storefront\SitePageController` | Storefront |
| `App\Http\Controllers\Api\Tenant\TenantCartController` | `App\Http\Controllers\Api\Storefront\CartController` | Storefront |
| `App\Http\Controllers\Api\Tenant\TenantCheckoutController` | `App\Http\Controllers\Api\Storefront\CheckoutController` | Storefront |
| `App\Http\Controllers\Api\Tenant\TenantInfoController` | `App\Http\Controllers\Api\Storefront\InfoController` | Storefront |
| `App\Http\Controllers\Api\Tenant\TenantProductController` | `App\Http\Controllers\Api\Storefront\ProductController` | Storefront |
| `App\Http\Controllers\Api\Tenant\TenantReviewController` | `App\Http\Controllers\Api\Storefront\ReviewController` | Storefront |

## Requests

| Old FQCN | New FQCN |
|---|---|
| `App\Http\Requests\Tenant\StoreProductRequest` | `App\Http\Requests\Merchant\StoreProductRequest` |
| `App\Http\Requests\Tenant\StoreProductVariantRequest` | `App\Http\Requests\Merchant\StoreProductVariantRequest` |
| `App\Http\Requests\Tenant\UpdateProductRequest` | `App\Http\Requests\Merchant\UpdateProductRequest` |
| `App\Http\Requests\Tenant\UpdateProductVariantRequest` | `App\Http\Requests\Merchant\UpdateProductVariantRequest` |

## Kept shared/unresolved controllers

| FQCN | Reason |
|---|---|
| `App\Http\Controllers\Api\Tenant\InvoiceController` | Used by routes/admin.php and routes/tenant.php |
| `App\Http\Controllers\Api\Tenant\PaymentNoticeController` | Used by routes/admin.php and routes/tenant.php |
| `App\Http\Controllers\Api\Tenant\TenantCategoryController` | Shared index across routes/admin.php and routes/tenant.php |
| `App\Http\Controllers\Api\Tenant\TenantAdminController` | No direct route; kept pending dynamic-call audit |

## Route action mapping

| Method | URI | Name | Old action | New action |
|---|---|---|---|---|
| `GET\|HEAD` | `api/admin/access-context` | `-` | `App\Http\Controllers\Api\Tenant\AdminAccessController@show` | `App\Http\Controllers\Api\Merchant\AdminAccessController@show` |
| `GET\|HEAD` | `api/admin/announcements` | `-` | `App\Http\Controllers\Api\Tenant\TenantAnnouncementController@index` | `App\Http\Controllers\Api\Merchant\AnnouncementController@index` |
| `GET\|HEAD` | `api/admin/attributes` | `-` | `App\Http\Controllers\Api\Tenant\TenantAttributeController@index` | `App\Http\Controllers\Api\Merchant\AttributeController@index` |
| `POST` | `api/admin/attributes` | `-` | `App\Http\Controllers\Api\Tenant\TenantAttributeController@store` | `App\Http\Controllers\Api\Merchant\AttributeController@store` |
| `DELETE` | `api/admin/attributes/values/{valueId}` | `-` | `App\Http\Controllers\Api\Tenant\TenantAttributeController@destroyValue` | `App\Http\Controllers\Api\Merchant\AttributeController@destroyValue` |
| `GET\|HEAD` | `api/admin/attributes/{attribute}` | `-` | `App\Http\Controllers\Api\Tenant\TenantAttributeController@show` | `App\Http\Controllers\Api\Merchant\AttributeController@show` |
| `PUT` | `api/admin/attributes/{attribute}` | `-` | `App\Http\Controllers\Api\Tenant\TenantAttributeController@update` | `App\Http\Controllers\Api\Merchant\AttributeController@update` |
| `PATCH` | `api/admin/attributes/{attribute}` | `-` | `App\Http\Controllers\Api\Tenant\TenantAttributeController@update` | `App\Http\Controllers\Api\Merchant\AttributeController@update` |
| `DELETE` | `api/admin/attributes/{attribute}` | `-` | `App\Http\Controllers\Api\Tenant\TenantAttributeController@destroy` | `App\Http\Controllers\Api\Merchant\AttributeController@destroy` |
| `POST` | `api/admin/attributes/{id}/values` | `-` | `App\Http\Controllers\Api\Tenant\TenantAttributeController@storeValue` | `App\Http\Controllers\Api\Merchant\AttributeController@storeValue` |
| `GET\|HEAD` | `api/admin/cod-settlements` | `-` | `App\Http\Controllers\Api\Tenant\CodSettlementController@index` | `App\Http\Controllers\Api\Merchant\CodSettlementController@index` |
| `POST` | `api/admin/cod-settlements` | `-` | `App\Http\Controllers\Api\Tenant\CodSettlementController@store` | `App\Http\Controllers\Api\Merchant\CodSettlementController@store` |
| `GET\|HEAD` | `api/admin/customers` | `-` | `App\Http\Controllers\Api\Tenant\CustomerController@index` | `App\Http\Controllers\Api\Merchant\CustomerController@index` |
| `GET\|HEAD` | `api/admin/customers/{customer}` | `-` | `App\Http\Controllers\Api\Tenant\CustomerController@show` | `App\Http\Controllers\Api\Merchant\CustomerController@show` |
| `POST` | `api/admin/customers/{customer}/loyalty-points` | `-` | `App\Http\Controllers\Api\Tenant\CustomerController@updateLoyaltyPoints` | `App\Http\Controllers\Api\Merchant\CustomerController@updateLoyaltyPoints` |
| `GET\|HEAD` | `api/admin/dashboard` | `-` | `App\Http\Controllers\Api\Tenant\DashboardController@index` | `App\Http\Controllers\Api\Merchant\DashboardController@index` |
| `GET\|HEAD` | `api/admin/discounts` | `discounts.index` | `App\Http\Controllers\Api\Tenant\DiscountController@index` | `App\Http\Controllers\Api\Merchant\DiscountController@index` |
| `POST` | `api/admin/discounts` | `discounts.store` | `App\Http\Controllers\Api\Tenant\DiscountController@store` | `App\Http\Controllers\Api\Merchant\DiscountController@store` |
| `GET\|HEAD` | `api/admin/discounts/{discount}` | `discounts.show` | `App\Http\Controllers\Api\Tenant\DiscountController@show` | `App\Http\Controllers\Api\Merchant\DiscountController@show` |
| `PUT\|PATCH` | `api/admin/discounts/{discount}` | `discounts.update` | `App\Http\Controllers\Api\Tenant\DiscountController@update` | `App\Http\Controllers\Api\Merchant\DiscountController@update` |
| `DELETE` | `api/admin/discounts/{discount}` | `discounts.destroy` | `App\Http\Controllers\Api\Tenant\DiscountController@destroy` | `App\Http\Controllers\Api\Merchant\DiscountController@destroy` |
| `GET\|HEAD` | `api/admin/fulfillments` | `-` | `App\Http\Controllers\Api\Tenant\FulfillmentController@index` | `App\Http\Controllers\Api\Merchant\FulfillmentController@index` |
| `GET\|HEAD` | `api/admin/fulfillments/{id}` | `-` | `App\Http\Controllers\Api\Tenant\FulfillmentController@show` | `App\Http\Controllers\Api\Merchant\FulfillmentController@show` |
| `PUT` | `api/admin/fulfillments/{id}/status` | `-` | `App\Http\Controllers\Api\Tenant\FulfillmentController@updateStatus` | `App\Http\Controllers\Api\Merchant\FulfillmentController@updateStatus` |
| `POST` | `api/admin/inventory/adjust` | `-` | `App\Http\Controllers\Api\Tenant\InventoryController@adjust` | `App\Http\Controllers\Api\Merchant\InventoryController@adjust` |
| `GET\|HEAD` | `api/admin/inventory/levels` | `-` | `App\Http\Controllers\Api\Tenant\InventoryController@levels` | `App\Http\Controllers\Api\Merchant\InventoryController@levels` |
| `GET\|HEAD` | `api/admin/locations` | `-` | `App\Http\Controllers\Api\Tenant\LocationController@index` | `App\Http\Controllers\Api\Merchant\LocationController@index` |
| `POST` | `api/admin/locations` | `-` | `App\Http\Controllers\Api\Tenant\LocationController@store` | `App\Http\Controllers\Api\Merchant\LocationController@store` |
| `GET\|HEAD` | `api/admin/locations/{location}` | `-` | `App\Http\Controllers\Api\Tenant\LocationController@show` | `App\Http\Controllers\Api\Merchant\LocationController@show` |
| `PUT` | `api/admin/locations/{location}` | `-` | `App\Http\Controllers\Api\Tenant\LocationController@update` | `App\Http\Controllers\Api\Merchant\LocationController@update` |
| `PATCH` | `api/admin/locations/{location}` | `-` | `App\Http\Controllers\Api\Tenant\LocationController@update` | `App\Http\Controllers\Api\Merchant\LocationController@update` |
| `DELETE` | `api/admin/locations/{location}` | `-` | `App\Http\Controllers\Api\Tenant\LocationController@destroy` | `App\Http\Controllers\Api\Merchant\LocationController@destroy` |
| `GET\|HEAD` | `api/admin/media` | `-` | `App\Http\Controllers\Api\Tenant\TenantMediaController@index` | `App\Http\Controllers\Api\Merchant\MediaController@index` |
| `POST` | `api/admin/media` | `-` | `App\Http\Controllers\Api\Tenant\TenantMediaController@store` | `App\Http\Controllers\Api\Merchant\MediaController@store` |
| `PUT` | `api/admin/media/{media}` | `-` | `App\Http\Controllers\Api\Tenant\TenantMediaController@update` | `App\Http\Controllers\Api\Merchant\MediaController@update` |
| `DELETE` | `api/admin/media/{media}` | `-` | `App\Http\Controllers\Api\Tenant\TenantMediaController@destroy` | `App\Http\Controllers\Api\Merchant\MediaController@destroy` |
| `GET\|HEAD` | `api/admin/order-notifications` | `-` | `App\Http\Controllers\Api\Tenant\OrderNotificationController@index` | `App\Http\Controllers\Api\Merchant\OrderNotificationController@index` |
| `GET\|HEAD` | `api/admin/order-notifications/{id}` | `-` | `App\Http\Controllers\Api\Tenant\OrderNotificationController@show` | `App\Http\Controllers\Api\Merchant\OrderNotificationController@show` |
| `PUT` | `api/admin/order-notifications/{id}/read` | `-` | `App\Http\Controllers\Api\Tenant\OrderNotificationController@read` | `App\Http\Controllers\Api\Merchant\OrderNotificationController@read` |
| `GET\|HEAD` | `api/admin/orders` | `-` | `App\Http\Controllers\Api\Tenant\TenantAdminOrderController@index` | `App\Http\Controllers\Api\Merchant\OrderController@index` |
| `GET\|HEAD` | `api/admin/orders/{id}` | `-` | `App\Http\Controllers\Api\Tenant\TenantAdminOrderController@show` | `App\Http\Controllers\Api\Merchant\OrderController@show` |
| `POST` | `api/admin/orders/{id}/cod/collection` | `-` | `App\Http\Controllers\Api\Tenant\TenantAdminOrderController@recordCodCollection` | `App\Http\Controllers\Api\Merchant\OrderController@recordCodCollection` |
| `POST` | `api/admin/orders/{id}/cod/remittance` | `-` | `App\Http\Controllers\Api\Tenant\TenantAdminOrderController@recordCodRemittance` | `App\Http\Controllers\Api\Merchant\OrderController@recordCodRemittance` |
| `POST` | `api/admin/orders/{id}/refunds` | `-` | `App\Http\Controllers\Api\Tenant\OrderRefundController@store` | `App\Http\Controllers\Api\Merchant\OrderRefundController@store` |
| `PUT` | `api/admin/orders/{id}/status` | `-` | `App\Http\Controllers\Api\Tenant\TenantAdminOrderController@updateStatus` | `App\Http\Controllers\Api\Merchant\OrderController@updateStatus` |
| `POST` | `api/admin/orders/{orderId}/returns` | `-` | `App\Http\Controllers\Api\Tenant\ReturnController@processReturn` | `App\Http\Controllers\Api\Merchant\ReturnController@processReturn` |
| `GET\|HEAD` | `api/admin/payment-reconciliations` | `-` | `App\Http\Controllers\Api\Tenant\PaymentReconciliationController@index` | `App\Http\Controllers\Api\Merchant\PaymentReconciliationController@index` |
| `GET\|HEAD` | `api/admin/payment-reconciliations/{id}` | `-` | `App\Http\Controllers\Api\Tenant\PaymentReconciliationController@show` | `App\Http\Controllers\Api\Merchant\PaymentReconciliationController@show` |
| `PATCH` | `api/admin/payment-reconciliations/{id}` | `-` | `App\Http\Controllers\Api\Tenant\PaymentReconciliationController@update` | `App\Http\Controllers\Api\Merchant\PaymentReconciliationController@update` |
| `GET\|HEAD` | `api/admin/payment-report` | `-` | `App\Http\Controllers\Api\Tenant\PaymentReportController@index` | `App\Http\Controllers\Api\Merchant\PaymentReportController@index` |
| `GET\|HEAD` | `api/admin/payment-report/export` | `-` | `App\Http\Controllers\Api\Tenant\PaymentReportController@export` | `App\Http\Controllers\Api\Merchant\PaymentReportController@export` |
| `GET\|HEAD` | `api/admin/payments/sepay-bank-hub` | `-` | `App\Http\Controllers\Api\Tenant\BankHubConnectionController@show` | `App\Http\Controllers\Api\Merchant\BankHubConnectionController@show` |
| `POST` | `api/admin/payments/sepay-bank-hub/link` | `-` | `App\Http\Controllers\Api\Tenant\BankHubConnectionController@link` | `App\Http\Controllers\Api\Merchant\BankHubConnectionController@link` |
| `GET\|HEAD` | `api/admin/product-spec-templates` | `-` | `App\Http\Controllers\Api\Tenant\ProductSpecTemplateController@index` | `App\Http\Controllers\Api\Merchant\ProductSpecTemplateController@index` |
| `POST` | `api/admin/product-spec-templates` | `-` | `App\Http\Controllers\Api\Tenant\ProductSpecTemplateController@store` | `App\Http\Controllers\Api\Merchant\ProductSpecTemplateController@store` |
| `PATCH` | `api/admin/product-spec-templates/{template}` | `-` | `App\Http\Controllers\Api\Tenant\ProductSpecTemplateController@update` | `App\Http\Controllers\Api\Merchant\ProductSpecTemplateController@update` |
| `DELETE` | `api/admin/product-spec-templates/{template}` | `-` | `App\Http\Controllers\Api\Tenant\ProductSpecTemplateController@destroy` | `App\Http\Controllers\Api\Merchant\ProductSpecTemplateController@destroy` |
| `GET\|HEAD` | `api/admin/products` | `-` | `App\Http\Controllers\Api\Tenant\TenantAdminProductController@index` | `App\Http\Controllers\Api\Merchant\ProductController@index` |
| `POST` | `api/admin/products` | `-` | `App\Http\Controllers\Api\Tenant\TenantAdminProductController@store` | `App\Http\Controllers\Api\Merchant\ProductController@store` |
| `POST` | `api/admin/products/{id}/images` | `-` | `App\Http\Controllers\Api\Tenant\TenantMediaController@assignToProduct` | `App\Http\Controllers\Api\Merchant\MediaController@assignToProduct` |
| `PATCH` | `api/admin/products/{id}/images/{imageId}` | `-` | `App\Http\Controllers\Api\Tenant\TenantMediaController@updateProductImage` | `App\Http\Controllers\Api\Merchant\MediaController@updateProductImage` |
| `DELETE` | `api/admin/products/{id}/images/{imageId}` | `-` | `App\Http\Controllers\Api\Tenant\TenantMediaController@destroyProductImage` | `App\Http\Controllers\Api\Merchant\MediaController@destroyProductImage` |
| `POST` | `api/admin/products/{id}/variants` | `-` | `App\Http\Controllers\Api\Tenant\TenantAdminProductController@storeVariant` | `App\Http\Controllers\Api\Merchant\ProductController@storeVariant` |
| `PUT` | `api/admin/products/{id}/variants/{variantId}` | `-` | `App\Http\Controllers\Api\Tenant\TenantAdminProductController@updateVariant` | `App\Http\Controllers\Api\Merchant\ProductController@updateVariant` |
| `DELETE` | `api/admin/products/{id}/variants/{variantId}` | `-` | `App\Http\Controllers\Api\Tenant\TenantAdminProductController@destroyVariant` | `App\Http\Controllers\Api\Merchant\ProductController@destroyVariant` |
| `GET\|HEAD` | `api/admin/products/{product}` | `-` | `App\Http\Controllers\Api\Tenant\TenantAdminProductController@show` | `App\Http\Controllers\Api\Merchant\ProductController@show` |
| `PUT` | `api/admin/products/{product}` | `-` | `App\Http\Controllers\Api\Tenant\TenantAdminProductController@update` | `App\Http\Controllers\Api\Merchant\ProductController@update` |
| `PATCH` | `api/admin/products/{product}` | `-` | `App\Http\Controllers\Api\Tenant\TenantAdminProductController@update` | `App\Http\Controllers\Api\Merchant\ProductController@update` |
| `DELETE` | `api/admin/products/{product}` | `-` | `App\Http\Controllers\Api\Tenant\TenantAdminProductController@destroy` | `App\Http\Controllers\Api\Merchant\ProductController@destroy` |
| `GET\|HEAD` | `api/admin/refunds` | `-` | `App\Http\Controllers\Api\Tenant\OrderRefundController@index` | `App\Http\Controllers\Api\Merchant\OrderRefundController@index` |
| `POST` | `api/admin/refunds/{id}/approve` | `-` | `App\Http\Controllers\Api\Tenant\OrderRefundController@approve` | `App\Http\Controllers\Api\Merchant\OrderRefundController@approve` |
| `POST` | `api/admin/refunds/{id}/confirm` | `-` | `App\Http\Controllers\Api\Tenant\OrderRefundController@confirm` | `App\Http\Controllers\Api\Merchant\OrderRefundController@confirm` |
| `POST` | `api/admin/refunds/{id}/reject` | `-` | `App\Http\Controllers\Api\Tenant\OrderRefundController@reject` | `App\Http\Controllers\Api\Merchant\OrderRefundController@reject` |
| `GET\|HEAD` | `api/admin/returns` | `-` | `App\Http\Controllers\Api\Tenant\ReturnController@index` | `App\Http\Controllers\Api\Merchant\ReturnController@index` |
| `POST` | `api/admin/returns/{returnId}/restock` | `-` | `App\Http\Controllers\Api\Tenant\ReturnController@restockReturn` | `App\Http\Controllers\Api\Merchant\ReturnController@restockReturn` |
| `GET\|HEAD` | `api/admin/reviews` | `-` | `App\Http\Controllers\Api\Tenant\TenantAdminReviewController@index` | `App\Http\Controllers\Api\Merchant\ReviewController@index` |
| `PUT` | `api/admin/reviews/{id}/status` | `-` | `App\Http\Controllers\Api\Tenant\TenantAdminReviewController@updateStatus` | `App\Http\Controllers\Api\Merchant\ReviewController@updateStatus` |
| `GET\|HEAD` | `api/admin/site-pages` | `-` | `App\Http\Controllers\Api\Tenant\SitePageAdminController@index` | `App\Http\Controllers\Api\Merchant\SitePageAdminController@index` |
| `POST` | `api/admin/site-pages` | `-` | `App\Http\Controllers\Api\Tenant\SitePageAdminController@store` | `App\Http\Controllers\Api\Merchant\SitePageAdminController@store` |
| `GET\|HEAD` | `api/admin/site-pages/{slug}` | `-` | `App\Http\Controllers\Api\Tenant\SitePageAdminController@show` | `App\Http\Controllers\Api\Merchant\SitePageAdminController@show` |
| `PUT` | `api/admin/site-pages/{slug}/draft` | `-` | `App\Http\Controllers\Api\Tenant\SitePageAdminController@updateDraft` | `App\Http\Controllers\Api\Merchant\SitePageAdminController@updateDraft` |
| `POST` | `api/admin/site-pages/{slug}/publish` | `-` | `App\Http\Controllers\Api\Tenant\SitePageAdminController@publish` | `App\Http\Controllers\Api\Merchant\SitePageAdminController@publish` |
| `GET\|HEAD` | `api/admin/site-pages/{slug}/versions` | `-` | `App\Http\Controllers\Api\Tenant\SitePageAdminController@versions` | `App\Http\Controllers\Api\Merchant\SitePageAdminController@versions` |
| `POST` | `api/admin/site-pages/{slug}/versions/{version}/restore` | `-` | `App\Http\Controllers\Api\Tenant\SitePageAdminController@restoreVersion` | `App\Http\Controllers\Api\Merchant\SitePageAdminController@restoreVersion` |
| `GET\|HEAD` | `api/admin/staff` | `-` | `App\Http\Controllers\Api\Tenant\TenantStaffController@index` | `App\Http\Controllers\Api\Merchant\StaffController@index` |
| `GET\|HEAD` | `api/admin/staff/invitations` | `-` | `App\Http\Controllers\Api\Tenant\TenantStaffInvitationController@index` | `App\Http\Controllers\Api\Merchant\StaffInvitationController@index` |
| `POST` | `api/admin/staff/invitations` | `-` | `App\Http\Controllers\Api\Tenant\TenantStaffInvitationController@store` | `App\Http\Controllers\Api\Merchant\StaffInvitationController@store` |
| `DELETE` | `api/admin/staff/invitations/{invitation}` | `-` | `App\Http\Controllers\Api\Tenant\TenantStaffInvitationController@revoke` | `App\Http\Controllers\Api\Merchant\StaffInvitationController@revoke` |
| `POST` | `api/admin/staff/invitations/{invitation}/resend` | `-` | `App\Http\Controllers\Api\Tenant\TenantStaffInvitationController@resend` | `App\Http\Controllers\Api\Merchant\StaffInvitationController@resend` |
| `PUT` | `api/admin/staff/{staff}` | `-` | `App\Http\Controllers\Api\Tenant\TenantStaffController@update` | `App\Http\Controllers\Api\Merchant\StaffController@update` |
| `DELETE` | `api/admin/staff/{staff}` | `-` | `App\Http\Controllers\Api\Tenant\TenantStaffController@destroy` | `App\Http\Controllers\Api\Merchant\StaffController@destroy` |
| `GET\|HEAD` | `api/admin/subscription` | `-` | `App\Http\Controllers\Api\Tenant\TenantSubscriptionController@show` | `App\Http\Controllers\Api\Merchant\SubscriptionController@show` |
| `GET\|HEAD` | `api/admin/support-tickets` | `-` | `App\Http\Controllers\Api\Tenant\TenantSupportTicketController@index` | `App\Http\Controllers\Api\Merchant\SupportTicketController@index` |
| `POST` | `api/admin/support-tickets` | `-` | `App\Http\Controllers\Api\Tenant\TenantSupportTicketController@store` | `App\Http\Controllers\Api\Merchant\SupportTicketController@store` |
| `GET\|HEAD` | `api/admin/support-tickets/{ticket}` | `-` | `App\Http\Controllers\Api\Tenant\TenantSupportTicketController@show` | `App\Http\Controllers\Api\Merchant\SupportTicketController@show` |
| `POST` | `api/admin/support-tickets/{ticket}/messages` | `-` | `App\Http\Controllers\Api\Tenant\TenantSupportTicketController@reply` | `App\Http\Controllers\Api\Merchant\SupportTicketController@reply` |
| `GET\|HEAD` | `api/cart` | `-` | `App\Http\Controllers\Api\Tenant\TenantCartController@show` | `App\Http\Controllers\Api\Storefront\CartController@show` |
| `POST` | `api/cart/items` | `-` | `App\Http\Controllers\Api\Tenant\TenantCartController@addItem` | `App\Http\Controllers\Api\Storefront\CartController@addItem` |
| `PUT` | `api/cart/items/{itemId}` | `-` | `App\Http\Controllers\Api\Tenant\TenantCartController@updateItem` | `App\Http\Controllers\Api\Storefront\CartController@updateItem` |
| `DELETE` | `api/cart/items/{itemId}` | `-` | `App\Http\Controllers\Api\Tenant\TenantCartController@removeItem` | `App\Http\Controllers\Api\Storefront\CartController@removeItem` |
| `POST` | `api/checkout` | `-` | `App\Http\Controllers\Api\Tenant\TenantCheckoutController@placeOrder` | `App\Http\Controllers\Api\Storefront\CheckoutController@placeOrder` |
| `POST` | `api/checkout/quote` | `-` | `App\Http\Controllers\Api\Tenant\TenantCheckoutController@quote` | `App\Http\Controllers\Api\Storefront\CheckoutController@quote` |
| `GET\|HEAD` | `api/checkout/sepay-bank-hub` | `-` | `App\Http\Controllers\Api\Tenant\BankHubCheckoutController@availability` | `App\Http\Controllers\Api\Storefront\BankHubCheckoutController@availability` |
| `POST` | `api/checkout/sepay-bank-hub/simulate` | `-` | `App\Http\Controllers\Api\Tenant\BankHubCheckoutController@simulate` | `App\Http\Controllers\Api\Storefront\BankHubCheckoutController@simulate` |
| `GET\|HEAD` | `api/checkout/sepay-bank-hub/status` | `-` | `App\Http\Controllers\Api\Tenant\BankHubCheckoutController@status` | `App\Http\Controllers\Api\Storefront\BankHubCheckoutController@status` |
| `GET\|HEAD` | `api/customer/addresses` | `-` | `App\Http\Controllers\Api\Tenant\CustomerAccountController@addresses` | `App\Http\Controllers\Api\Storefront\CustomerAccountController@addresses` |
| `PUT` | `api/customer/addresses` | `-` | `App\Http\Controllers\Api\Tenant\CustomerAccountController@updateAddresses` | `App\Http\Controllers\Api\Storefront\CustomerAccountController@updateAddresses` |
| `POST` | `api/customer/logout` | `-` | `App\Http\Controllers\Api\Tenant\CustomerAuthController@logout` | `App\Http\Controllers\Api\Storefront\CustomerAuthController@logout` |
| `POST` | `api/customer/logout-all` | `-` | `App\Http\Controllers\Api\Tenant\CustomerAuthController@logoutAll` | `App\Http\Controllers\Api\Storefront\CustomerAuthController@logoutAll` |
| `GET\|HEAD` | `api/customer/me` | `-` | `App\Http\Controllers\Api\Tenant\CustomerAuthController@me` | `App\Http\Controllers\Api\Storefront\CustomerAuthController@me` |
| `GET\|HEAD` | `api/customer/orders` | `-` | `App\Http\Controllers\Api\Tenant\CustomerAccountController@orders` | `App\Http\Controllers\Api\Storefront\CustomerAccountController@orders` |
| `POST` | `api/customer/orders/{id}/payment/resume` | `-` | `App\Http\Controllers\Api\Tenant\PaymentResumeController@store` | `App\Http\Controllers\Api\Storefront\PaymentResumeController@store` |
| `GET\|HEAD` | `api/customer/orders/{orderNumber}` | `-` | `App\Http\Controllers\Api\Tenant\CustomerAccountController@showOrder` | `App\Http\Controllers\Api\Storefront\CustomerAccountController@showOrder` |
| `POST` | `api/customer/otp/request` | `-` | `App\Http\Controllers\Api\Tenant\CustomerAuthController@requestOtp` | `App\Http\Controllers\Api\Storefront\CustomerAuthController@requestOtp` |
| `POST` | `api/customer/otp/verify` | `-` | `App\Http\Controllers\Api\Tenant\CustomerAuthController@verifyOtp` | `App\Http\Controllers\Api\Storefront\CustomerAuthController@verifyOtp` |
| `POST` | `api/customer/products/{identifier}/reviews` | `-` | `App\Http\Controllers\Api\Tenant\TenantReviewController@store` | `App\Http\Controllers\Api\Storefront\ReviewController@store` |
| `PUT` | `api/customer/profile` | `-` | `App\Http\Controllers\Api\Tenant\CustomerAccountController@updateProfile` | `App\Http\Controllers\Api\Storefront\CustomerAccountController@updateProfile` |
| `GET\|HEAD` | `api/orders/{orderNumber}` | `-` | `App\Http\Controllers\Api\Tenant\TenantCheckoutController@showOrder` | `App\Http\Controllers\Api\Storefront\CheckoutController@showOrder` |
| `GET\|HEAD` | `api/product-layout/{identifier}` | `-` | `App\Http\Controllers\Api\Tenant\SitePageController@productLayout` | `App\Http\Controllers\Api\Storefront\SitePageController@productLayout` |
| `GET\|HEAD` | `api/products` | `-` | `App\Http\Controllers\Api\Tenant\TenantProductController@index` | `App\Http\Controllers\Api\Storefront\ProductController@index` |
| `GET\|HEAD` | `api/products/{identifier}` | `-` | `App\Http\Controllers\Api\Tenant\TenantProductController@show` | `App\Http\Controllers\Api\Storefront\ProductController@show` |
| `GET\|HEAD` | `api/products/{identifier}/reviews` | `-` | `App\Http\Controllers\Api\Tenant\TenantReviewController@index` | `App\Http\Controllers\Api\Storefront\ReviewController@index` |
| `GET\|HEAD` | `api/shop-info` | `-` | `App\Http\Controllers\Api\Tenant\TenantInfoController@show` | `App\Http\Controllers\Api\Storefront\InfoController@show` |
| `GET\|HEAD` | `api/site-pages/{slug}` | `-` | `App\Http\Controllers\Api\Tenant\SitePageController@show` | `App\Http\Controllers\Api\Storefront\SitePageController@show` |
| `GET\|HEAD` | `api/storefront-status` | `-` | `App\Http\Controllers\Api\Tenant\TenantInfoController@status` | `App\Http\Controllers\Api\Storefront\InfoController@status` |
| `GET\|HEAD` | `api/storefront-theme` | `-` | `App\Http\Controllers\Api\Tenant\SitePageController@theme` | `App\Http\Controllers\Api\Storefront\SitePageController@theme` |
| `GET\|HEAD` | `api/tenant-info` | `-` | `App\Http\Controllers\Api\Tenant\TenantInfoController@show` | `App\Http\Controllers\Api\Storefront\InfoController@show` |
