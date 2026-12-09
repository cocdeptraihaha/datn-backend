<?php

namespace Database\Seeders;

use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\BankHubPayment;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\CheckoutQuote;
use App\Models\Customer;
use App\Models\Discount;
use App\Models\DiscountRedemption;
use App\Models\Fulfillment;
use App\Models\InventoryLevel;
use App\Models\InventoryMovement;
use App\Models\Invoice;
use App\Models\Location;
use App\Models\Media;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderReturn;
use App\Models\PaymentEvent;
use App\Models\PaymentReconciliation;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductSpecTemplate;
use App\Models\ProductVariant;
use App\Models\Review;
use App\Models\ReviewImage;
use App\Models\SitePage;
use App\Models\UserTenant;
use App\Models\VariantAttributeValue;
use App\Services\Checkout\DiscountService;
use App\Services\Checkout\QuoteService;
use App\Services\Checkout\ShippingPolicy;
use App\Services\Checkout\TaxProfile;
use App\Services\InventoryService;
use App\Services\Tenant\DashboardCache;
use App\Services\Tenant\StorefrontCache;
use App\Support\Money;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;

/**
 * Full demo fixtures for one tenant profile.
 *
 * `seedProfile()` is called inside an initialized tenancy. It seeds the
 * profile catalog through DemoCatalogSeeder, then layers customers, inventory,
 * lifecycle orders, COD/sandbox evidence, discounts, returns, reviews, invoices
 * and home page content on top. Every identifier is deterministic, so a rerun
 * only creates missing rows and never duplicates events, stock or orders.
 */
class FullDemoTenantSeeder extends Seeder
{
    public const ORDERS_PER_SHOP = 60;

    public const ORDER_WINDOW_DAYS = 90;

    public function run(): void
    {
        throw new RuntimeException(
            'FullDemoTenantSeeder requires an explicit profile. Call seedProfile($profile, $customerAccountIds) inside an initialized tenancy.'
        );
    }

    /**
     * @param  array<string, int|string>  $customerAccountIds  profile customer slug => central CustomerAccount id
     * @return array<string, mixed>
     */
    public function seedProfile(string $profile, array $customerAccountIds): array
    {
        $this->assertProfile($profile);

        if (! tenancy()->initialized) {
            throw new RuntimeException('FullDemoTenantSeeder::seedProfile must run inside an initialized tenancy.');
        }

        $scenario = $this->scenario($profile);
        $this->assertCustomerAccountIds($scenario, $customerAccountIds);

        return DB::transaction(function () use ($profile, $scenario, $customerAccountIds): array {
            $this->seedCatalog($profile);
            $products = $this->catalogProducts($profile);
            $media = $this->seedMedia($profile, $scenario);
            $this->seedProductPresentation($profile, $products);
            $customers = $this->seedCustomers($scenario, $customerAccountIds);
            $locations = $this->seedLocations($profile, $scenario);
            $discounts = $this->seedDiscounts($scenario);
            $this->seedInventory($profile, $products, $locations);

            $orders = $this->seedOrders($profile, $scenario, $products, $customers, $discounts);
            $this->seedReviews($scenario, $orders, $media);
            $this->seedReturns($orders, $media);
            $this->seedCartsAndQuote($profile, $products, $customers);
            $this->seedPaymentReconciliation($profile);
            $this->seedOrderNotifications($profile);
            $this->seedHomePage($profile, $scenario, $media);

            StorefrontCache::invalidate();
            DashboardCache::forget();

            return $this->report($profile, $scenario);
        });
    }

    private function assertProfile(string $profile): void
    {
        if (! class_exists(DemoCatalogSeeder::class)) {
            throw new RuntimeException('DemoCatalogSeeder is required before full demo fixtures can be seeded.');
        }

        if (! in_array($profile, DemoCatalogSeeder::PROFILES, true)) {
            throw new RuntimeException(
                'Unknown demo profile ['.$profile.']. Expected one of: '.implode(', ', DemoCatalogSeeder::PROFILES).'.'
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function scenario(string $profile): array
    {
        $path = database_path('seeders/data/demo-scenarios.json');

        if (! File::isFile($path)) {
            throw new RuntimeException("Demo scenario data file is missing: {$path}.");
        }

        try {
            $data = json_decode(File::get($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Demo scenario data is not valid JSON: '.$exception->getMessage(), 0, $exception);
        }

        $scenario = is_array($data) ? ($data[$profile] ?? null) : null;

        if (! is_array($scenario)) {
            throw new RuntimeException("Demo scenario data has no [{$profile}] profile.");
        }

        foreach (['shop_name', 'tagline'] as $field) {
            if (! is_string($scenario[$field] ?? null) || trim($scenario[$field]) === '') {
                throw new RuntimeException("Demo scenario [{$profile}] is missing a non-empty [{$field}] string.");
            }
        }

        foreach (['locations' => 2, 'customers' => 12, 'reviews' => 6, 'promos' => 3] as $field => $minimum) {
            if (! is_array($scenario[$field] ?? null) || count($scenario[$field]) < $minimum) {
                throw new RuntimeException("Demo scenario [{$profile}] must contain at least {$minimum} [{$field}] rows.");
            }
        }

        return $scenario;
    }

    /**
     * @param  array<string, mixed>  $scenario
     * @param  array<string, int|string>  $customerAccountIds
     */
    private function assertCustomerAccountIds(array $scenario, array $customerAccountIds): void
    {
        $missing = [];

        foreach ($scenario['customers'] as $row) {
            $slug = (string) ($row['slug'] ?? '');

            if ($slug === '' || ! isset($customerAccountIds[$slug]) || (int) $customerAccountIds[$slug] < 1) {
                $missing[] = $slug === '' ? '(empty slug)' : $slug;
            }
        }

        if ($missing !== []) {
            throw new RuntimeException(
                'Missing central CustomerAccount id for demo customer slugs: '.implode(', ', $missing).'.'
            );
        }
    }

    private function seedCatalog(string $profile): void
    {
        $seeder = app(DemoCatalogSeeder::class);

        if (! method_exists($seeder, 'seedProfile')) {
            throw new RuntimeException('DemoCatalogSeeder no longer exposes seedProfile(string $profile).');
        }

        $seeder->seedProfile($profile);
    }

    /**
     * @return Collection<int, Product>
     */
    private function catalogProducts(string $profile): Collection
    {
        $products = Product::query()
            ->where('slug', 'like', 'demo-'.$profile.'-%')
            ->with(['variants', 'category'])
            ->orderBy('id')
            ->get();

        if ($products->count() !== DemoCatalogSeeder::ROWS_PER_PROFILE) {
            throw new RuntimeException(
                'Expected '.DemoCatalogSeeder::ROWS_PER_PROFILE." demo products for [{$profile}], found {$products->count()}."
            );
        }

        return $products;
    }

    /**
     * @param  array<string, mixed>  $scenario
     */
    private function seedMedia(string $profile, array $scenario): Media
    {
        $path = 'demo-media/'.$profile.'.png';
        $absolute = public_path($path);

        return Media::query()->firstOrCreate(
            ['path' => $path],
            [
                'disk' => 'public',
                'url' => '/'.$path,
                'mime_type' => 'image/png',
                'size_bytes' => File::isFile($absolute) ? File::size($absolute) : 0,
                'alt_text' => $scenario['shop_name'].' - ảnh demo cục bộ',
            ],
        );
    }

    /**
     * @param  Collection<int, Product>  $products
     */
    private function seedProductPresentation(string $profile, Collection $products): void
    {
        foreach ($products as $product) {
            if ($product->specs === null) {
                $product->forceFill([
                    'specs' => [
                        'origin' => 'Việt Nam',
                        'material' => 'Chất liệu demo dùng cho dữ liệu mẫu',
                        'warranty' => '12 tháng',
                        'category' => $product->category?->name,
                    ],
                ])->saveQuietly();
            }

            $attribute = Attribute::query()->firstOrCreate(
                ['code' => 'demo-'.$profile.'-'.$product->id.'-option'],
                ['name' => 'Phân loại', 'type' => 'select'],
            );

            foreach ($product->variants as $variant) {
                $label = implode(' · ', array_values($variant->options_summary ?? []));

                if ($label === '') {
                    $label = $variant->sku;
                }

                $value = AttributeValue::query()->firstOrCreate(
                    ['attribute_id' => $attribute->id, 'value' => $label],
                );

                VariantAttributeValue::query()->firstOrCreate(
                    ['variant_id' => $variant->id, 'attribute_id' => $attribute->id],
                    ['attribute_value_id' => $value->id],
                );
            }
        }

        $categories = $products->pluck('category')->filter()->unique('id');

        foreach ($categories as $category) {
            ProductSpecTemplate::query()->firstOrCreate(
                ['name_key' => Str::lower('demo-'.$profile.'-'.Str::slug($category->name))],
                [
                    'name' => 'Thông số '.$category->name,
                    'fields' => ['Chất liệu', 'Kích thước', 'Xuất xứ', 'Bảo hành'],
                ],
            );
        }
    }

    /**
     * @param  array<string, mixed>  $scenario
     * @param  array<string, int|string>  $customerAccountIds
     * @return array<string, Customer>
     */
    private function seedCustomers(array $scenario, array $customerAccountIds): array
    {
        $customers = [];

        foreach ($scenario['customers'] as $index => $row) {
            $slug = (string) $row['slug'];
            $phone = '09'.str_pad((string) $index, 7, '0', STR_PAD_LEFT);

            $customers[$slug] = Customer::query()->firstOrCreate(
                ['customer_account_id' => (int) $customerAccountIds[$slug]],
                [
                    'name' => $row['name'],
                    'email' => $slug.'@example.invalid',
                    'phone' => $phone,
                    'gender' => $index % 2 === 0 ? 'female' : 'male',
                    'default_address' => [
                        'recipient_name' => $row['name'],
                        'phone' => $phone,
                        'street' => 'Số '.(($index % 20) + 1).' Đường Demo',
                        'ward' => 'Phường Demo '.($index + 1),
                        'district' => 'Quận Demo '.($index + 1),
                        'city' => $row['city'],
                        'province_code' => null,
                        'ward_code' => null,
                    ],
                    'loyalty_points' => 35 * ($index + 1),
                ],
            );
        }

        return $customers;
    }

    /**
     * @param  array<string, mixed>  $scenario
     * @return array<int, Location>
     */
    private function seedLocations(string $profile, array $scenario): array
    {
        $locations = [];

        foreach (array_values($scenario['locations']) as $index => $name) {
            $locations[] = Location::query()->firstOrCreate(
                ['code' => 'demo-'.$profile.'-loc-'.($index + 1)],
                [
                    'name' => $name,
                    'address' => 'Số '.(10 + $index).' Đường Demo, Việt Nam',
                    'is_fulfillment' => true,
                    'is_default' => false,
                    'is_active' => true,
                ],
            );
        }

        if (isset($locations[0]) && ! Location::query()->where('is_default', true)->exists()) {
            $locations[0]->forceFill(['is_default' => true])->saveQuietly();
        }

        return $locations;
    }

    /**
     * @param  array<string, mixed>  $scenario
     * @return array<int, Discount>
     */
    private function seedDiscounts(array $scenario): array
    {
        $discounts = [];

        foreach ($scenario['promos'] as $promo) {
            $discounts[] = Discount::query()->firstOrCreate(
                ['code' => $promo['code']],
                [
                    'type' => 'percentage',
                    'value' => number_format((float) $promo['percent'], 2, '.', ''),
                    'min_requirement' => null,
                    'usage_limit' => 100,
                    'start_date' => now()->subDays(120),
                    'end_date' => now()->addDays(120),
                ],
            );
        }

        return $discounts;
    }

    /**
     * @param  Collection<int, Product>  $products
     * @param  array<int, Location>  $locations
     */
    private function seedInventory(string $profile, Collection $products, array $locations): void
    {
        foreach ($products as $product) {
            foreach ($product->variants as $variant) {
                $stock = max(0, (int) $variant->stock_quantity);
                $secondary = intdiv($stock, 3);
                $split = [$stock - $secondary, $secondary];

                foreach ($locations as $index => $location) {
                    $onHand = $split[$index] ?? 0;

                    $level = InventoryLevel::query()->firstOrCreate(
                        ['location_id' => $location->id, 'variant_id' => $variant->id],
                        ['on_hand' => $onHand, 'committed' => 0, 'available' => $onHand, 'incoming' => 0],
                    );

                    if ($level->wasRecentlyCreated) {
                        InventoryMovement::query()->firstOrCreate(
                            [
                                'location_id' => $location->id,
                                'variant_id' => $variant->id,
                                'action_type' => 'purchase_receive',
                                'reference_type' => 'demo_seed',
                                'reference_id' => $profile.'-'.$variant->id,
                            ],
                            ['quantity_delta' => $onHand, 'balance_after' => $onHand, 'created_by' => null],
                        );
                    }
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $scenario
     * @param  Collection<int, Product>  $products
     * @param  array<string, Customer>  $customers
     * @param  array<int, Discount>  $discounts
     * @return array<int, Order>
     */
    private function seedOrders(
        string $profile,
        array $scenario,
        Collection $products,
        array $customers,
        array $discounts,
    ): array {
        $code = $this->profileCode($profile);
        $orders = [];
        $customerCount = count($scenario['customers']);

        for ($index = 0; $index < self::ORDERS_PER_SHOP; $index++) {
            $number = 'DEMO-'.$code.'-'.str_pad((string) ($index + 1), 4, '0', STR_PAD_LEFT);

            $existing = Order::query()->where('order_number', $number)->first();

            if ($existing !== null) {
                $existing->load('items.variant');
                $orders[] = $existing;

                continue;
            }

            $blueprint = $this->orderBlueprint($index);
            $now = now();
            $createdAt = $now->copy()->subDays($blueprint['days'])->setTime(8 + (($index * 3) % 10), ($index * 7) % 60, 0);

            if ($createdAt->greaterThan($now)) {
                $createdAt = $now->copy()->subDay()->setTime(8 + (($index * 3) % 10), ($index * 7) % 60, 0);
            }

            $guest = ! empty($blueprint['guest']) || $index % 23 === 0;
            $customer = null;

            if (! $guest) {
                $customerSlug = $scenario['customers'][($index * 7 + 3) % $customerCount]['slug'];
                $customer = $customers[$customerSlug] ?? null;
            }

            $lines = $this->orderLines($index, $products);

            if ($lines === []) {
                continue;
            }

            $subtotalDong = 0;

            foreach ($lines as $line) {
                $subtotalDong += $line['total'];
            }

            [$promo, $discountDong] = $this->resolvePromo($index, $subtotalDong, $discounts);
            $allocation = $discountDong > 0
                ? Money::allocate($discountDong, array_map(fn (array $line): int => $line['total'] * Money::SCALE, $lines))
                : array_fill(0, count($lines), 0);

            $grandDong = $subtotalDong - $discountDong;

            $deliveredAt = $blueprint['fulfillment'] === 'delivered'
                ? $createdAt->copy()->addDays(1 + ($index % 3))->addHours(1)
                : null;
            $confirmedAt = in_array($blueprint['status'], ['confirmed', 'completed', 'cancelled'], true)
                ? $createdAt->copy()->addHours(2)
                : null;
            $completedAt = $blueprint['status'] === 'completed' && $deliveredAt !== null
                ? $deliveredAt->copy()->addHours(2)
                : null;
            $cancelledAt = ! empty($blueprint['cancel']) ? $createdAt->copy()->addHours(3) : null;

            $order = new Order;
            $order->fill([
                'order_number' => $number,
                'customer_id' => $customer?->id,
                'customer_name' => $customer?->name ?? 'Khách vãng lai '.($index + 1),
                'customer_phone' => $customer?->phone ?? '09000000'.str_pad((string) ($index % 100), 2, '0', STR_PAD_LEFT),
                'customer_email' => $customer?->email ?? 'guest-'.($index + 1).'@demo.invalid',
                'status' => $blueprint['status'],
                'financial_status' => $blueprint['financial'],
                'fulfillment_status' => $blueprint['fulfillment'],
                'payment_method' => $blueprint['payment'],
                'subtotal' => Money::toDecimal($subtotalDong),
                'discount_total' => Money::toDecimal($discountDong),
                'shipping_total' => Money::toDecimal(0),
                'grand_total' => Money::toDecimal($grandDong),
                'shipping_address' => $customer?->default_address ?? $this->guestAddress($index),
                'notes' => 'Đơn hàng demo cho hồ sơ '.$profile.'.',
                'confirmed_at' => $confirmedAt,
                'completed_at' => $completedAt,
                'cancelled_at' => $cancelledAt,
                'delivered_at' => $deliveredAt,
                'shipping_policy' => ShippingPolicy::snapshot(),
                'tax_profile' => TaxProfile::snapshot(),
                'discount_snapshot' => $promo === null ? null : [
                    'code' => $promo->code,
                    'type' => $promo->type,
                    'value' => (string) $promo->value,
                    'amount_dong' => $discountDong,
                ],
                'pricing_snapshot' => [
                    'currency' => 'VND',
                    'source' => 'demo_seed',
                    'subtotal_dong' => $subtotalDong,
                    'discount_dong' => $discountDong,
                    'grand_total_dong' => $grandDong,
                ],
            ]);
            $order->created_at = $createdAt;
            $order->updated_at = $createdAt;
            $order->saveQuietly();

            if ($blueprint['cod'] !== null && $deliveredAt !== null) {
                $collectedAt = $deliveredAt->copy()->addHours(3);

                $order->forceFill([
                    'cod_collected_at' => $collectedAt,
                    'cod_collected_dong' => $grandDong,
                    'cod_collection_reference' => 'DEMO-COD-'.$number,
                ])->saveQuietly();

                if ($blueprint['cod'] === 'remitted') {
                    $order->forceFill([
                        'cod_remitted_at' => $collectedAt->copy()->addDays(1),
                        'cod_remitted_dong' => $grandDong,
                        'cod_remittance_reference' => 'DEMO-REMIT-'.$number,
                    ])->saveQuietly();
                }
            }

            foreach ($lines as $lineIndex => $line) {
                $discountShare = $allocation[$lineIndex] ?? 0;

                OrderItem::query()->create([
                    'order_id' => $order->id,
                    'variant_id' => $line['variant']->id,
                    'product_name' => $line['product']->name,
                    'variant_title' => $line['title'],
                    'sku' => $line['variant']->sku,
                    'price' => Money::toDecimal($line['unit']),
                    'quantity' => $line['quantity'],
                    'total' => Money::toDecimal($line['total']),
                    'discount_dong' => $discountShare,
                    'line_net_dong' => $line['total'] - $discountShare,
                    'options_snapshot' => $line['variant']->options_summary,
                ]);
            }

            if (in_array($blueprint['status'], ['open', 'confirmed'], true) && $blueprint['fulfillment'] === 'unfulfilled') {
                $inventory = app(InventoryService::class);
                $locationId = $inventory->defaultLocationId();

                foreach ($lines as $line) {
                    $quantity = (int) $line['quantity'];
                    $variantId = (int) $line['variant']->id;

                    $inventory->adjustInventory($locationId, $variantId, $quantity, 'on_hand', 'demo_opening_committed');
                    $inventory->reserve($variantId, $quantity, $number);
                }
            }

            if ($promo !== null && $discountDong > 0) {
                DiscountRedemption::query()->firstOrCreate(
                    ['discount_id' => $promo->id, 'order_id' => $order->id],
                    [
                        'code' => $promo->code,
                        'type' => $promo->type,
                        'value' => (string) $promo->value,
                        'amount_dong' => $discountDong,
                    ],
                );
            }

            if (in_array($blueprint['fulfillment'], ['fulfilled', 'delivered'], true)) {
                Fulfillment::query()->firstOrCreate(
                    ['order_id' => $order->id],
                    [
                        'status' => $blueprint['fulfillment'] === 'delivered' ? 'delivered' : 'shipped',
                        'tracking_number' => 'DEMO-'.$number,
                        'shipping_provider' => 'GHN DEMO',
                    ],
                );
            }

            if ($blueprint['status'] === 'completed' && $index % 3 === 0) {
                Invoice::query()->firstOrCreate(
                    ['invoice_number' => 'INV-'.$number],
                    [
                        'order_id' => $order->id,
                        'total_amount' => Money::toDecimal($grandDong),
                        'vat_amount' => Money::toDecimal(0),
                        'status' => 'issued',
                    ],
                );
            }

            $this->seedOrderPaymentEvidence($profile, $index, $order, $blueprint, $grandDong);

            $order->load('items.variant');
            $orders[] = $order;
        }

        return $orders;
    }

    /**
     * @param  array<int, Discount>  $discounts
     * @return array{0: Discount|null, 1: int}
     */
    private function resolvePromo(int $index, int $subtotalDong, array $discounts): array
    {
        if ($discounts === [] || $index % 4 !== 0) {
            return [null, 0];
        }

        $promo = $discounts[$index % count($discounts)];

        if ($promo->min_requirement !== null
            && Money::toCents($subtotalDong) < Money::toCents((string) $promo->min_requirement)) {
            return [null, 0];
        }

        $amount = DiscountService::percentageOf($subtotalDong, Money::toCents((string) $promo->value));

        return [$promo, max(0, min($amount, $subtotalDong))];
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return array<int, array{product: Product, variant: ProductVariant, quantity: int, unit: int, total: int, title: string}>
     */
    private function orderLines(int $index, Collection $products): array
    {
        $lines = [];
        $usedProducts = [];
        $lineCount = 1 + ($index % 3);
        $productCount = $products->count();

        for ($line = 0; $line < $lineCount; $line++) {
            $productIndex = ($index * 7 + $line * 11) % $productCount;

            while (in_array($productIndex, $usedProducts, true)) {
                $productIndex = ($productIndex + 1) % $productCount;
            }

            $usedProducts[] = $productIndex;
            $product = $products[$productIndex];
            $variants = $product->variants;

            if ($variants->isEmpty()) {
                continue;
            }

            $variant = $variants[($index + $line) % $variants->count()];
            $quantity = 1 + (($index + $line) % 2);
            $unit = Money::centsToDong(Money::toCents((string) $variant->price));
            $title = implode(' · ', array_values($variant->options_summary ?? [])) ?: $variant->sku;

            $lines[] = [
                'product' => $product,
                'variant' => $variant,
                'quantity' => $quantity,
                'unit' => $unit,
                'total' => $unit * $quantity,
                'title' => $title,
            ];
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $blueprint
     */
    private function seedOrderPaymentEvidence(string $profile, int $index, Order $order, array $blueprint, int $grandDong): void
    {
        if ($blueprint['cod'] !== null) {
            PaymentEvent::query()->firstOrCreate(
                ['order_id' => $order->id, 'event_type' => PaymentEvent::CUSTOMER_COLLECTED],
                [
                    'actor_type' => 'system',
                    'actor_id' => null,
                    'amount_dong' => $grandDong,
                    'is_sandbox' => false,
                    'evidence_type' => 'attestation',
                    'evidence_reference' => 'DEMO-COD-'.$order->order_number,
                    'note' => 'Bằng chứng COD mô phỏng cục bộ.',
                    'meta' => ['expected_dong' => $grandDong, 'matches_order_total' => true],
                    'occurred_at' => $order->cod_collected_at ?? $order->created_at,
                ],
            );

            if ($blueprint['cod'] === 'remitted') {
                PaymentEvent::query()->firstOrCreate(
                    ['order_id' => $order->id, 'event_type' => PaymentEvent::MERCHANT_REMITTED],
                    [
                        'actor_type' => 'system',
                        'actor_id' => null,
                        'amount_dong' => $grandDong,
                        'is_sandbox' => false,
                        'evidence_type' => 'bank_reference',
                        'evidence_reference' => 'DEMO-REMIT-'.$order->order_number,
                        'note' => 'Đối soát COD mô phỏng cục bộ.',
                        'meta' => ['expected_dong' => $grandDong, 'collected_dong' => $grandDong],
                        'occurred_at' => $order->cod_remitted_at ?? $order->cod_collected_at ?? $order->created_at,
                    ],
                );
            }
        }

        if ($blueprint['payment'] !== 'banking') {
            return;
        }

        $paidAt = $order->delivered_at?->copy()->subDay() ?? $order->created_at->copy()->addDay();
        $transferCode = 'DEMO'.$this->profileCode($profile).str_pad((string) ($index + 1), 4, '0', STR_PAD_LEFT).'BH';

        BankHubPayment::query()->firstOrCreate(
            ['order_id' => $order->id],
            [
                'transfer_code' => $transferCode,
                'token_hash' => hash('sha256', 'demo-bank-token:'.$profile.':'.$order->order_number),
                'token_nonce' => null,
                'account_xid' => $this->demoUuid('demo-bank-account:'.$profile),
                'bank_bin' => '970422',
                'bank_name' => 'Ngân hàng TMCP Quân đội (demo)',
                'account_number' => '0000000001',
                'account_holder' => 'DATN DEMO',
                'amount_vnd' => $grandDong,
                'transaction_id' => 'DEMO-TXN-'.$this->profileCode($profile).'-'.($index + 1),
                'paid_at' => $paidAt,
                'simulation_requested_at' => null,
            ],
        );

        PaymentEvent::query()->firstOrCreate(
            ['order_id' => $order->id, 'event_type' => PaymentEvent::BANK_IPN_MATCHED],
            [
                'actor_type' => 'system',
                'actor_id' => null,
                'amount_dong' => $grandDong,
                'is_sandbox' => true,
                'evidence_type' => 'bank_transfer',
                'evidence_reference' => 'DEMO-TXN-'.$this->profileCode($profile).'-'.($index + 1),
                'note' => 'SePay sandbox mô phỏng cục bộ; không gọi dịch vụ hay IPN thật.',
                'meta' => ['transfer_code' => $transferCode, 'sandbox' => true],
                'occurred_at' => $paidAt,
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function orderBlueprint(int $index): array
    {
        return match ($index % 12) {
            0 => ['days' => 30 + ($index % 55), 'status' => 'completed', 'fulfillment' => 'delivered', 'financial' => 'paid', 'payment' => 'cod', 'cod' => 'remitted'],
            1 => ['days' => 28 + ($index % 50), 'status' => 'completed', 'fulfillment' => 'delivered', 'financial' => 'paid', 'payment' => 'banking', 'cod' => null],
            2 => ['days' => 12 + ($index % 12), 'status' => 'completed', 'fulfillment' => 'delivered', 'financial' => 'pending', 'payment' => 'cod', 'cod' => 'collected'],
            3 => ['days' => 16 + ($index % 40), 'status' => 'confirmed', 'fulfillment' => 'delivered', 'financial' => 'paid', 'payment' => 'cod', 'cod' => 'remitted'],
            4 => ['days' => 4 + ($index % 5), 'status' => 'confirmed', 'fulfillment' => 'fulfilled', 'financial' => 'pending', 'payment' => 'cod', 'cod' => null],
            5 => ['days' => 2 + ($index % 4), 'status' => 'confirmed', 'fulfillment' => 'unfulfilled', 'financial' => 'pending', 'payment' => 'cod', 'cod' => null],
            6 => ['days' => $index % 2, 'status' => 'open', 'fulfillment' => 'unfulfilled', 'financial' => 'pending', 'payment' => 'cod', 'cod' => null],
            7 => ['days' => 6 + ($index % 24), 'status' => 'cancelled', 'fulfillment' => 'unfulfilled', 'financial' => 'pending', 'payment' => 'cod', 'cod' => null, 'cancel' => true],
            8 => ['days' => 40 + ($index % 40), 'status' => 'completed', 'fulfillment' => 'delivered', 'financial' => 'paid', 'payment' => 'cod', 'cod' => 'remitted'],
            9 => ['days' => 22 + ($index % 50), 'status' => 'completed', 'fulfillment' => 'delivered', 'financial' => 'paid', 'payment' => 'cod', 'cod' => 'remitted'],
            10 => ['days' => 8 + ($index % 8), 'status' => 'completed', 'fulfillment' => 'delivered', 'financial' => 'pending', 'payment' => 'cod', 'cod' => 'collected'],
            default => ['days' => $index % 3, 'status' => 'open', 'fulfillment' => 'unfulfilled', 'financial' => 'pending', 'payment' => 'cod', 'cod' => null, 'guest' => true],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function guestAddress(int $index): array
    {
        return [
            'recipient_name' => 'Khách vãng lai '.($index + 1),
            'phone' => '09000000'.str_pad((string) ($index % 100), 2, '0', STR_PAD_LEFT),
            'street' => 'Số '.(($index % 20) + 1).' Đường Demo',
            'ward' => 'Phường Demo',
            'district' => 'Quận Demo',
            'city' => 'TP. Hồ Chí Minh',
            'province_code' => null,
            'ward_code' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $scenario
     * @param  array<int, Order>  $orders
     */
    private function seedReviews(array $scenario, array $orders, Media $media): void
    {
        $candidates = [];

        foreach ($orders as $order) {
            if ($order->customer_id === null || ! in_array($order->fulfillment_status, ['delivered', 'returned'], true)) {
                continue;
            }

            foreach ($order->items as $item) {
                if ($item->variant?->product_id) {
                    $candidates[] = [
                        'product_id' => (int) $item->variant->product_id,
                        'customer_id' => (int) $order->customer_id,
                        'at' => $order->delivered_at,
                    ];
                }
            }
        }

        if ($candidates === []) {
            return;
        }

        $statuses = ['approved', 'approved', 'approved', 'approved', 'pending', 'rejected'];
        $ratings = [5, 4, 5, 4, 3, 2];

        foreach ($scenario['reviews'] as $index => $comment) {
            $candidate = $candidates[($index * 5 + 1) % count($candidates)];

            $review = Review::query()->firstOrCreate(
                [
                    'product_id' => $candidate['product_id'],
                    'customer_id' => $candidate['customer_id'],
                    'comment' => $comment,
                ],
                [
                    'rating' => $ratings[$index] ?? 4,
                    'status' => $statuses[$index] ?? 'approved',
                ],
            );

            if (! $review->wasRecentlyCreated) {
                continue;
            }

            if ($candidate['at'] !== null) {
                $review->created_at = $candidate['at']->copy()->addDay();
                $review->updated_at = $review->created_at;
                $review->saveQuietly();
            }

            if ($index === 0) {
                ReviewImage::query()->firstOrCreate(
                    ['review_id' => $review->id, 'media_id' => $media->id],
                    ['sort_order' => 0],
                );
            }
        }
    }

    /**
     * @param  array<int, Order>  $orders
     */
    private function seedReturns(array $orders, Media $media): void
    {
        $delivered = array_values(array_filter(
            $orders,
            fn (Order $order): bool => in_array($order->fulfillment_status, ['delivered', 'returned'], true)
                && $order->items->isNotEmpty(),
        ));

        if (count($delivered) < 2) {
            return;
        }

        $this->createReturn($delivered[0], 'restocked', 'Hàng lỗi nhẹ đã nhập lại kho', $media);
        $this->createReturn($delivered[1], 'pending', 'Khách yêu cầu đổi sản phẩm', $media);
    }

    private function createReturn(Order $order, string $status, string $reason, Media $media): void
    {
        $return = OrderReturn::query()->firstOrCreate(
            ['order_id' => $order->id, 'reason' => $reason],
            ['status' => $status, 'image_media_ids' => [$media->id]],
        );

        if (! $return->wasRecentlyCreated) {
            return;
        }

        $order->forceFill([
            'status' => 'cancelled',
            'fulfillment_status' => 'returned',
            'cancelled_at' => ($order->delivered_at ?? now())->copy()->addDay(),
        ])->saveQuietly();

        if ($status !== 'restocked') {
            return;
        }

        $inventory = app(InventoryService::class);

        foreach ($order->items as $item) {
            if ($item->variant_id) {
                $inventory->restock((int) $item->variant_id, (int) $item->quantity);
            }
        }
    }

    /**
     * @param  Collection<int, Product>  $products
     * @param  array<string, Customer>  $customers
     */
    private function seedCartsAndQuote(string $profile, Collection $products, array $customers): void
    {
        $guestSession = 'demo-'.$profile.'-guest-cart';
        $guestCart = Cart::query()->firstOrCreate(['session_id' => $guestSession], ['customer_id' => null]);

        $availableVariants = $products
            ->flatMap(fn (Product $product) => $product->variants)
            ->filter(fn (ProductVariant $variant): bool => (int) $variant->stock_quantity > 0)
            ->take(2)
            ->values();

        foreach ($availableVariants as $variant) {
            CartItem::query()->firstOrCreate(
                ['cart_id' => $guestCart->id, 'variant_id' => $variant->id],
                ['quantity' => 1],
            );
        }

        $firstCustomer = reset($customers);

        if ($firstCustomer instanceof Customer && $availableVariants->isNotEmpty()) {
            $customerCart = Cart::query()->firstOrCreate(
                ['session_id' => 'demo-'.$profile.'-customer-cart'],
                ['customer_id' => $firstCustomer->id],
            );

            CartItem::query()->firstOrCreate(
                ['cart_id' => $customerCart->id, 'variant_id' => $availableVariants->last()->id],
                ['quantity' => 2],
            );
        }

        $demoTokenHash = hash('sha256', $this->demoQuoteToken($profile));
        $quote = CheckoutQuote::query()->where('token_hash', $demoTokenHash)->first();

        if ($quote === null && $guestCart->items()->exists()) {
            $quotes = app(QuoteService::class);
            $computed = $quotes->compute($guestCart->load('items.variant.product'), null);
            $quote = $quotes->persist($computed, $guestSession)['quote'];

            $quote->forceFill([
                'token_hash' => $demoTokenHash,
                'status' => 'open',
                'expires_at' => now()->addDay(),
            ])->saveQuietly();
        }

        if ($quote !== null && $quote->status === 'open' && $quote->expires_at->isPast()) {
            $quote->forceFill(['expires_at' => now()->addDay()])->saveQuietly();
        }
    }

    private function seedPaymentReconciliation(string $profile): void
    {
        PaymentReconciliation::query()->firstOrCreate(
            [
                'source' => 'bank_hub_ipn',
                'issue' => 'unmatched_reference',
                'transaction_id' => 'DEMO-UNMATCHED-'.$this->profileCode($profile),
            ],
            [
                'order_id' => null,
                'transfer_code' => 'DEMOUNMATCHED'.$this->profileCode($profile),
                'expected_dong' => null,
                'received_dong' => 150000,
                'payload' => ['note' => 'Khoản chuyển khoản sandbox không khớp đơn; dữ liệu mô phỏng cục bộ.'],
                'status' => PaymentReconciliation::OPEN,
            ],
        );
    }

    private function seedOrderNotifications(string $profile): void
    {
        if (! Schema::hasTable('order_notification_settings')) {
            return;
        }

        $demoOrderIds = Order::query()
            ->where('order_number', 'like', 'DEMO-'.$this->profileCode($profile).'-%')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id);

        $defaultCutoff = max(0, (int) $demoOrderIds->max() - 6);

        DB::table('order_notification_settings')->insertOrIgnore([
            'id' => 1,
            'cutoff_order_id' => $defaultCutoff,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $cutoff = (int) (DB::table('order_notification_settings')->where('id', 1)->value('cutoff_order_id') ?? $defaultCutoff);

        if (! Schema::hasTable('order_notification_reads')) {
            return;
        }

        $userId = (int) UserTenant::query()
            ->where('tenant_id', (string) tenant('id'))
            ->orderBy('id')
            ->value('user_id');

        if ($userId < 1) {
            return;
        }

        $recent = $demoOrderIds
            ->filter(fn (int $id): bool => $id > $cutoff)
            ->sortDesc()
            ->take(6)
            ->values();

        foreach ($recent->take(3) as $orderId) {
            DB::table('order_notification_reads')->insertOrIgnore([
                'order_id' => (int) $orderId,
                'user_id' => $userId,
                'read_at' => now(),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $scenario
     */
    private function seedHomePage(string $profile, array $scenario, Media $media): void
    {
        $payload = $this->homePagePayload($profile, $scenario, $media);
        $existing = SitePage::query()->where('slug', 'home')->first();

        if ($existing === null) {
            SitePage::query()->create([
                'slug' => 'home',
                'title' => $scenario['shop_name'],
                'published_title' => $scenario['shop_name'],
                'page_type' => 'home',
                'draft_data' => $payload['draft_data'],
                'published_data' => $payload['published_data'],
                'draft_version' => 2,
                'published_version' => 1,
                'published_at' => now(),
            ]);

            return;
        }

        if (! $this->isUntouchedProvisioningHome($existing)) {
            return;
        }

        $existing->forceFill([
            'title' => $scenario['shop_name'],
            'published_title' => $scenario['shop_name'],
            'page_type' => 'home',
            'draft_data' => $payload['draft_data'],
            'published_data' => $payload['published_data'],
            'draft_version' => ((int) $existing->draft_version) + 2,
            'published_version' => ((int) $existing->published_version) + 1,
            'published_at' => now(),
        ])->saveQuietly();
    }

    private function isUntouchedProvisioningHome(SitePage $page): bool
    {
        if ((int) $page->draft_version !== 1 || (int) $page->published_version !== 1) {
            return false;
        }

        if ($page->page_type !== 'home' || $page->title !== 'Trang chủ' || $page->published_title !== 'Trang chủ') {
            return false;
        }

        $draft = $page->draft_data;
        $published = $page->published_data;

        if (! is_array($draft) || ! is_array($published) || $draft != $published) {
            return false;
        }

        $block = $draft['content'][0] ?? null;

        if (! is_array($block) || ($block['type'] ?? null) !== 'HeroSection' || ! is_array($block['props'] ?? null)) {
            return false;
        }

        $props = $block['props'];

        return ($props['id'] ?? null) === 'hero-home-1'
            && ($props['title'] ?? null) === 'Phong cách của riêng bạn';
    }

    /**
     * @param  array<string, mixed>  $scenario
     * @return array{draft_data: array<string, mixed>, published_data: array<string, mixed>}
     */
    private function homePagePayload(string $profile, array $scenario, Media $media): array
    {
        $theme = $profile === 'bep-nha'
            ? ['primary' => '#b45309', 'accent' => '#f59e0b', 'background' => '#f7f8fa', 'surface' => '#ffffff', 'foreground' => '#0f172a']
            : ['primary' => '#0f766e', 'accent' => '#22c55e', 'background' => '#f7f8fa', 'surface' => '#ffffff', 'foreground' => '#0f172a'];

        $bannerSlide = [
            'preset' => $profile === 'bep-nha' ? 'seasonal' : 'new',
            'eyebrow' => 'Bộ sưu tập demo',
            'title' => $scenario['shop_name'],
            'description' => $scenario['tagline'].' Ưu đãi demo dành cho khách hàng mới.',
            'ctaLabel' => 'Khám phá',
            'ctaHref' => '/collections/all',
            'desktopImage' => ['mediaId' => $media->id, 'alt' => $scenario['shop_name'].' desktop'],
            'mobileImage' => ['mediaId' => $media->id, 'alt' => $scenario['shop_name'].' mobile'],
        ];

        $banners = [[
            'id' => 'demo-'.$profile.'-banner',
            'placement' => 'below-header',
            'categorySlug' => null,
            'delay' => null,
            'content' => $bannerSlide,
        ]];

        $publishedContent = [
            [
                'type' => 'HeroSection',
                'props' => [
                    'id' => 'hero-'.$profile,
                    'eyebrow' => 'Bộ sưu tập demo',
                    'title' => $scenario['shop_name'],
                    'description' => $scenario['tagline'],
                    'buttonLabel' => 'Xem sản phẩm',
                    'buttonHref' => '/collections/all',
                    'image' => ['mediaId' => $media->id],
                ],
            ],
            [
                'type' => 'ProductGrid',
                'props' => ['id' => 'products-'.$profile, 'title' => 'Sản phẩm nổi bật', 'source' => 'latest', 'limit' => 8],
            ],
            [
                'type' => 'CategoryGrid',
                'props' => ['id' => 'categories-'.$profile, 'title' => 'Danh mục sản phẩm', 'limit' => 6],
            ],
            [
                'type' => 'BenefitsSection',
                'props' => [
                    'id' => 'benefits-'.$profile,
                    'items' => [
                        ['icon' => 'truck', 'title' => 'Giao hàng toàn quốc', 'description' => 'Đơn demo có sẵn trạng thái giao hàng'],
                        ['icon' => 'shield', 'title' => 'Thanh toán linh hoạt', 'description' => 'COD và SePay sandbox mô phỏng'],
                        ['icon' => 'refresh', 'title' => 'Đổi trả minh bạch', 'description' => 'Có quy trình trả hàng và nhập kho'],
                        ['icon' => 'headphones', 'title' => 'Hỗ trợ cửa hàng', 'description' => 'Dữ liệu mẫu phục vụ trình diễn'],
                    ],
                ],
            ],
        ];

        $draftContent = array_merge($publishedContent, [[
            'type' => 'CampaignBanner',
            'props' => [
                'id' => 'campaign-'.$profile,
                'layout' => 'hero',
                'slides' => [[
                    'preset' => 'seasonal',
                    'eyebrow' => 'Bản nháp',
                    'title' => 'Chiến dịch nháp chưa xuất bản',
                    'description' => 'Block này chỉ có trong bản nháp để minh hoạ tách draft/published.',
                    'ctaLabel' => 'Xem ngay',
                    'ctaHref' => '/collections/all',
                    'desktopImage' => ['mediaId' => $media->id, 'alt' => $scenario['shop_name'].' desktop'],
                    'mobileImage' => ['mediaId' => $media->id, 'alt' => $scenario['shop_name'].' mobile'],
                ]],
            ],
        ]]);

        return [
            'draft_data' => [
                'content' => $draftContent,
                'root' => ['props' => ['title' => $scenario['shop_name'], 'theme' => $theme, 'storefrontBanners' => $banners]],
            ],
            'published_data' => [
                'content' => $publishedContent,
                'root' => ['props' => ['title' => $scenario['shop_name'], 'theme' => $theme, 'storefrontBanners' => $banners]],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $scenario
     * @return array<string, mixed>
     */
    private function report(string $profile, array $scenario): array
    {
        $code = $this->profileCode($profile);
        $orderIds = Order::query()->where('order_number', 'like', 'DEMO-'.$code.'-%')->pluck('id');
        $orders = Order::query()->whereIn('id', $orderIds);
        $home = SitePage::query()->where('slug', 'home')->first();
        $homeBanners = is_array($home?->published_data)
            ? ($home->published_data['root']['props']['storefrontBanners'] ?? [])
            : [];

        return [
            'profile' => $profile,
            'shop_name' => $scenario['shop_name'],
            'catalog_products' => Product::query()->where('slug', 'like', 'demo-'.$profile.'-%')->count(),
            'catalog_variants' => ProductVariant::query()
                ->whereHas('product', fn ($query) => $query->where('slug', 'like', 'demo-'.$profile.'-%'))
                ->count(),
            'customers' => Customer::query()->whereNotNull('customer_account_id')->count(),
            'product_images' => ProductImage::query()->count(),
            'media_library_items' => Media::query()->where('path', 'demo-media/'.$profile.'.png')->count(),
            'home_page' => $home === null ? null : [
                'title' => $home->title,
                'draft_version' => (int) $home->draft_version,
                'published_version' => (int) $home->published_version,
                'storefront_banners' => is_array($homeBanners) ? count($homeBanners) : 0,
            ],
            'locations' => Location::query()->where('code', 'like', 'demo-'.$profile.'-%')->count(),
            'inventory_levels' => InventoryLevel::query()->count(),
            'orders' => $orders->count(),
            'guest_orders' => (clone $orders)->whereNull('customer_id')->count(),
            'cod_orders' => (clone $orders)->where('payment_method', 'cod')->count(),
            'cod_remitted' => (clone $orders)->whereNotNull('cod_remitted_at')->count(),
            'cod_pending_remittance' => (clone $orders)->whereNotNull('cod_collected_at')->whereNull('cod_remitted_at')->count(),
            'bank_sandbox_payments' => BankHubPayment::query()->whereIn('order_id', $orderIds)->count(),
            'discounts' => Discount::query()->whereIn('code', array_column($scenario['promos'], 'code'))->count(),
            'discount_redemptions' => DiscountRedemption::query()->whereIn('order_id', $orderIds)->count(),
            'fulfillments' => Fulfillment::query()->whereIn('order_id', $orderIds)->count(),
            'invoices' => Invoice::query()->whereIn('order_id', $orderIds)->count(),
            'returns' => OrderReturn::query()->whereIn('order_id', $orderIds)->count(),
            'reviews' => Review::query()->count(),
            'carts' => Cart::query()->where('session_id', 'like', 'demo-'.$profile.'-%')->count(),
            'quotes' => CheckoutQuote::query()->where('token_hash', hash('sha256', $this->demoQuoteToken($profile)))->count(),
            'payment_reconciliations' => PaymentReconciliation::query()
                ->where('transaction_id', 'DEMO-UNMATCHED-'.$code)
                ->count(),
            'demo_guest_cart_session' => 'demo-'.$profile.'-guest-cart',
            'demo_quote_token' => $this->demoQuoteToken($profile),
            'unsupported_runtime_scenarios' => [
                'live_sepay_ipn: sandbox evidence is persisted locally with is_sandbox=true; no provider call, real account or IPN is used.',
                'checkout_submissions: no Idempotency-Key history is seeded; orders are historical rows.',
                'customer_email_notifications: no mail is queued; only stored order evidence exists.',
                'courier_tracking: fulfillment tracking numbers are demo values, not real carrier references.',
                'payment_refund: returns keep the existing evidence and do not create a refund event because the app has no refund flow.',
                'per_product_media: only the representative catalog product and Puck home content use the local public/demo-media/'.$profile.'.png library item; other products have no photo.',
            ],
        ];
    }

    private function profileCode(string $profile): string
    {
        return strtoupper(str_replace('-', '', $profile));
    }

    private function demoQuoteToken(string $profile): string
    {
        return hash('sha256', 'demo-quote:'.$profile);
    }

    private function demoUuid(string $seed): string
    {
        $hash = hash('sha256', $seed);

        return substr($hash, 0, 8).'-'.substr($hash, 8, 4).'-'.substr($hash, 12, 4).'-'.substr($hash, 16, 4).'-'.substr($hash, 20, 12);
    }
}
