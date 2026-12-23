<?php

namespace Tests\Feature\Contract;

use App\Models\Invoice;
use App\Models\Order;
use App\Models\PaymentReconciliation;
use App\Models\User;
use App\Models\UserTenant;
use Database\Factories\TenantFactory;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\TenantApiTestCase;

class PaymentOperationsPermissionTest extends TenantApiTestCase
{
    public function test_new_payment_routes_are_registered_with_their_expected_guard(): void
    {
        $expected = [
            ['GET', 'api/admin/payment-reconciliations/{id}', 'tenant.permission:orders.view'],
            ['PATCH', 'api/admin/payment-reconciliations/{id}', 'tenant.permission:orders.update_status'],
            ['GET', 'api/admin/invoices', 'tenant.permission:invoices.view'],
            ['GET', 'api/admin/invoices/{invoice}', 'tenant.permission:invoices.view'],
            ['POST', 'api/admin/invoices', 'tenant.permission:invoices.create'],
            ['GET', 'api/admin/invoices/{invoice}/print', 'tenant.permission:invoices.print'],
            ['GET', 'api/admin/invoices/{invoice}/pdf', 'tenant.permission:invoices.print'],
            ['POST', 'api/admin/invoices/{invoice}/void', 'tenant.permission:invoices.void'],
            ['GET', 'api/admin/refunds', 'tenant.permission:orders.view'],
            ['POST', 'api/admin/orders/{id}/refunds', 'tenant.permission:orders.update_status'],
            ['POST', 'api/admin/refunds/{id}/approve', 'tenant.role:owner'],
            ['POST', 'api/admin/refunds/{id}/reject', 'tenant.role:owner'],
            ['POST', 'api/admin/refunds/{id}/confirm', 'tenant.role:owner'],
            ['GET', 'api/admin/cod-settlements', 'tenant.role:owner,admin'],
            ['POST', 'api/admin/cod-settlements', 'tenant.role:owner,admin'],
            ['GET', 'api/admin/payment-notices', 'tenant.permission:orders.view'],
            ['GET', 'api/admin/payment-report', 'tenant.role:owner,admin'],
            ['GET', 'api/admin/payment-report/export', 'tenant.role:owner,admin'],
            ['GET', 'api/superadmin/payments/unmatched', 'platform.permission:operations.view'],
            ['POST', 'api/customer/orders/{id}/payment/resume', 'customer.auth'],
            ['GET', 'api/customer/orders/{id}/receipt', 'customer.auth'],
            ['GET', 'api/customer/payment-notices', 'customer.auth'],
        ];

        foreach ($expected as [$method, $uri, $guard]) {
            $route = $this->findRoute($method, $uri);
            $this->assertNotNull($route, "Route {$method} {$uri} is missing.");

            $middleware = $route->gatherMiddleware();
            $this->assertContains($guard, $middleware, "Route {$method} {$uri} is missing guard {$guard}.");
        }
    }

    public function test_view_only_staff_cannot_resolve_a_reconciliation(): void
    {
        $row = PaymentReconciliation::create([
            'order_id' => null,
            'source' => 'bank_hub_ipn',
            'issue' => 'duplicate',
            'transaction_id' => 'TX-PERM-1',
            'expected_dong' => 1,
            'received_dong' => 1,
            'status' => 'open',
        ]);

        $this->actingAsStaff(['orders.view']);

        $this->patchJson($this->adminUrl('admin/payment-reconciliations/'.$row->id), [
            'status' => 'resolved',
        ])->assertForbidden();

        $this->assertSame('open', $row->fresh()->status);
    }

    public function test_staff_without_order_view_cannot_read_refunds_or_payment_notices(): void
    {
        $this->actingAsStaff(['inventory.view']);

        $this->getJson($this->adminUrl('admin/refunds'))->assertForbidden();
        $this->getJson($this->adminUrl('admin/payment-notices'))->assertForbidden();
        $this->postJson($this->adminUrl('admin/orders/1/refunds'), [])->assertForbidden();
    }

    public function test_staff_cannot_approve_refunds_or_touch_owner_reconciliation_tools(): void
    {
        $this->actingAsTenantRole('staff');

        $this->postJson($this->adminUrl('admin/refunds/1/approve'), [])->assertForbidden();
        $this->postJson($this->adminUrl('admin/refunds/1/reject'), [])->assertForbidden();
        $this->postJson($this->adminUrl('admin/refunds/1/confirm'), [])->assertForbidden();
        $this->getJson($this->adminUrl('admin/cod-settlements'))->assertForbidden();
        $this->postJson($this->adminUrl('admin/cod-settlements'), [])->assertForbidden();
        $this->getJson($this->adminUrl('admin/payment-report'))->assertForbidden();
        $this->getJson($this->adminUrl('admin/payment-report/export'))->assertForbidden();
    }

    public function test_staff_cannot_create_print_or_void_invoices(): void
    {
        $this->actingAsTenantRole('staff');
        $invoice = $this->makeInvoice('INV-PERM-1');

        $this->postJson($this->adminUrl('admin/invoices'), [])->assertForbidden();
        $this->getJson($this->adminUrl('admin/invoices/'.$invoice->id.'/print'))->assertForbidden();
        $this->getJson($this->adminUrl('admin/invoices/'.$invoice->id.'/pdf'))->assertForbidden();
        $this->postJson($this->adminUrl('admin/invoices/'.$invoice->id.'/void'), [])->assertForbidden();
    }

    public function test_customer_payment_routes_require_a_customer_session(): void
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create());
        $domain = 'customer-'.fake()->unique()->numerify('######').'.localhost';
        $tenant->domains()->create(['domain' => $domain]);

        $this->postJson($this->tenantUrl($domain, 'customer/orders/1/payment/resume'))->assertUnauthorized();
        $this->getJson($this->tenantUrl($domain, 'customer/orders/1/receipt'))->assertUnauthorized();
        $this->getJson($this->tenantUrl($domain, 'customer/payment-notices'))->assertUnauthorized();
    }

    public function test_platform_unmatched_queue_denies_a_regular_user(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => false]));

        $this->getJson('http://platform.localhost/api/superadmin/payments/unmatched')->assertForbidden();
    }

    public function test_legacy_vnpay_runtime_is_not_registered_or_configured(): void
    {
        $this->assertNull($this->findRoute('GET', 'api/checkout/vnpay-callback'));
        $this->assertNull($this->findRoute('POST', 'api/checkout/vnpay-callback'));
        $this->assertNull(config('services.vnpay'));
    }

    public function test_payment_report_method_filter_only_accepts_cod_and_banking(): void
    {
        $this->actingAsTenantRole('owner');

        foreach (['cod', 'banking'] as $method) {
            $this->getJson($this->adminUrl('admin/payment-report?method='.$method))
                ->assertOk()
                ->assertJsonPath('data.filters.method', $method);
        }

        $this->getJson($this->adminUrl('admin/payment-report?method=vnpay'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['method']);
    }

    private function findRoute(string $method, string $uri): ?RoutingRoute
    {
        return collect(Route::getRoutes()->getRoutes())->first(
            fn (RoutingRoute $route) => $route->uri() === $uri
                && in_array($method, $route->methods(), true),
        );
    }

    /**
     * Explicit staff permissions prove the permission array wins over the role
     * allowlist (the same rule `UserTenant::effectivePermissions()` enforces).
     *
     * @param  array<int, string>  $permissions
     */
    private function actingAsStaff(array $permissions): void
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create());
        $user = User::factory()->create();
        UserTenant::create([
            'user_id' => $user->id,
            'tenant_id' => $tenant->id,
            'role' => 'staff',
            'permissions' => $permissions,
        ]);
        Sanctum::actingAs($user);
        $this->withHeader('X-Tenant-Id', $tenant->id);
    }

    private function makeInvoice(string $number): Invoice
    {
        $order = Order::create([
            'order_number' => 'ORD-'.$number,
            'customer_name' => 'Khách',
            'customer_phone' => '0900000009',
            'grand_total' => 100,
            'shipping_address' => ['address' => '1 Trần Phú'],
        ]);

        return Invoice::create([
            'order_id' => $order->id,
            'invoice_number' => $number,
            'total_amount' => 100,
        ]);
    }
}
