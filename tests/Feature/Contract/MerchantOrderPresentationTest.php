<?php

namespace Tests\Feature\Contract;

use App\Models\Media;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\UserTenant;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesOrderFixtures;
use Tests\TenantApiTestCase;

class MerchantOrderPresentationTest extends TenantApiTestCase
{
    use CreatesOrderFixtures;

    public function test_merchant_detail_displays_variant_image_then_product_fallback_without_lazy_queries(): void
    {
        [, , $domain] = $this->actingAsTenantRole();
        $order = $this->makeOrder('ORD-IMG-1');
        $variant = $this->makeCheckoutVariant();
        $variantImage = $this->image($variant, 'variant.png', true);
        $this->image($variant, 'generic.png', false, true);
        $this->line($order, $variant);
        $this->getJson($this->adminUrl("admin/orders/{$order->id}"))->assertOk()
            ->assertJsonPath('data.items.0.image_url', 'https://cdn.example.test/variant.png')
            ->assertJsonPath('data.items.0.product_name', 'Historical name');

        // The variant's image was removed, so use the current product thumbnail.
        $variantImage->delete();
        $this->getJson($this->adminUrl("admin/orders/{$order->id}"))->assertOk()
            ->assertJsonPath('data.items.0.image_url', 'https://cdn.example.test/generic.png');

        for ($i = 0; $i < 5; $i++) {
            $next = $this->makeCheckoutVariant();
            $this->image($next, "image-{$i}.png", false);
            $this->line($order, $next);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->getJson($this->adminUrl("admin/orders/{$order->id}"))->assertOk();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $response->assertJsonCount(6, 'data.items');
        $this->assertSame('https://cdn.example.test/image-4.png', $response->json('data.items.5.image_url'));
        foreach (['product_variants', 'products', 'product_images', 'media'] as $table) {
            $count = collect($queries)->filter(fn (array $entry): bool => str_contains(strtolower($entry['query']), 'from "'.$table.'"'))->count();
            $this->assertSame(1, $count, "Expected batched {$table} query");
        }

        $this->getJson($this->tenantUrl($domain, 'orders/'.$order->order_number))->assertOk()
            ->assertJsonMissingPath('data.items.0.image_url')
            ->assertJsonMissingPath('data.refund_links');
        $this->getJson($this->adminUrl('admin/orders'))->assertOk()
            ->assertJsonMissingPath('data.0.items.0.image_url');
    }

    public function test_missing_deleted_legacy_and_nonimage_resources_return_null_not_guessed(): void
    {
        $this->actingAsTenantRole();
        $order = $this->makeOrder('ORD-IMG-2');
        $variant = $this->makeCheckoutVariant();
        $deleted = $this->makeCheckoutVariant();
        $this->line($order, $variant);
        $this->line($order, $deleted);
        $this->line($order, null);
        $this->image($deleted, 'deleted.png', true);
        $deleted->delete();

        $invalid = $this->image($variant, 'unsafe.png', true);
        $invalid->media()->update(['url' => 'javascript:alert(1)']);
        $generic = $this->image($variant, 'not-image.png', false, true);
        $generic->media()->update(['mime_type' => 'application/pdf']);

        $this->getJson($this->adminUrl("admin/orders/{$order->id}"))->assertOk()
            ->assertJsonPath('data.items.0.image_url', null)
            ->assertJsonPath('data.items.1.image_url', null)
            ->assertJsonPath('data.items.1.variant_id', null)
            ->assertJsonPath('data.items.2.image_url', null);

        // A closed order remains intact; the thumbnail is informational only.
        $this->assertDatabaseCount('order_items', 3);
        $this->assertDatabaseHas('order_items', ['order_id' => $order->id, 'product_name' => 'Historical name']);
    }

    public function test_merchant_list_previews_first_snapshot_and_counts_other_lines_not_units_in_one_batch(): void
    {
        [, , $domain] = $this->actingAsTenantRole();
        $order = $this->makeOrder('ORD-PREVIEW-1');
        $first = $this->makeCheckoutVariant();
        $later = $this->makeCheckoutVariant();
        $other = $this->makeOrder('ORD-PREVIEW-2');
        $otherVariant = $this->makeCheckoutVariant();
        $legacy = $this->makeOrder('ORD-PREVIEW-3');
        $empty = $this->makeOrder('ORD-PREVIEW-4');
        $this->image($first, 'first.png', true);
        $this->image($later, 'later.png', true);
        $this->image($otherVariant, 'other.png', false);
        $this->line($order, $first);
        $order->items()->firstOrFail()->update(['product_name' => 'Snapshot first', 'variant_title' => 'Red / L', 'options_snapshot' => ['Color' => 'Red'], 'quantity' => 15]);
        $this->line($order, $later);
        $this->line($other, $otherVariant);
        $this->line($legacy, null);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->getJson($this->adminUrl('admin/orders'))->assertOk();
        $queries = collect(DB::getQueryLog());
        DB::disableQueryLog();

        $rows = collect($response->json('data'))->keyBy('id');
        $this->assertSame(['product_name' => 'Snapshot first', 'variant_title' => 'Red / L', 'options_snapshot' => ['Color' => 'Red'], 'image_url' => 'https://cdn.example.test/first.png'], $rows[$order->id]['item_preview']);
        $this->assertSame(1, $rows[$order->id]['other_items_count']);
        $this->assertCount(2, $rows[$order->id]['items']);
        $this->assertSame('https://cdn.example.test/other.png', $rows[$other->id]['item_preview']['image_url']);
        $this->assertSame(0, $rows[$other->id]['other_items_count']);
        $this->assertNull($rows[$legacy->id]['item_preview']['image_url']);
        $this->assertNull($rows[$empty->id]['item_preview']);
        $this->assertSame(0, $rows[$empty->id]['other_items_count']);
        foreach (['order_items', 'product_variants', 'products', 'product_images', 'media'] as $table) {
            $this->assertSame(1, $queries->filter(fn (array $entry): bool => str_contains(strtolower($entry['query']), 'from "'.$table.'"'))->count(), "Expected one batched {$table} query");
        }
        $variantQuery = $queries->first(fn (array $entry): bool => str_contains(strtolower($entry['query']), 'from "product_variants"'));
        $this->assertStringContainsString('in ('.$first->id.', '.$otherVariant->id.')', $variantQuery['query']);
        $this->getJson($this->tenantUrl($domain, 'orders/'.$order->order_number))->assertOk()
            ->assertJsonMissingPath('data.item_preview')->assertJsonMissingPath('data.other_items_count');
    }

    public function test_refund_links_are_compact_batched_and_permission_scoped(): void
    {
        [$tenant, $owner, $domain] = $this->actingAsTenantRole();
        $order = $this->makeOrder('ORD-REF-1');
        $other = $this->makeOrder('ORD-REF-2');
        $first = $this->refund($order, $owner, 'pending');
        $second = $this->refund($order, $owner, 'confirmed');
        $otherRefund = $this->refund($other, $owner, 'approved');
        $empty = $this->makeOrder('ORD-REF-3');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->getJson($this->adminUrl('admin/orders'))->assertOk();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $rows = collect($response->json('data'))->keyBy('id');
        $this->assertSame([
            ['id' => $second->id, 'status' => 'confirmed'],
            ['id' => $first->id, 'status' => 'pending'],
        ], $rows[$order->id]['refund_links']);
        $this->assertSame([['id' => $otherRefund->id, 'status' => 'approved']], $rows[$other->id]['refund_links']);
        $this->assertSame([], $rows[$empty->id]['refund_links']);
        $this->assertArrayNotHasKey('refunds', $rows[$order->id]);
        $this->assertStringNotContainsString('PRIVATE-REFUND-REASON', $response->getContent());
        $this->assertSame(1, collect($queries)->filter(fn (array $entry): bool => str_contains(strtolower($entry['query']), 'from "order_refunds"'))->count());

        $this->getJson($this->tenantUrl($domain, 'orders/'.$order->order_number))->assertOk()->assertJsonMissingPath('data.refund_links');

        $staff = User::factory()->create();
        UserTenant::create(['user_id' => $staff->id, 'tenant_id' => $tenant->id, 'role' => 'staff', 'permissions' => ['products.view']]);
        Sanctum::actingAs($staff);
        $this->getJson($this->adminUrl('admin/orders'))->assertForbidden();
        $staff->tenants()->updateExistingPivot($tenant->id, ['permissions' => json_encode(['orders.view'])]);
        // Explicitly persisted role permission; authorized reader may follow the link.
        UserTenant::where('user_id', $staff->id)->where('tenant_id', $tenant->id)->update(['permissions' => ['orders.view']]);
        $this->getJson($this->adminUrl('admin/orders'))->assertOk();
    }

    private function line(Order $order, ?ProductVariant $variant): void
    {
        $order->items()->create(['variant_id' => $variant?->id, 'sku' => $variant?->sku ?? 'LEGACY', 'product_name' => 'Historical name', 'price' => 100000, 'quantity' => 1, 'total' => 100000]);
    }

    private function image(ProductVariant $variant, string $name, bool $specific, bool $thumbnail = false): ProductImage
    {
        $media = Media::create(['disk' => 'public', 'path' => $name, 'url' => 'https://cdn.example.test/'.$name, 'mime_type' => 'image/png', 'size_bytes' => 100]);

        return ProductImage::create(['product_id' => $variant->product_id, 'variant_id' => $specific ? $variant->id : null, 'media_id' => $media->id, 'is_thumbnail' => $thumbnail, 'sort_order' => 0]);
    }

    private function refund(Order $order, User $owner, string $status): OrderRefund
    {
        return OrderRefund::create(['order_id' => $order->id, 'amount_dong' => 1000, 'reason' => 'PRIVATE-REFUND-REASON', 'status' => $status, 'is_sandbox' => true, 'requested_by' => $owner->id]);
    }
}
