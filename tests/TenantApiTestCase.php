<?php

namespace Tests;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Plan;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use Database\Factories\TenantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

abstract class TenantApiTestCase extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Keep tenant context resolution real while running tenant tables in the isolated test database.
        config(['tenancy.bootstrappers' => []]);
        $this->artisan('migrate', [
            '--path' => 'database/migrations/tenant',
            '--force' => true,
        ]);
    }

    protected function actingAsTenantRole(string $role = 'owner'): array
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create(['status' => 'active']));
        $domain = 'store-'.fake()->unique()->numerify('######').'.localhost';
        $tenant->domains()->create(['domain' => $domain]);

        $user = User::factory()->create();
        UserTenant::create([
            'user_id' => $user->id,
            'tenant_id' => $tenant->id,
            'role' => $role,
        ]);
        // Unrelated merchant/storefront tests run under an explicitly
        // entitled shop. Dedicated subscription tests remove/expire this
        // assignment to verify rejection; no production bypass is used.
        $plan = Plan::query()->firstOrCreate(['slug' => 'tenant-api-test-plan'], [
            'name' => 'Tenant API fixture plan',
            'price' => 250000,
            'interval' => 'month',
            'limits' => ['max_products' => null, 'max_staff' => null, 'max_storage_mb' => null],
            'features' => [],
            'is_active' => true,
        ]);
        Subscription::create([
            'user_id' => $user->id,
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
        ]);
        Sanctum::actingAs($user);
        $this->withHeader('X-Tenant-Id', $tenant->id);

        return [$tenant, $user, $domain];
    }

    protected function giveActiveSubscription(User $user): Subscription
    {
        $plan = Plan::query()->firstOrCreate(
            ['slug' => 'test-starter'],
            [
                'name' => 'Test Starter',
                'price' => 250000.00,
                'interval' => 'month',
                'features' => [],
                'is_active' => true,
            ],
        );

        return Subscription::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
        ]);
    }

    protected function tenantUrl(string $domain, string $path): string
    {
        return 'http://'.$domain.'/api/'.$path;
    }

    protected function adminUrl(string $path): string
    {
        return 'http://'.config('tenancy.root_domain', 'localhost').'/api/'.$path;
    }

    protected function makeCheckoutVariant(
        string $price = '100000.00',
        int $stock = 5,
        bool $active = true,
        ?string $sku = null,
    ): ProductVariant {
        $product = Product::create([
            'name' => 'Test product '.uniqid(),
            'slug' => 'test-product-'.uniqid(),
            'base_price' => $price,
            'is_active' => $active,
        ]);

        return ProductVariant::create([
            'product_id' => $product->id,
            'sku' => $sku ?? 'SKU-'.uniqid(),
            'price' => $price,
            'stock_quantity' => $stock,
            'is_active' => $active,
        ]);
    }

    /**
     * @param  ProductVariant|array<int, ProductVariant>  $variants
     */
    protected function makeCheckoutCart(
        ProductVariant|array $variants,
        int $quantity = 1,
        ?string $sessionId = null,
        string $prefix = 'cart-session',
    ): string {
        $sessionId ??= $prefix.'-'.uniqid();
        $cart = Cart::create(['session_id' => $sessionId]);

        foreach (is_array($variants) ? $variants : [$variants] as $variant) {
            CartItem::create([
                'cart_id' => $cart->id,
                'variant_id' => $variant->id,
                'quantity' => $quantity,
            ]);
        }

        return $sessionId;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function makeCheckoutPayload(string $sessionId, array $overrides = []): array
    {
        return array_merge([
            'session_id' => $sessionId,
            'customer_name' => 'Checkout Customer',
            'customer_phone' => '090'.fake()->numerify('#######'),
            'customer_email' => 'checkout@example.test',
            'shipping_address' => ['address' => '1 Test Street', 'city' => 'HCM'],
            'payment_method' => 'cod',
        ], $overrides);
    }

    /**
     * @return array{0: CustomerAccount, 1: Customer}
     */
    protected function createCustomerAccountFixture(string $email): array
    {
        $account = CustomerAccount::create([
            'name' => 'Khách Kiểm Thử',
            'email' => $email,
            'phone' => '0901234567',
            'password' => 'password',
        ]);

        $customer = Customer::create([
            'customer_account_id' => $account->id,
            'name' => 'Khách Kiểm Thử',
            'email' => $email,
            'phone' => '0901234567',
        ]);

        return [$account, $customer];
    }
}
