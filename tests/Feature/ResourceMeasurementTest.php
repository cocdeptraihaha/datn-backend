<?php

namespace Tests\Feature;

use App\Models\Media;
use App\Models\Product;
use App\Models\SitePage;
use App\Services\Platform\QuotaService;
use Database\Factories\TenantFactory;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Stancl\Tenancy\Events\InitializingTenancy;
use Tests\TenantApiTestCase;

class ResourceMeasurementTest extends TenantApiTestCase
{
    private const MB = 1048576;

    public function test_monitoring_report_measures_resources_in_one_tenant_context(): void
    {
        [$tenant] = $this->actingAsTenantRole('owner');
        $tenant->refresh();

        Product::create(['name' => 'First product', 'slug' => 'first-product']);
        Product::create(['name' => 'Second product', 'slug' => 'second-product']);
        $this->storedMedia(self::MB + 123);
        SitePage::create([
            'slug' => 'home',
            'title' => 'Home',
            'page_type' => 'home',
            'draft_data' => [],
        ]);

        $activations = [];
        $this->listenForTenantActivations($activations);

        $quota = app(QuotaService::class);
        $report = $quota->report($tenant);

        $this->assertSame([(string) $tenant->id], $activations);
        $this->assertFalse(tenancy()->initialized);
        $this->assertNull(tenant());
        $this->assertSame(2, $report['usage']['products']);
        $this->assertSame(0, $report['usage']['staff']);
        $this->assertSame(2, $report['usage']['storage_mb']);
        $this->assertSame(0, $report['usage']['domains']);
        $this->assertSame(1, $report['usage']['database_mb']);
        $this->assertSame(self::MB + 123, $report['storage_bytes']);
        $this->assertSame([
            'products' => 'actual',
            'staff' => 'actual',
            'storage_mb' => 'actual',
            'domains' => 'actual',
            'database_mb' => 'estimate',
        ], $report['sources']);
        $this->assertTrue($report['database_mb_is_estimate']);

        $activations = [];
        $usage = $quota->usage($tenant);

        $this->assertSame([(string) $tenant->id], $activations);
        $this->assertSame($report['usage'], $usage);
        $this->assertFalse(tenancy()->initialized);
    }

    public function test_products_measurement_failure_does_not_block_other_report_measurements(): void
    {
        [$tenant] = $this->actingAsTenantRole('owner');
        $tenant->refresh();
        $this->storedMedia(self::MB);
        SitePage::create([
            'slug' => 'home',
            'title' => 'Home',
            'page_type' => 'home',
            'draft_data' => [],
        ]);

        Schema::shouldReceive('hasTable')->andReturnUsing(function (string $table): bool {
            if ($table === 'products') {
                throw new RuntimeException('products schema unavailable');
            }

            return in_array($table, ['media', 'site_pages'], true);
        });
        Schema::shouldReceive('hasColumn')->with('media', 'size_bytes')->andReturn(true);

        $activations = [];
        $this->listenForTenantActivations($activations);

        $report = app(QuotaService::class)->report($tenant);

        $this->assertSame([(string) $tenant->id], $activations);
        $this->assertFalse(tenancy()->initialized);
        $this->assertNull($report['usage']['products']);
        $this->assertSame('unavailable', $report['sources']['products']);
        $this->assertSame(1, $report['usage']['storage_mb']);
        $this->assertSame('actual', $report['sources']['storage_mb']);
        $this->assertSame(1, $report['usage']['database_mb']);
        $this->assertSame('estimate', $report['sources']['database_mb']);
    }

    public function test_database_measurement_failure_does_not_block_product_or_media_measurements(): void
    {
        [$tenant] = $this->actingAsTenantRole('owner');
        $tenant->refresh();
        Product::create(['name' => 'First product', 'slug' => 'first-product']);
        $this->storedMedia(self::MB);

        Schema::shouldReceive('hasTable')->andReturnUsing(function (string $table): bool {
            if ($table === 'site_pages') {
                throw new RuntimeException('database schema unavailable');
            }

            return in_array($table, ['products', 'media'], true);
        });
        Schema::shouldReceive('hasColumn')->with('media', 'size_bytes')->andReturn(true);

        $activations = [];
        $this->listenForTenantActivations($activations);

        $report = app(QuotaService::class)->report($tenant);

        $this->assertSame([(string) $tenant->id], $activations);
        $this->assertFalse(tenancy()->initialized);
        $this->assertSame(1, $report['usage']['products']);
        $this->assertSame('actual', $report['sources']['products']);
        $this->assertSame(1, $report['usage']['storage_mb']);
        $this->assertSame('actual', $report['sources']['storage_mb']);
        $this->assertNull($report['usage']['database_mb']);
        $this->assertSame('unavailable', $report['sources']['database_mb']);
        $this->assertFalse($report['database_mb_is_estimate']);
    }

    public function test_missing_schemas_preserve_unavailable_report_values(): void
    {
        [$tenant] = $this->actingAsTenantRole('owner');
        $tenant->refresh();

        Schema::shouldReceive('hasTable')->andReturn(false);

        $activations = [];
        $this->listenForTenantActivations($activations);

        $report = app(QuotaService::class)->report($tenant);

        $this->assertSame([(string) $tenant->id], $activations);
        $this->assertFalse(tenancy()->initialized);
        $this->assertNull($report['usage']['products']);
        $this->assertNull($report['usage']['storage_mb']);
        $this->assertNull($report['usage']['database_mb']);
        $this->assertNull($report['storage_bytes']);
        $this->assertSame('unavailable', $report['sources']['products']);
        $this->assertSame('unavailable', $report['sources']['storage_mb']);
        $this->assertSame('unavailable', $report['sources']['database_mb']);
        $this->assertFalse($report['database_mb_is_estimate']);
        $this->assertSame(0, $report['usage']['staff']);
        $this->assertSame(0, $report['usage']['domains']);
    }

    public function test_monitoring_report_restores_previous_tenant_context(): void
    {
        [$tenant] = $this->actingAsTenantRole('owner');
        $tenant->refresh();
        $other = Event::fakeFor(fn () => TenantFactory::new()->create(['status' => 'active']));

        tenancy()->initialize($other);

        $activations = [];
        $this->listenForTenantActivations($activations);

        try {
            $report = app(QuotaService::class)->report($tenant);

            $this->assertSame([(string) $tenant->id, (string) $other->id], $activations);
            $this->assertTrue(tenancy()->initialized);
            $this->assertSame((string) $other->id, (string) tenant('id'));
            $this->assertSame(0, $report['usage']['products']);
            $this->assertSame(0, $report['usage']['database_mb']);
        } finally {
            tenancy()->end();
        }
    }

    /**
     * @param  array<int, string>  $activations
     */
    private function listenForTenantActivations(array &$activations): void
    {
        Event::listen(InitializingTenancy::class, function (InitializingTenancy $event) use (&$activations): void {
            $activations[] = (string) $event->tenancy->tenant->getTenantKey();
        });
    }

    private function storedMedia(int $bytes): void
    {
        Media::create([
            'disk' => 'public',
            'path' => 'existing.png',
            'url' => '/storage/existing.png',
            'mime_type' => 'image/png',
            'size_bytes' => $bytes,
        ]);
    }
}
