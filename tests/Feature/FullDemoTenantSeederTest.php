<?php

namespace Tests\Feature;

use App\Models\BankHubPayment;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\CheckoutQuote;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\DiscountRedemption;
use App\Models\InventoryLevel;
use App\Models\InventoryMovement;
use App\Models\InventoryReservation;
use App\Models\Media;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\PaymentEvent;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\Review;
use App\Models\SitePage;
use App\Services\Inventory\InventoryService;
use App\Support\Money;
use Database\Factories\TenantFactory;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\FullDemoTenantSeeder;
use Database\Seeders\TenantSitePageSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TenantApiTestCase;

class FullDemoTenantSeederTest extends TenantApiTestCase
{
    /**
     * @return array<int, array{0: string}>
     */
    public static function profiles(): array
    {
        return [['bep-nha'], ['goc-so']];
    }

    #[DataProvider('profiles')]
    public function test_it_seeds_a_coherent_full_demo_profile_and_stays_idempotent(string $profile): void
    {
        $scenario = json_decode(
            File::get(database_path('seeders/data/demo-scenarios.json')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        )[$profile];

        $accounts = [];

        foreach ($scenario['customers'] as $index => $row) {
            $accounts[$row['slug']] = CustomerAccount::create([
                'name' => $row['name'],
                'email' => $row['slug'].'@example.invalid',
                'phone' => '090'.str_pad((string) $index, 7, '0', STR_PAD_LEFT),
                'password' => 'password',
            ])->id;
        }

        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create());
        $domain = 'demo-'.$profile.'.localhost';
        $tenant->domains()->create(['domain' => $domain]);

        tenancy()->initialize($tenant);
        $mediaUrl = null;

        try {
            app(TenantSitePageSeeder::class)->run();

            $defaultHome = SitePage::query()->where('slug', 'home')->firstOrFail();

            $this->assertSame('Trang chủ', $defaultHome->title);
            $this->assertSame(1, (int) $defaultHome->draft_version);
            $this->assertSame(1, (int) $defaultHome->published_version);

            $seeder = app(FullDemoTenantSeeder::class);
            $stats = $seeder->seedProfile($profile, $accounts);

            $this->assertSame($profile, $stats['profile']);
            $this->assertSame(20, $stats['catalog_products']);
            $this->assertSame(12, Customer::query()->whereNotNull('customer_account_id')->count());
            $this->assertSame(60, Order::query()->where('order_number', 'like', $this->orderPrefix($profile))->count());

            $this->assertCustomerLinks($accounts);
            $this->assertInventoryMatchesVariantMirror();
            $this->assertOrderTotalsAndLifecycle($profile);
            $this->assertPaymentEvidence();
            $this->assertDiscountsAndReturns();
            $this->assertContentCartsAndReviews($stats);
            $this->assertNotificationCutoff();
            $this->assertHomeUpgrade($profile, $scenario, $stats);
            $this->assertReservationRelease($profile);
            $this->assertRepresentativeProductImage($profile);

            $before = $this->snapshot();
            $seeder->seedProfile($profile, $accounts);
            $this->assertSame($before, $this->snapshot());

            $demoMax = (int) Order::query()
                ->where('order_number', 'like', $this->orderPrefix($profile))
                ->max('id');

            DB::table('order_notification_settings')->delete();
            $seeder->seedProfile($profile, $accounts);

            $this->assertSame(max(0, $demoMax - 6), (int) DB::table('order_notification_settings')->value('cutoff_order_id'));

            $manualCutoff = max(0, $demoMax - 2);
            DB::table('order_notification_settings')->where('id', 1)->update(['cutoff_order_id' => $manualCutoff]);
            $seeder->seedProfile($profile, $accounts);

            $this->assertSame($manualCutoff, (int) DB::table('order_notification_settings')->value('cutoff_order_id'));

            $home = SitePage::query()->where('slug', 'home')->firstOrFail();
            $editedDraft = $home->draft_data;
            $editedDraft['root']['props']['title'] = 'Tiêu đề merchant đã sửa';

            $home->forceFill([
                'title' => 'Tiêu đề merchant đã sửa',
                'draft_version' => 7,
                'draft_data' => $editedDraft,
            ])->saveQuietly();

            $seeder->seedProfile($profile, $accounts);
            $home->refresh();

            $this->assertSame('Tiêu đề merchant đã sửa', $home->title);
            $this->assertSame(7, (int) $home->draft_version);
            $this->assertSame($editedDraft, $home->draft_data);

            $mediaUrl = Media::query()->where('path', 'demo-media/'.$profile.'.png')->value('url');
        } finally {
            if (tenancy()->initialized) {
                tenancy()->end();
            }
        }

        $this->assertNotNull($mediaUrl);

        $theme = $this->getJson($this->tenantUrl($domain, 'storefront-theme'))->assertOk();
        $theme->assertJsonPath('data.banners.0.content.desktopImage.media.url', $mediaUrl);
        $theme->assertJsonPath('data.banners.0.content.mobileImage.media.url', $mediaUrl);
        $this->assertNotEmpty($theme->json('data.banners.0.content.description'));
    }

    /**
     * @param  array<string, int>  $accounts
     */
    private function assertCustomerLinks(array $accounts): void
    {
        $linked = Customer::query()->get();

        $this->assertCount(12, $linked);

        foreach ($linked as $customer) {
            $this->assertContains((int) $customer->customer_account_id, array_map('intval', array_values($accounts)));
            $this->assertIsArray($customer->default_address);
            $this->assertNotEmpty($customer->default_address['street'] ?? null);
            $this->assertNotEmpty($customer->default_address['city'] ?? null);
            $this->assertGreaterThan(0, $customer->loyalty_points);
        }
    }

    private function assertInventoryMatchesVariantMirror(): void
    {
        $this->assertSame(2, InventoryLevel::query()->distinct()->count('location_id'));

        foreach (ProductVariant::query()->with('inventoryLevels')->get() as $variant) {
            $available = (int) $variant->inventoryLevels->sum('available');

            $this->assertSame((int) $variant->stock_quantity, $available, 'Stock mirror must equal location availability.');
            $this->assertGreaterThanOrEqual(0, $available);
        }
    }

    private function assertOrderTotalsAndLifecycle(string $profile): void
    {
        $orders = Order::query()->where('order_number', 'like', $this->orderPrefix($profile))->with('items')->get();

        $this->assertCount(60, $orders);

        foreach ($orders as $order) {
            $subtotal = Money::centsToDong(Money::toCents((string) $order->subtotal));
            $discount = Money::centsToDong(Money::toCents((string) $order->discount_total));
            $shipping = Money::centsToDong(Money::toCents((string) $order->shipping_total));
            $grand = Money::centsToDong(Money::toCents((string) $order->grand_total));

            $this->assertSame($subtotal - $discount + $shipping, $grand, $order->order_number);
            $this->assertSame($grand, (int) $order->items->sum('line_net_dong'), $order->order_number);
            $this->assertTrue($order->created_at->greaterThanOrEqualTo(now()->subDays(91)));
            $this->assertTrue($order->created_at->lessThanOrEqualTo(now()), $order->order_number.' must not be in the future');

            if ($order->status === 'completed') {
                $this->assertSame('delivered', $order->fulfillment_status);
                $this->assertNotNull($order->delivered_at);
                $this->assertNotNull($order->completed_at);
                $this->assertTrue($order->completed_at->greaterThanOrEqualTo($order->delivered_at));
            }

            if ($order->fulfillment_status === 'delivered') {
                $this->assertNotNull($order->delivered_at);
                $this->assertNotNull($order->confirmed_at);
            }

            if ($order->status === 'cancelled') {
                $this->assertNotNull($order->cancelled_at);
            }
        }
    }

    private function assertPaymentEvidence(): void
    {
        $remitted = Order::query()
            ->where('payment_method', 'cod')
            ->whereNotNull('cod_remitted_at')
            ->with('paymentEvents')
            ->get();

        $this->assertNotEmpty($remitted);

        foreach ($remitted as $order) {
            $this->assertSame($order->grandTotalDong(), (int) $order->cod_remitted_dong);
            $this->assertSame($order->grandTotalDong(), (int) $order->cod_collected_dong);
            $this->assertTrue($order->paymentEvents->contains(
                fn (PaymentEvent $event): bool => $event->event_type === PaymentEvent::CUSTOMER_COLLECTED,
            ));
            $this->assertTrue($order->paymentEvents->contains(
                fn (PaymentEvent $event): bool => $event->event_type === PaymentEvent::MERCHANT_REMITTED,
            ));
        }

        $collectedOnly = Order::query()
            ->whereNotNull('cod_collected_at')
            ->whereNull('cod_remitted_at')
            ->with('paymentEvents')
            ->get();

        $this->assertNotEmpty($collectedOnly);

        foreach ($collectedOnly as $order) {
            $this->assertSame($order->grandTotalDong(), (int) $order->cod_collected_dong);
            $this->assertFalse($order->paymentEvents->contains(
                fn (PaymentEvent $event): bool => $event->event_type === PaymentEvent::MERCHANT_REMITTED,
            ));
        }

        $this->assertTrue(BankHubPayment::query()->exists());
        $this->assertSame(0, PaymentEvent::query()
            ->where('event_type', PaymentEvent::BANK_IPN_MATCHED)
            ->where('is_sandbox', false)
            ->count());
        $this->assertGreaterThan(0, PaymentEvent::query()
            ->where('event_type', PaymentEvent::BANK_IPN_MATCHED)
            ->where('is_sandbox', true)
            ->count());
    }

    private function assertDiscountsAndReturns(): void
    {
        foreach (DiscountRedemption::query()->get()->groupBy('order_id') as $orderId => $redemptions) {
            $order = Order::query()->findOrFail((int) $orderId);
            $discount = Money::centsToDong(Money::toCents((string) $order->discount_total));

            $this->assertSame($discount, (int) $redemptions->sum('amount_dong'));
        }

        $this->assertSame(2, OrderReturn::query()->count());
        $this->assertTrue(OrderReturn::query()->where('status', 'restocked')->exists());
        $this->assertTrue(OrderReturn::query()->where('status', 'pending')->exists());
        $this->assertGreaterThanOrEqual(1, InventoryMovement::query()->where('action_type', 'return_restock')->count());
    }

    /**
     * @param  array<string, mixed>  $stats
     */
    private function assertContentCartsAndReviews(array $stats): void
    {
        $home = SitePage::query()->where('slug', 'home')->firstOrFail();

        $this->assertNotEmpty($home->published_data['root']['props']['storefrontBanners'] ?? []);
        $this->assertGreaterThan((int) $home->published_version, (int) $home->draft_version);
        $this->assertNotSame($home->draft_data, $home->published_data);

        $guestCart = Cart::query()->where('session_id', $stats['demo_guest_cart_session'])->first();

        $this->assertNotNull($guestCart);
        $this->assertGreaterThan(0, CartItem::query()->where('cart_id', $guestCart->id)->count());
        $this->assertTrue(CheckoutQuote::query()
            ->where('token_hash', hash('sha256', $stats['demo_quote_token']))
            ->where('status', 'open')
            ->exists());

        $this->assertSame(6, Review::query()->count());
        $statuses = Review::query()->pluck('status')->all();

        $this->assertContains('approved', $statuses);
        $this->assertContains('pending', $statuses);
        $this->assertContains('rejected', $statuses);

        foreach (Review::query()->get() as $review) {
            $eligible = Order::query()
                ->where('customer_id', $review->customer_id)
                ->whereIn('fulfillment_status', ['delivered', 'returned'])
                ->whereHas('items.variant', fn ($query) => $query->where('product_id', $review->product_id))
                ->exists();

            $this->assertTrue($eligible, 'A review must reference a product from a delivered order line.');
        }

        $this->assertTrue(Order::query()->whereNull('customer_id')->exists());
    }

    private function assertNotificationCutoff(): void
    {
        $cutoff = (int) DB::table('order_notification_settings')->value('cutoff_order_id');
        $latest = (int) Order::query()->max('id');

        $this->assertGreaterThanOrEqual(0, $cutoff);
        $this->assertLessThanOrEqual($latest, $cutoff);
    }

    /**
     * @param  array<string, mixed>  $scenario
     * @param  array<string, mixed>  $stats
     */
    private function assertHomeUpgrade(string $profile, array $scenario, array $stats): void
    {
        $home = SitePage::query()->where('slug', 'home')->firstOrFail();

        $this->assertSame($scenario['shop_name'], $home->title);
        $this->assertSame($scenario['shop_name'], $home->published_title);
        $this->assertSame(3, (int) $home->draft_version);
        $this->assertSame(2, (int) $home->published_version);
        $this->assertGreaterThan((int) $home->published_version, (int) $home->draft_version);
        $this->assertSame(6, SitePage::query()->count());
        $this->assertSame(3, $stats['home_page']['draft_version'] ?? null);
        $this->assertSame(2, $stats['home_page']['published_version'] ?? null);
        $this->assertSame(1, $stats['home_page']['storefront_banners'] ?? null);

        $banners = $home->published_data['root']['props']['storefrontBanners'] ?? [];

        $this->assertNotEmpty($banners);

        $content = $banners[0]['content'] ?? [];

        $this->assertArrayHasKey('description', $content);
        $this->assertArrayHasKey('desktopImage', $content);
        $this->assertArrayHasKey('mobileImage', $content);
        $this->assertArrayNotHasKey('text', $content);
        $this->assertArrayNotHasKey('image', $content);

        $publishedTypes = array_column($home->published_data['content'] ?? [], 'type');
        $draftTypes = array_column($home->draft_data['content'] ?? [], 'type');

        $this->assertNotContains('CampaignBanner', $publishedTypes);
        $this->assertContains('CampaignBanner', $draftTypes);

        $campaign = null;

        foreach ($home->draft_data['content'] ?? [] as $block) {
            if (($block['type'] ?? null) === 'CampaignBanner') {
                $campaign = $block;
                break;
            }
        }

        $this->assertNotNull($campaign);

        $slide = $campaign['props']['slides'][0] ?? [];

        $this->assertArrayHasKey('description', $slide);
        $this->assertArrayHasKey('desktopImage', $slide);
        $this->assertArrayHasKey('mobileImage', $slide);
        $this->assertArrayNotHasKey('text', $slide);
        $this->assertArrayNotHasKey('image', $slide);
    }

    private function assertReservationRelease(string $profile): void
    {
        $order = Order::query()
            ->where('order_number', 'like', $this->orderPrefix($profile))
            ->where('status', 'open')
            ->where('fulfillment_status', 'unfulfilled')
            ->with('items')
            ->firstOrFail();

        $expected = $order->items
            ->groupBy('variant_id')
            ->map(fn ($items): int => (int) $items->sum('quantity'))
            ->sortKeys()
            ->toArray();

        $actual = InventoryReservation::query()
            ->where('checkout_id', $order->order_number)
            ->where('status', 'reserved')
            ->get()
            ->groupBy('variant_id')
            ->map(fn ($rows): int => (int) $rows->sum('quantity'))
            ->sortKeys()
            ->toArray();

        $this->assertNotEmpty($expected);
        $this->assertSame($expected, $actual);

        $inventory = app(InventoryService::class);
        $variantId = (int) $order->items->first()->variant_id;
        $quantity = (int) $order->items->where('variant_id', $variantId)->sum('quantity');
        $before = $inventory->availableFor($variantId);

        $this->assertGreaterThan(0, $inventory->releaseForOrder($order));
        $this->assertSame($before + $quantity, $inventory->availableFor($variantId));

        $this->assertSame(0, $inventory->releaseForOrder($order));
        $this->assertSame($before + $quantity, $inventory->availableFor($variantId));
        $this->assertSame(0, InventoryReservation::query()
            ->where('checkout_id', $order->order_number)
            ->where('status', 'reserved')
            ->count());
    }

    private function assertRepresentativeProductImage(string $profile): void
    {
        $this->assertSame(1, ProductImage::query()->count());

        $slug = 'demo-'.$profile.'-'.DemoCatalogSeeder::REPRESENTATIVE_SLUGS[$profile];

        $this->assertTrue(ProductImage::query()
            ->whereHas('product', fn ($query) => $query->where('slug', $slug))
            ->exists());
    }

    private function orderPrefix(string $profile): string
    {
        return 'DEMO-'.strtoupper(str_replace('-', '', $profile)).'-%';
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(): array
    {
        return [
            'orders' => Order::query()->count(),
            'products' => Product::query()->count(),
            'customers' => Customer::query()->count(),
            'payment_events' => PaymentEvent::query()->count(),
            'levels' => InventoryLevel::query()->count(),
            'movements' => InventoryMovement::query()->count(),
            'returns' => OrderReturn::query()->count(),
            'reviews' => Review::query()->count(),
            'product_images' => ProductImage::query()->count(),
            'reservations' => InventoryReservation::query()->count(),
            'home' => SitePage::query()->where('slug', 'home')->first()?->only([
                'title', 'draft_version', 'published_version', 'draft_data', 'published_data',
            ]),
            'stock' => ProductVariant::query()->orderBy('id')->pluck('stock_quantity', 'id')->all(),
        ];
    }
}
