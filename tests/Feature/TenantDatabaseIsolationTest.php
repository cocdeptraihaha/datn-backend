<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\CustomerLoginOtpMail;
use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Discount;
use App\Models\InventoryLevel;
use App\Models\InventoryMovement;
use App\Models\Location;
use App\Models\Media;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\Plan;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\SitePage;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use App\Models\VariantAttributeValue;
use App\Services\Ai\AiSettingsService;
use App\Services\Checkout\DiscountService;
use App\Services\SitePage\SitePageService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Stancl\Tenancy\Bootstrappers\DatabaseTenancyBootstrapper;
use Tests\TestCase;

class TenantDatabaseIsolationTest extends TestCase
{
    private ?string $temporaryDatabaseDirectory = null;

    private ?string $originalDatabasePath = null;

    public function test_order_image_and_refund_links_are_scoped_to_tenant_even_when_ids_overlap(): void
    {
        $tenants = [$this->createTenant('order-presentation-a'), $this->createTenant('order-presentation-b')];
        $owner = User::factory()->create();
        $orders = [];
        foreach ($tenants as $index => $tenant) {
            UserTenant::create(['user_id' => $owner->id, 'tenant_id' => $tenant->id, 'role' => 'owner']);
            tenancy()->initialize($tenant);
            $product = Product::create(['name' => "Product {$index}", 'slug' => "product-{$index}", 'base_price' => 100000, 'is_active' => true]);
            $variant = ProductVariant::create(['product_id' => $product->id, 'sku' => "SKU-{$index}", 'price' => 100000, 'stock_quantity' => 1, 'is_active' => true]);
            $media = Media::create(['disk' => 'public', 'path' => "tenant-{$index}.png", 'url' => "https://cdn.example.test/tenant-{$index}.png", 'mime_type' => 'image/png', 'size_bytes' => 100]);
            ProductImage::create(['product_id' => $product->id, 'variant_id' => $variant->id, 'media_id' => $media->id, 'is_thumbnail' => true, 'sort_order' => 0]);
            $order = Order::create(['order_number' => "ORDER-{$index}", 'customer_name' => 'Test customer', 'customer_phone' => '0900000001', 'subtotal' => 100000, 'grand_total' => 100000, 'shipping_address' => ['city' => 'Test City']]);
            $order->items()->create(['variant_id' => $variant->id, 'product_name' => $product->name, 'sku' => $variant->sku, 'price' => 100000, 'quantity' => 1, 'total' => 100000]);
            OrderRefund::create(['order_id' => $order->id, 'amount_dong' => 1000, 'reason' => 'Refund fixture', 'status' => $index === 0 ? 'pending' : 'confirmed', 'requested_by' => $owner->id]);
            $orders[] = $order->id;
            tenancy()->end();
        }

        $this->assertSame($orders[0], $orders[1]);
        Sanctum::actingAs($owner);
        foreach ($tenants as $index => $tenant) {
            $this->withHeader('X-Tenant-Id', $tenant->id)
                ->getJson('/api/admin/orders/'.$orders[$index])->assertOk()
                ->assertJsonPath('data.items.0.image_url', "https://cdn.example.test/tenant-{$index}.png");
            $this->withHeader('X-Tenant-Id', $tenant->id)
                ->getJson('/api/admin/orders')->assertOk()
                ->assertJsonPath('data.0.refund_links.0.status', $index === 0 ? 'pending' : 'confirmed')
                ->assertJsonPath('data.0.item_preview.image_url', "https://cdn.example.test/tenant-{$index}.png");
        }
    }

    public function test_cancellation_refund_recipient_isolated_across_tenants_with_overlapping_ids(): void
    {
        Mail::fake();
        $tenantA = $this->createTenant('refund-recipient-a');
        $tenantB = $this->createTenant('refund-recipient-b');
        $ownerA = User::factory()->create();
        UserTenant::create(['user_id' => $ownerA->id, 'tenant_id' => $tenantA->id, 'role' => 'owner']);
        $accountA = CustomerAccount::create(['name' => 'Buyer A', 'email' => 'refund-a@example.test', 'password' => 'test-password']);
        $accountB = CustomerAccount::create(['name' => 'Buyer B', 'email' => 'refund-b@example.test', 'password' => 'test-password']);

        $refunds = [];
        foreach ([[$tenantA, $accountA, '1111111111'], [$tenantB, $accountB, '2222222222']] as [$tenant, $account, $number]) {
            $refunds[] = $tenant->run(function () use ($account, $number): OrderRefund {
                $customer = Customer::create(['customer_account_id' => $account->id, 'name' => $account->name, 'email' => $account->email]);
                $order = Order::create([
                    'order_number' => 'ORDER-SAME-NUMBER', 'customer_id' => $customer->id,
                    'customer_name' => $account->name, 'customer_email' => $account->email,
                    'customer_phone' => '0900000001', 'status' => 'cancelled',
                    'financial_status' => 'paid', 'fulfillment_status' => 'unfulfilled', 'payment_method' => 'banking',
                    'subtotal' => 100000, 'grand_total' => 100000, 'shipping_address' => ['city' => 'HCMC'],
                ]);

                return OrderRefund::create([
                    'order_id' => $order->id, 'cancellation_order_id' => $order->id,
                    'amount_dong' => 100000, 'reason' => 'Cancellation fixture', 'status' => 'pending',
                    'recipient_required' => true, 'bank_name' => 'Fixture Bank', 'bank_account_number' => $number,
                    'bank_account_holder' => $account->name, 'recipient_submitted_at' => now(),
                ]);
            });
        }
        $this->assertSame($refunds[0]->id, $refunds[1]->id);

        $ownerToken = $ownerA->createToken('owner-a')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->withHeader('X-Tenant-Id', $tenantA->id)
            ->getJson('/api/admin/refunds/'.$refunds[0]->id.'/recipient')->assertOk()
            ->assertJsonPath('data.bank_account_number', '1111111111');
        $this->app['auth']->forgetGuards();
        $this->withHeader('X-Tenant-Id', $tenantB->id)
            ->getJson('/api/admin/refunds/'.$refunds[1]->id.'/recipient')->assertForbidden();

        $customerToken = $accountA->createToken('buyer-a', ['customer', 'tenant:'.$tenantA->id])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$customerToken)
            ->getJson('http://refund-recipient-a.localhost/api/customer/orders/ORDER-SAME-NUMBER/cancellation-refund')
            ->assertOk()->assertJsonPath('data.bank_account_last4', '1111')
            ->assertJsonMissingPath('data.bank_account_number');
        $this->app['auth']->forgetGuards();
        $this->getJson('http://refund-recipient-b.localhost/api/customer/orders/ORDER-SAME-NUMBER/cancellation-refund')
            ->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->patchJson('http://refund-recipient-b.localhost/api/customer/orders/ORDER-SAME-NUMBER/cancellation-refund', [
            'bank_name' => 'Fixture Bank', 'bank_account_number' => '9999999999',
            'bank_account_holder' => 'Wrong recipient', 'confirmed' => true,
        ])->assertForbidden();

        $this->assertSame('2222222222', $tenantB->run(fn () => OrderRefund::findOrFail($refunds[1]->id)->bank_account_number));
    }

    public function test_tenant_a_cannot_read_or_update_records_that_exist_only_in_tenant_b(): void
    {
        $tenantA = $this->createTenant('store-isolation-a');
        $tenantB = $this->createTenant('store-isolation-b');

        $tenantAPath = database_path($tenantA->database()->getName());
        $tenantBPath = database_path($tenantB->database()->getName());
        $this->assertFileExists($tenantAPath);
        $this->assertFileExists($tenantBPath);
        $this->assertNotSame(realpath($tenantAPath), realpath($tenantBPath));
        $this->assertPathIsWithinTemporaryDirectory($tenantAPath);
        $this->assertPathIsWithinTemporaryDirectory($tenantBPath);

        $owner = User::factory()->create();
        UserTenant::create([
            'user_id' => $owner->id,
            'tenant_id' => $tenantA->id,
            'role' => 'owner',
        ]);
        Sanctum::actingAs($owner);

        tenancy()->initialize($tenantA);
        $productA = Product::create([
            'name' => 'Tenant A public product',
            'slug' => 'tenant-a-public-product',
            'base_price' => 29.90,
            'is_active' => true,
        ]);
        $orderA = Order::create([
            'order_number' => 'TENANT-A-ISOLATION-001',
            'customer_name' => 'Tenant A customer',
            'customer_phone' => '0900000001',
            'status' => 'open',
            'financial_status' => 'pending',
            'fulfillment_status' => 'unfulfilled',
            'payment_method' => 'cod',
            'subtotal' => 29.90,
            'discount_total' => 0,
            'shipping_total' => 0,
            'grand_total' => 29.90,
            'shipping_address' => ['city' => 'Test City'],
        ]);
        tenancy()->end();

        tenancy()->initialize($tenantA);
        SitePage::where('slug', 'home')->update([
            'published_data' => [
                'content' => [],
                'root' => [
                    'props' => [
                        'theme' => ['primary' => '#000000'],
                        'storefrontBanners' => [
                            [
                                'id' => 'tenant-a-banner',
                                'placement' => 'above-header',
                                'delay' => 0,
                                'content' => ['title' => 'Tenant A'],
                            ],
                        ],
                    ],
                ],
            ],
        ]);
        tenancy()->end();

        tenancy()->initialize($tenantB);
        SitePage::where('slug', 'home')->update([
            'published_data' => [
                'content' => [],
                'root' => [
                    'props' => [
                        'theme' => ['primary' => '#ffffff'],
                        'storefrontBanners' => [],
                    ],
                ],
            ],
        ]);
        tenancy()->end();

        $service = app(SitePageService::class);
        tenancy()->initialize($tenantA);
        $appearanceA = $service->publishedStorefrontAppearance();
        tenancy()->end();

        tenancy()->initialize($tenantB);
        $appearanceB = $service->publishedStorefrontAppearance();
        tenancy()->end();

        $this->assertSame('tenant-a-banner', $appearanceA['banners'][0]['id'] ?? null);
        $this->assertSame('#000000', $appearanceA['theme']['primary'] ?? null);
        $this->assertSame([], $appearanceB['banners']);
        $this->assertSame('#ffffff', $appearanceB['theme']['primary'] ?? null);

        tenancy()->initialize($tenantB);
        $product = new Product([
            'name' => 'Tenant B private product',
            'slug' => 'tenant-b-private-product',
            'base_price' => 49.90,
            'is_active' => true,
        ]);
        $product->id = 900001;
        $product->save();
        $order = new Order([
            'order_number' => 'TENANT-B-ISOLATION-001',
            'customer_name' => 'Tenant B customer',
            'customer_phone' => '0900000000',
            'status' => 'open',
            'financial_status' => 'pending',
            'fulfillment_status' => 'unfulfilled',
            'payment_method' => 'cod',
            'subtotal' => 49.90,
            'discount_total' => 0,
            'shipping_total' => 0,
            'grand_total' => 49.90,
            'shipping_address' => ['city' => 'Test City'],
        ]);
        $order->id = 900002;
        $order->save();
        $productId = $product->getKey();
        $orderId = $order->getKey();
        $this->assertNotNull($productId);
        $this->assertNotNull($orderId);
        $this->assertNotSame($productA->getKey(), $productId);
        $this->assertNotSame($orderA->getKey(), $orderId);
        $this->assertSame('open', $order->status);
        tenancy()->end();

        $this->withHeader('X-Tenant-Id', $tenantA->id);
        $this->getJson('/api/admin/products/'.$productA->getKey())->assertOk();
        $this->getJson('/api/admin/orders/'.$orderA->getKey())->assertOk();
        $this->getJson('/api/admin/products/'.$productId)->assertNotFound();
        $this->getJson('/api/admin/orders/'.$orderId)->assertNotFound();
        $this->putJson('/api/admin/orders/'.$orderId.'/status', [
            'status' => 'cancelled',
        ])->assertNotFound();

        tenancy()->initialize($tenantB);
        $this->assertSame('open', Order::findOrFail($orderId)->status);
        $this->assertSame('Tenant B private product', Product::findOrFail($productId)->name);
        tenancy()->end();
    }

    public function test_checkout_suggestions_only_read_the_active_tenant_database(): void
    {
        $a = $this->createTenant('coupon-store-a');
        $b = $this->createTenant('coupon-store-b');
        $discounts = app(DiscountService::class);
        tenancy()->initialize($a);
        Discount::create(['code' => 'ONLY-A', 'value' => 50, 'type' => 'fixed', 'show_at_checkout' => true]);
        $this->assertSame('ONLY-A', $discounts->bestPublicFor(100)['code']);
        tenancy()->end();
        tenancy()->initialize($b);
        $this->assertNull($discounts->bestPublicFor(100));
        Discount::create(['code' => 'ONLY-B', 'value' => 90, 'type' => 'fixed', 'show_at_checkout' => true]);
        $this->assertSame('ONLY-B', $discounts->bestPublicFor(100)['code']);
        tenancy()->end();
        tenancy()->initialize($a);
        $this->assertSame('ONLY-A', $discounts->bestPublicFor(100)['code']);
        tenancy()->end();
    }

    public function test_variant_attribute_updates_stay_within_the_current_tenant(): void
    {
        $tenantA = $this->createTenant('store-isolation-variant-a');
        $tenantB = $this->createTenant('store-isolation-variant-b');
        $owner = User::factory()->create();
        foreach ([$tenantA, $tenantB] as $tenant) {
            UserTenant::create([
                'user_id' => $owner->id,
                'tenant_id' => $tenant->id,
                'role' => 'owner',
            ]);
        }
        Sanctum::actingAs($owner);

        $tenantAIds = $tenantA->run(function (): array {
            $product = Product::create([
                'name' => 'Tenant A variant product',
                'slug' => 'tenant-a-variant-product',
                'base_price' => 100,
                'is_active' => true,
            ]);
            $color = Attribute::create(['name' => 'Màu sắc', 'code' => 'color', 'type' => 'color']);
            $red = AttributeValue::create(['attribute_id' => $color->id, 'value' => 'Đỏ']);
            $variant = ProductVariant::create([
                'product_id' => $product->id,
                'sku' => 'TENANT-A-VARIANT',
                'price' => 100,
                'stock_quantity' => 5,
                'options_summary' => ['color' => 'Đỏ'],
                'is_active' => true,
            ]);
            VariantAttributeValue::create([
                'variant_id' => $variant->id,
                'attribute_id' => $color->id,
                'attribute_value_id' => $red->id,
            ]);

            return ['product' => $product->id, 'variant' => $variant->id];
        });

        $tenantB->run(function (): void {
            $product = Product::create([
                'name' => 'Tenant B variant product',
                'slug' => 'tenant-b-variant-product',
                'base_price' => 200,
                'is_active' => true,
            ]);
            $color = Attribute::create(['name' => 'Màu sắc', 'code' => 'color', 'type' => 'color']);
            $blue = new AttributeValue(['attribute_id' => $color->id, 'value' => 'Xanh']);
            $blue->id = 900001;
            $blue->save();
            $variant = new ProductVariant([
                'product_id' => $product->id,
                'sku' => 'TENANT-B-VARIANT',
                'price' => 200,
                'stock_quantity' => 6,
                'options_summary' => ['color' => 'Xanh'],
                'is_active' => true,
            ]);
            $variant->id = 900002;
            $variant->save();
            VariantAttributeValue::create([
                'variant_id' => $variant->id,
                'attribute_id' => $color->id,
                'attribute_value_id' => $blue->id,
            ]);
        });

        $this->withHeader('X-Tenant-Id', $tenantA->id);

        $this->putJson('/api/admin/products/'.$tenantAIds['product'].'/variants/900002', [
            'sku' => 'HIJACKED-VARIANT',
            'price' => 1,
            'attribute_value_ids' => [],
        ])->assertNotFound();

        $this->putJson('/api/admin/products/'.$tenantAIds['product'], [
            'name' => 'Tenant A variant product',
            'slug' => 'tenant-a-variant-product',
            'variants' => [
                [
                    'id' => $tenantAIds['variant'],
                    'sku' => 'TENANT-A-VARIANT',
                    'price' => 100,
                    'stock_quantity' => 5,
                    'attribute_value_ids' => [900001],
                ],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['variants.0.attribute_value_ids.0']);

        $this->putJson('/api/admin/products/'.$tenantAIds['product'], [
            'name' => 'Tenant A variant product',
            'slug' => 'tenant-a-variant-product',
            'variants' => [
                [
                    'id' => $tenantAIds['variant'],
                    'sku' => 'TENANT-A-VARIANT',
                    'price' => 100,
                    'stock_quantity' => 5,
                    'attribute_value_ids' => [],
                ],
            ],
        ])->assertOk()
            ->assertJsonPath('data.variants.0.options_summary', [])
            ->assertJsonPath('data.variants.0.attribute_values', []);

        if (tenancy()->initialized) {
            tenancy()->end();
        }

        $this->assertSame([], $tenantA->run(fn () => ProductVariant::findOrFail($tenantAIds['variant'])->options_summary));
        $this->assertSame(0, $tenantA->run(fn () => VariantAttributeValue::where('variant_id', $tenantAIds['variant'])->count()));
        $this->assertSame(['color' => 'Xanh'], $tenantB->run(fn () => ProductVariant::findOrFail(900002)->options_summary));
        $this->assertSame('TENANT-B-VARIANT', $tenantB->run(fn () => ProductVariant::findOrFail(900002)->sku));
        $this->assertSame(1, $tenantB->run(fn () => VariantAttributeValue::where('variant_id', 900002)->count()));
        $this->assertSame('200.00', $tenantB->run(fn () => ProductVariant::findOrFail(900002)->price));
    }

    public function test_customer_otp_login_only_associates_guest_orders_in_the_current_tenant_database(): void
    {
        $tenantA = $this->createTenant('store-claim-a');
        $tenantB = $this->createTenant('store-claim-b');

        $orderA = $tenantA->run(fn () => Order::create([
            'order_number' => 'ORD-GUEST-CLAIM-A', 'customer_id' => null, 'customer_name' => 'Buyer A',
            'customer_phone' => '0900000001', 'customer_email' => 'Buyer@Example.Test',
            'grand_total' => 100000, 'shipping_address' => ['city' => 'HCMC'],
        ]));
        $orderB = $tenantB->run(fn () => Order::create([
            'order_number' => 'ORD-GUEST-CLAIM-B', 'customer_id' => null, 'customer_name' => 'Buyer B',
            'customer_phone' => '0900000001', 'customer_email' => 'Buyer@Example.Test',
            'grand_total' => 100000, 'shipping_address' => ['city' => 'HCMC'],
        ]));

        Mail::fake();
        $this->app['auth']->forgetGuards();
        $this->postJson('http://store-claim-a.localhost/api/customer/otp/request', ['email' => 'buyer@example.test'])
            ->assertOk();

        $code = null;
        Mail::assertSent(CustomerLoginOtpMail::class, function (CustomerLoginOtpMail $mail) use (&$code): bool {
            $code = $mail->code;

            return true;
        });

        $this->app['auth']->forgetGuards();
        $session = $this->postJson('http://store-claim-a.localhost/api/customer/otp/verify', [
            'email' => 'buyer@example.test',
            'code' => $code,
        ])->assertOk()->json();

        if (tenancy()->initialized) {
            tenancy()->end();
        }

        $this->assertSame($session['customer']['id'], $tenantA->run(fn () => Order::findOrFail($orderA->id)->customer_id));
        $this->assertNull($tenantB->run(fn () => Order::findOrFail($orderB->id)->customer_id));
    }

    public function test_parent_collection_with_same_slug_only_reads_each_tenant_descendants(): void
    {
        config(['semantic-search.enabled' => false, 'semantic-search.indexing_enabled' => false]);
        $tenantA = $this->createTenant('store-category-isolation-a');
        $tenantB = $this->createTenant('store-category-isolation-b');

        foreach ([[$tenantA, 'A'], [$tenantB, 'B']] as [$tenant, $label]) {
            $tenant->run(function () use ($label): void {
                $parent = Category::create(['name' => 'Dresses', 'slug' => 'shared-dresses']);
                $child = Category::create(['name' => 'Day dresses', 'slug' => 'shared-day-dresses', 'parent_id' => $parent->id]);
                Product::create([
                    'category_id' => $child->id, 'name' => 'Dress '.$label,
                    'slug' => 'dress-'.strtolower($label), 'base_price' => 100, 'is_active' => true,
                ]);
            });
        }

        foreach ([[$tenantA, 'A'], [$tenantB, 'B'], [$tenantA, 'A']] as [$tenant, $label]) {
            $url = 'http://'.$tenant->id.'.localhost/api/products?category_slug=shared-dresses';
            $this->getJson($url)->assertOk()->assertJsonPath('meta.tenant_id', $tenant->id)
                ->assertJsonPath('meta.total', 1)->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Dress '.$label);
            $this->getJson($url.'&search=dress')->assertOk()->assertJsonPath('meta.tenant_id', $tenant->id)
                ->assertJsonPath('meta.total', 1)->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Dress '.$label);
            if (tenancy()->initialized) {
                tenancy()->end();
            }
        }
    }

    public function test_inventory_history_reads_only_the_current_tenant_database(): void
    {
        $tenantA = $this->createTenant('store-inventory-history-a');
        $tenantB = $this->createTenant('store-inventory-history-b');
        $owner = User::factory()->create();
        foreach ([[$tenantA, 'A', 4], [$tenantB, 'B', 9]] as [$tenant, $label, $quantity]) {
            UserTenant::create(['user_id' => $owner->id, 'tenant_id' => $tenant->id, 'role' => 'owner']);
            $tenant->run(function () use ($label, $quantity): void {
                $location = Location::create(['name' => 'Warehouse '.$label, 'code' => 'WH-'.$label]);
                $product = Product::create(['name' => 'Movement product '.$label, 'slug' => 'movement-product', 'base_price' => 1000]);
                $variant = ProductVariant::create(['product_id' => $product->id, 'sku' => 'SHARED-SKU', 'price' => 1000, 'stock_quantity' => 0]);
                InventoryMovement::create([
                    'location_id' => $location->id, 'variant_id' => $variant->id,
                    'quantity_delta' => $quantity, 'balance_after' => $quantity, 'action_type' => 'manual_adjustment',
                ]);
            });
        }
        Sanctum::actingAs($owner);
        foreach ([[$tenantA, 'A', 4], [$tenantB, 'B', 9], [$tenantA, 'A', 4]] as [$tenant, $label, $quantity]) {
            $this->withHeader('X-Tenant-Id', $tenant->id)
                ->getJson('/api/admin/inventory/movements?search=shared-sku')
                ->assertOk()->assertJsonPath('meta.total', 1)
                ->assertJsonPath('data.0.variant.product_name', 'Movement product '.$label)
                ->assertJsonPath('data.0.quantity_delta', $quantity);
            if (tenancy()->initialized) {
                tenancy()->end();
            }
        }
    }

    public function test_storefront_stock_and_cart_overlay_only_read_current_tenant_levels(): void
    {
        $tenantA = $this->createTenant('store-stock-isolation-a');
        $tenantB = $this->createTenant('store-stock-isolation-b');
        $ids = [];

        foreach ([[$tenantA, false], [$tenantB, true]] as [$tenant, $sellable]) {
            $ids[] = $tenant->run(function () use ($sellable): int {
                $location = Location::create([
                    'name' => 'Warehouse', 'code' => 'SHARED-WH', 'is_active' => true, 'is_fulfillment' => $sellable,
                ]);
                $product = Product::create(['name' => 'Shared product', 'slug' => 'shared-product', 'base_price' => 1000, 'is_active' => true]);
                $variant = ProductVariant::create([
                    'product_id' => $product->id, 'sku' => 'SHARED-SKU', 'price' => 1000,
                    'stock_quantity' => 9, 'is_active' => true,
                ]);
                InventoryLevel::create([
                    'location_id' => $location->id, 'variant_id' => $variant->id,
                    'on_hand' => 9, 'committed' => 2, 'available' => 7,
                ]);

                return (int) $variant->id;
            });
        }
        $this->assertSame($ids[0], $ids[1]);

        foreach ([[$tenantA, 0], [$tenantB, 7], [$tenantA, 0]] as [$tenant, $available]) {
            $url = 'http://'.$tenant->id.'.localhost/api/';
            $this->getJson($url.'products/shared-product')->assertOk()
                ->assertJsonPath('data.variants.0.available', $available);
            $response = $this->withHeader('X-Cart-Session', 'shared-stock-cart')
                ->postJson($url.'cart/items', ['variant_id' => $ids[0], 'quantity' => 1]);
            if ($available > 0) {
                $response->assertOk()->assertJsonPath('data.items.0.variant.stock_quantity', 7);
            } else {
                $response->assertStatus(422);
            }

            if (tenancy()->initialized) {
                tenancy()->end();
            }
        }
    }

    public function test_ai_overview_switches_real_tenant_databases_and_limited_staff_sources(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-26 09:00:00', 'UTC'));
        $tenantA = $this->createTenant('ai-overview-a');
        $tenantB = $this->createTenant('ai-overview-b');
        $staff = User::factory()->create();
        foreach ([[$tenantA, ['orders.view', 'dashboard.view']], [$tenantB, ['orders.view']]] as [$tenant, $permissions]) {
            UserTenant::create([
                'user_id' => $staff->id, 'tenant_id' => $tenant->id, 'role' => 'staff', 'permissions' => $permissions,
            ]);
        }

        config(['services.gemini.key' => '']);
        Http::fake();

        foreach ([$tenantA, $tenantB] as $tenant) {
            tenancy()->initialize($tenant);
            app(AiSettingsService::class)->save([
                'merchant' => true, 'orders' => true, 'revenue' => true, 'inventory' => true, 'products' => true,
            ]);

            $orders = $tenant->id === $tenantA->id
                ? [
                    ['UNPAID', 'open', '2026-12-26 08:00:00', 100000, false],
                    ['CANCELLED', 'cancelled', '2026-12-26 08:00:00', 90000, false],
                    ['REMITTED', 'confirmed', '2026-12-26 08:00:00', 200000, true],
                    ['OLD-OPEN', 'open', '2026-12-25 16:59:59', 900000, false],
                ]
                : [['UNIQUE-B', 'open', '2026-12-26 08:00:00', 800000, false]];
            foreach ($orders as [$number, $status, $createdAt, $total, $remitted]) {
                $order = Order::create([
                    'order_number' => $tenant->id.'-'.$number, 'customer_name' => 'Fixture', 'customer_phone' => '0900000000',
                    'status' => $status, 'payment_method' => 'cod', 'financial_status' => $remitted ? 'paid' : 'pending',
                    'subtotal' => $total, 'grand_total' => $total, 'shipping_address' => ['city' => 'Test'],
                ]);
                $order->forceFill(['created_at' => $createdAt])->save();
                if ($remitted) {
                    $order->forceFill([
                        'cod_collected_at' => '2026-12-26 08:01:00', 'cod_collected_dong' => 150000,
                        'cod_remitted_at' => '2026-12-26 08:02:00', 'cod_remitted_dong' => 150000,
                    ])->save();
                }
            }
            tenancy()->end();
        }

        Sanctum::actingAs($staff);

        $first = $this->withHeader('X-Tenant-Id', $tenantA->id)->getJson('/api/admin/ai/overview')->assertOk();
        $firstValues = array_column($first->json('data.items'), 'value', 'key');
        $this->assertSame('2', $firstValues['open_orders']); // includes prior-day order
        $this->assertSame('3', $firstValues['orders']); // includes cancellation
        $this->assertSame('0', $firstValues['cod_pending']); // unpaid order not collected
        $this->assertSame('300.000 ₫', $firstValues['revenue']); // excludes cancellation
        $this->assertSame('150.000 ₫', $firstValues['receipts']); // includes only actually remitted
        $this->assertArrayNotHasKey('low_stock', $firstValues);

        $second = $this->withHeader('X-Tenant-Id', $tenantB->id)->getJson('/api/admin/ai/overview')->assertOk();
        $secondValues = array_column($second->json('data.items'), 'value', 'key');
        $this->assertSame(['open_orders' => '1', 'reconciliations' => '0', 'cod_pending' => '0', 'orders' => '1'], $secondValues);
        $this->assertArrayNotHasKey('revenue', $secondValues);
        $this->assertArrayNotHasKey('receipts', $secondValues);

        $back = $this->withHeader('X-Tenant-Id', $tenantA->id)->getJson('/api/admin/ai/overview')->assertOk();
        $this->assertSame($firstValues, array_column($back->json('data.items'), 'value', 'key'));
        Http::assertNothingSent();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', app()->environment(), 'This integration test must run in the testing environment.');

        $this->originalDatabasePath = app()->databasePath();
        $repoRoot = realpath(base_path('..'));
        $systemTemporaryDirectory = realpath(sys_get_temp_dir());
        $this->assertNotFalse($repoRoot, 'Could not resolve the repository path.');
        $this->assertNotFalse($systemTemporaryDirectory, 'Could not resolve the system temporary directory.');

        $directoryName = 'datn-tenant-isolation-'.bin2hex(random_bytes(8));
        $temporaryDirectory = $systemTemporaryDirectory.DIRECTORY_SEPARATOR.$directoryName;
        if (! mkdir($temporaryDirectory, 0700)) {
            $this->fail('Could not create an isolated temporary directory for SQLite databases.');
        }

        $this->temporaryDatabaseDirectory = $temporaryDirectory;

        try {
            $resolvedTemporaryDirectory = realpath($temporaryDirectory);
            $this->assertNotFalse($resolvedTemporaryDirectory);
            $this->assertFalse($this->pathIsWithin($resolvedTemporaryDirectory, $repoRoot), 'Temporary databases must stay outside the repository.');
            $this->temporaryDatabaseDirectory = $resolvedTemporaryDirectory;

            app()->useDatabasePath($this->temporaryDatabaseDirectory);
            config([
                'database.default' => 'sqlite',
                'database.connections.sqlite' => [
                    'driver' => 'sqlite',
                    'url' => null,
                    'database' => $this->temporaryDatabaseDirectory.DIRECTORY_SEPARATOR.'central-testing.sqlite',
                    'prefix' => '',
                    'foreign_key_constraints' => true,
                ],
                'tenancy.database.central_connection' => 'sqlite',
                'tenancy.database.template_tenant_connection' => 'sqlite',
                'tenancy.database.prefix' => 'isolated_',
                'tenancy.database.suffix' => '.sqlite',
                'tenancy.bootstrappers' => [
                    DatabaseTenancyBootstrapper::class,
                ],
            ]);

            $this->assertSame('sqlite', config('database.connections.sqlite.driver'));
            $centralDatabasePath = config('database.connections.sqlite.database');
            $this->assertPathIsWithinTemporaryDirectory($centralDatabasePath);
            DB::purge('sqlite');
            $this->artisan('migrate:fresh', [
                '--database' => 'sqlite',
                '--path' => base_path('database/migrations'),
                '--realpath' => true,
                '--force' => true,
            ])->assertSuccessful();
        } catch (\Throwable $exception) {
            DB::purge('tenant');
            DB::purge('sqlite');
            app()->useDatabasePath($this->originalDatabasePath);
            $this->removeTemporaryDatabaseDirectory();
            throw $exception;
        }
    }

    protected function tearDown(): void
    {
        try {
            if (tenancy()->initialized) {
                tenancy()->end();
            }
        } finally {
            DB::purge('tenant');
            DB::purge('sqlite');

            if ($this->originalDatabasePath !== null) {
                app()->useDatabasePath($this->originalDatabasePath);
            }

            $this->removeTemporaryDatabaseDirectory();
            parent::tearDown();
        }
    }

    private function createTenant(string $domain): Tenant
    {
        $tenant = Tenant::create(['id' => $domain, 'status' => 'active']);
        $tenant->domains()->create(['domain' => $domain.'.localhost']);
        // These tests exercise real tenant DB isolation, not expiry. Each
        // isolated seller explicitly has an assigned effective entitlement.
        $plan = Plan::firstOrCreate(['slug' => 'schema-isolation-test'], [
            'name' => 'Schema isolation fixture',
            'price' => 100000,
            'interval' => 'month',
            'limits' => ['max_products' => null, 'max_staff' => null, 'max_storage_mb' => null],
            'features' => [],
            'is_active' => true,
        ]);
        Subscription::create([
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
        ]);

        return $tenant;
    }

    private function assertPathIsWithinTemporaryDirectory(string $path): void
    {
        $resolvedPath = realpath($path);
        if ($resolvedPath === false) {
            $resolvedParent = realpath(dirname($path));
            $this->assertNotFalse($resolvedParent, 'Database path parent does not exist.');
            $resolvedPath = $resolvedParent.DIRECTORY_SEPARATOR.basename($path);
        }

        $this->assertTrue(
            $this->pathIsWithin($resolvedPath, $this->temporaryDatabaseDirectory),
            'Tenant SQLite database path escaped the isolated temporary directory.'
        );
    }

    private function pathIsWithin(string $path, string $directory): bool
    {
        $normalizedPath = rtrim(str_replace('\\', '/', $path), '/').'/';
        $normalizedDirectory = rtrim(str_replace('\\', '/', $directory), '/').'/';

        return str_starts_with(strtolower($normalizedPath), strtolower($normalizedDirectory));
    }

    private function removeTemporaryDatabaseDirectory(): void
    {
        if ($this->temporaryDatabaseDirectory === null || ! is_dir($this->temporaryDatabaseDirectory)) {
            return;
        }

        $repoRoot = realpath(base_path('..'));
        if ($repoRoot === false || $this->pathIsWithin($this->temporaryDatabaseDirectory, $repoRoot)) {
            throw new \RuntimeException('Refusing to remove a temporary database directory inside the repository.');
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->temporaryDatabaseDirectory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($this->temporaryDatabaseDirectory);
    }
}
