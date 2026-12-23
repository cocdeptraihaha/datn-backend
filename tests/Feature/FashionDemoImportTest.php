<?php

namespace Tests\Feature;

use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\Media;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\SitePage;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use App\Models\VariantAttributeValue;
use App\Services\Fashion\FashionR2Uploader;
use Aws\Result;
use GuzzleHttp\Promise\Create;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class FashionDemoImportTest extends TestCase
{
    private string $root;

    private string $assetDir;

    private string $catalogPath;

    private string $platformDir;

    private string $publicDir;

    private string $password;

    private array $originals;

    private array $baseCatalog;

    private object $pages;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/datn-fashion-'.Str::lower(Str::random(10));
        $this->assetDir = $this->root.'/fashion-demo';
        $this->catalogPath = $this->assetDir.'/catalog.json';
        $this->platformDir = $this->root.'/platform';
        $this->publicDir = $this->root.'/public/fashion-demo-media';
        $this->password = 'Fashion-'.Str::random(24);

        $this->originals = [
            'default' => config('database.default'),
            'central' => config('tenancy.database.central_connection'),
            'template' => config('tenancy.database.template_tenant_connection'),
            'prefix' => config('tenancy.database.prefix'),
            'suffix' => config('tenancy.database.suffix'),
            'public_media_root' => config('fashion.public_media_root'),
            'fashion_central' => config('database.connections.fashion_central'),
            'fashion_tenant_template' => config('database.connections.fashion_tenant_template'),
            'r2' => config('filesystems.disks.r2'),
        ];

        config(['fashion.public_media_root' => $this->publicDir]);
        $this->baseCatalog = $this->writeFixture();

        $this->pages = new class
        {
            public array $calls = [];

            public function build(string $shopSlug, array $bannerUrls): void
            {
                $this->calls[] = [
                    'tenant' => tenant('id'),
                    'shop' => $shopSlug,
                    'urls' => $bannerUrls,
                ];
            }
        };

        $this->app->instance('App\\Services\\Fashion\\FashionPages', $this->pages);
    }

    protected function tearDown(): void
    {
        if (tenancy()->initialized) {
            tenancy()->end();
        }

        foreach (['tenant', 'fashion_central', 'fashion_tenant_template'] as $connection) {
            DB::purge($connection);
        }

        config([
            'database.default' => $this->originals['default'],
            'tenancy.database.central_connection' => $this->originals['central'],
            'tenancy.database.template_tenant_connection' => $this->originals['template'],
            'tenancy.database.prefix' => $this->originals['prefix'],
            'tenancy.database.suffix' => $this->originals['suffix'],
            'fashion.public_media_root' => $this->originals['public_media_root'],
            'database.connections.fashion_central' => $this->originals['fashion_central'],
            'database.connections.fashion_tenant_template' => $this->originals['fashion_tenant_template'],
            'filesystems.disks.r2' => $this->originals['r2'],
        ]);

        DB::setDefaultConnection($this->originals['default']);

        if (is_dir($this->root)) {
            File::deleteDirectory($this->root);
        }

        parent::tearDown();
    }

    public function test_dry_run_validates_catalog_and_files_without_writing(): void
    {
        $exit = $this->runImport(['--dry-run' => true, '--no-interaction' => true], withPassword: false);
        $output = Artisan::output();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Dry run: no files, databases or media were written.', $output);
        $this->assertStringContainsString('Products: 75; Variants: 150', $output);
        $this->assertStringContainsString('Shop [nep-studio]', $output);
        $this->assertDirectoryDoesNotExist($this->platformDir);
        $this->assertDirectoryDoesNotExist($this->publicDir);
        $this->assertSame([], $this->pages->calls);
    }

    public function test_it_provisions_isolated_shops_imports_catalog_and_builds_pages(): void
    {
        $exit = $this->runImport();
        $output = Artisan::output();
        $this->assertSame(0, $exit, $output);

        $this->assertFileExists($this->platformDir.'/central.sqlite');
        $this->assertFileExists($this->platformDir.'/tenant-nep-studio.sqlite');
        $this->assertFileExists($this->platformDir.'/tenant-nhip-daily.sqlite');
        $this->assertFileExists($this->platformDir.'/.datn-fashion-platform.json');

        $this->assertSame(2, Tenant::query()->whereIn('id', ['nep-studio', 'nhip-daily'])->count());
        $this->assertSame('NẾP Studio', Tenant::query()->findOrFail('nep-studio')->store_name);
        $this->assertEqualsCanonicalizing(
            ['nep-studio.localhost', 'nhip-daily.localhost'],
            DB::table('domains')->whereIn('tenant_id', ['nep-studio', 'nhip-daily'])->pluck('domain')->all(),
        );

        $owner = User::query()->where('email', 'owner.nep-studio@fashion.example.invalid')->firstOrFail();
        $this->assertTrue(password_verify($this->password, $owner->password));
        $this->assertSame('owner', UserTenant::query()->where('user_id', $owner->id)->where('tenant_id', 'nep-studio')->value('role'));
        $multi = User::query()->where('email', 'multi.shop@fashion.example.invalid')->firstOrFail();
        $this->assertSame(
            ['nep-studio' => 'owner', 'nhip-daily' => 'admin'],
            UserTenant::query()->where('user_id', $multi->id)->orderBy('tenant_id')->pluck('role', 'tenant_id')->all(),
        );
        $this->assertSame(2, Subscription::query()->whereIn('tenant_id', ['nep-studio', 'nhip-daily'])->count());

        $expectedBannerSuffixes = [];

        foreach (['nep-studio', 'nhip-daily'] as $shop) {
            $prefix = $shop === 'nep-studio' ? 'nep' : 'nhip';

            for ($n = 1; $n <= 6; $n++) {
                $hash = hash_file('sha256', $this->assetDir.'/banners/'.$prefix.'-'.$n.'.webp');
                $expectedBannerSuffixes[$shop][] = '/fashion-demo-media/'.$shop.'/'.$hash.'.webp';
            }

            tenancy()->initialize(Tenant::query()->findOrFail($shop));

            try {
                $this->assertSame(20, Category::query()->count());
                $this->assertSame(5, Category::query()->whereNull('parent_id')->count());
                $this->assertSame(15, Category::query()->whereNotNull('parent_id')->count());
                $this->assertSame(75, Product::query()->where('slug', 'like', 'san-pham-%')->count());
                $this->assertSame(150, ProductVariant::query()->count());
                $this->assertSame(75, ProductImage::query()->whereNull('variant_id')->where('is_thumbnail', true)->count());
                $this->assertSame(150, ProductImage::query()->whereNotNull('variant_id')->count());
                $this->assertSame(3, ProductImage::query()->whereNull('variant_id')->where('is_thumbnail', false)->count());
                $this->assertSame(300, VariantAttributeValue::query()->count());
                $this->assertSame(15, Media::query()->count());
                $this->assertSame(15, Media::query()->where('disk', 'public')->count());

                foreach (Category::query()->whereNotNull('parent_id')->get() as $child) {
                    $this->assertSame(5, Product::query()->where('category_id', $child->id)->count());
                }

                $colors = AttributeValue::query()
                    ->whereHas('attribute', fn ($query) => $query->where('code', 'color'))
                    ->get();
                $this->assertSame(75, $colors->count());
                $colorZero = $colors->firstWhere('value', 'san-pham-000-den');
                $colorOne = $colors->firstWhere('value', 'san-pham-001-trang');
                $colorFallback = $colors->firstWhere('value', 'Đen');
                $this->assertSame('Đen', $colorZero->label);
                $this->assertSame('#111111', $colorZero->color_code);
                $this->assertSame('Trắng', $colorOne->label);
                $this->assertSame('#FAFAFA', $colorOne->color_code);
                $this->assertSame('Đen', $colorFallback->label);
                $this->assertSame('#111111', $colorFallback->color_code);

                $product = Product::query()
                    ->where('slug', 'san-pham-000')
                    ->with(['variants.attributeValues.attribute'])
                    ->firstOrFail();
                $this->assertSame('Sản phẩm thời trang 0', $product->name);
                $this->assertSame('199000.00', $product->base_price);
                $this->assertSame('Cotton 0%', $product->specs['material'] ?? null);

                $medium = $product->variants->firstWhere('sku', 'FASH-000-M');
                $large = $product->variants->firstWhere('sku', 'FASH-000-L');
                $this->assertSame(['color' => 'Đen', 'size' => 'M'], $medium->options_summary);
                $this->assertSame('249000.00', $medium->compare_at_price);
                $this->assertNull($large->compare_at_price);
                $this->assertEqualsCanonicalizing(
                    ['color', 'size'],
                    $medium->attributeValues->map(fn (AttributeValue $value) => $value->attribute->code)->all(),
                );
                $mediumColor = $medium->attributeValues->first(fn (AttributeValue $value) => $value->attribute->code === 'color');
                $mediumSize = $medium->attributeValues->first(fn (AttributeValue $value) => $value->attribute->code === 'size');
                $this->assertSame('san-pham-000-den', $mediumColor->value);
                $this->assertSame('Đen', $mediumColor->label);
                $this->assertSame('#111111', $mediumColor->color_code);
                $this->assertSame('M', $mediumSize->value);

                $mediumImage = ProductImage::query()->with('media')->where('variant_id', $medium->id)->firstOrFail();
                $largeImage = ProductImage::query()->where('variant_id', $large->id)->firstOrFail();
                $thumbnail = ProductImage::query()->where('product_id', $product->id)->whereNull('variant_id')->where('is_thumbnail', true)->firstOrFail();
                $this->assertSame($mediumImage->media_id, $largeImage->media_id);
                $this->assertSame($mediumImage->media_id, $thumbnail->media_id);
                $this->assertFileExists($this->publicDir.'/'.$shop.'/'.basename($mediumImage->media->path));
                $this->assertStringContainsString('/fashion-demo-media/'.$shop.'/', $mediumImage->media->url);

                $galleryRows = ProductImage::query()
                    ->where('product_id', $product->id)
                    ->whereNull('variant_id')
                    ->where('is_thumbnail', false)
                    ->orderBy('sort_order')
                    ->get();
                $this->assertCount(2, $galleryRows);
                $otherProduct = Product::query()->where('slug', 'san-pham-001')->firstOrFail();
                $otherGallery = ProductImage::query()
                    ->where('product_id', $otherProduct->id)
                    ->whereNull('variant_id')
                    ->where('is_thumbnail', false)
                    ->firstOrFail();
                $this->assertSame($galleryRows->first()->media_id, $otherGallery->media_id);
            } finally {
                tenancy()->end();
            }
        }

        $this->assertCount(2, $this->pages->calls);
        $calls = collect($this->pages->calls)->keyBy('shop');

        foreach (['nep-studio', 'nhip-daily'] as $shop) {
            $this->assertSame($shop, $calls[$shop]['tenant']);
            $this->assertCount(6, $calls[$shop]['urls']);

            foreach ($calls[$shop]['urls'] as $index => $url) {
                $this->assertIsString($url);
                $this->assertStringEndsWith($expectedBannerSuffixes[$shop][$index], $url);
            }
        }
    }

    public function test_rerun_is_idempotent_and_preserves_manual_edits(): void
    {
        $this->assertSame(0, $this->runImport(), Artisan::output());
        $this->assertCount(2, $this->pages->calls);

        $central = [
            'tenants' => Tenant::query()->count(),
            'domains' => DB::table('domains')->count(),
            'users' => User::query()->count(),
            'memberships' => UserTenant::query()->count(),
            'subscriptions' => Subscription::query()->count(),
        ];

        tenancy()->initialize(Tenant::query()->findOrFail('nep-studio'));

        try {
            $product = Product::query()->where('slug', 'san-pham-000')->firstOrFail();
            $product->update(['name' => 'Tên sửa tay']);
            $product->variants()->where('sku', 'FASH-000-M')->update(['price' => 123000]);
            $media = Media::query()->orderBy('id')->firstOrFail();
            $media->update(['alt_text' => 'Ảnh sửa tay']);
            Category::query()->where('slug', 'parent-0')->update(['name' => 'Nhóm sửa tay']);
            $mediaId = $media->id;
        } finally {
            tenancy()->end();
        }

        $this->assertSame(0, $this->runImport(), Artisan::output());
        $this->assertCount(4, $this->pages->calls);
        $this->assertSame($central, [
            'tenants' => Tenant::query()->count(),
            'domains' => DB::table('domains')->count(),
            'users' => User::query()->count(),
            'memberships' => UserTenant::query()->count(),
            'subscriptions' => Subscription::query()->count(),
        ]);

        tenancy()->initialize(Tenant::query()->findOrFail('nep-studio'));

        try {
            $this->assertSame(20, Category::query()->count());
            $this->assertSame(75, Product::query()->count());
            $this->assertSame(150, ProductVariant::query()->count());
            $this->assertSame(228, ProductImage::query()->count());
            $this->assertSame(300, VariantAttributeValue::query()->count());
            $this->assertSame(15, Media::query()->count());
            $this->assertSame('Tên sửa tay', Product::query()->where('slug', 'san-pham-000')->value('name'));
            $this->assertSame('123000.00', ProductVariant::query()->where('sku', 'FASH-000-M')->firstOrFail()->price);
            $this->assertSame('Nhóm sửa tay', Category::query()->where('slug', 'parent-0')->value('name'));
            $this->assertSame('Ảnh sửa tay', Media::query()->where('id', $mediaId)->value('alt_text'));
        } finally {
            tenancy()->end();
        }

        $this->assertCount(30, File::allFiles($this->publicDir));
        $this->assertCount(4, File::files($this->platformDir.'/import-reports'));
    }

    public function test_invalid_catalog_files_are_rejected_before_any_write(): void
    {
        $mutations = [
            'missing image' => function (array &$catalog): void {
                $catalog['products'][0]['variants'][0]['image'] = 'products/missing.webp';
            },
            'non-webp extension' => function (array &$catalog): void {
                File::put($this->assetDir.'/products/not-webp.png', 'png');
                $catalog['products'][0]['variants'][0]['image'] = 'products/not-webp.png';
            },
            'bad webp magic' => function (array &$catalog): void {
                File::put($this->assetDir.'/products/bad.webp', 'not a webp');
                $catalog['products'][0]['variants'][0]['image'] = 'products/bad.webp';
            },
            'path traversal' => function (array &$catalog): void {
                File::put($this->root.'/outside.webp', 'RIFF'.pack('V', 8).'WEBPdata');
                $catalog['products'][0]['variants'][0]['image'] = '../outside.webp';
            },
            'bad hex' => function (array &$catalog): void {
                $catalog['products'][0]['variants'][0]['hex'] = 'red';
            },
            'conflicting internal color' => function (array &$catalog): void {
                $catalog['products'][1]['variants'][0]['color'] = 'san-pham-000-den';
                $catalog['products'][1]['variants'][0]['hex'] = '#222222';
            },
            'missing gallery image' => function (array &$catalog): void {
                $catalog['products'][0]['gallery'][0] = 'products/missing-gallery.webp';
            },
            'bad compare price' => function (array &$catalog): void {
                $catalog['products'][0]['variants'][0]['compareAtPrice'] = '249000';
            },
            'wrong banner count' => function (array &$catalog): void {
                array_pop($catalog['banners']['nep-studio']);
            },
            'wrong product count' => function (array &$catalog): void {
                array_pop($catalog['products']);
            },
        ];

        foreach ($mutations as $label => $mutate) {
            $catalog = $this->baseCatalog;
            $mutate($catalog);
            $this->putCatalog($catalog);

            $exit = $this->runImport(['--no-interaction' => true], withPassword: false);
            $output = Artisan::output();

            $this->assertSame(1, $exit, "Expected failure for {$label}:\n{$output}");
            $this->assertStringContainsString('Fashion catalog validation failed', $output, $label);
            $this->assertDirectoryDoesNotExist($this->platformDir, $label);
            $this->assertDirectoryDoesNotExist($this->publicDir, $label);
        }
    }

    public function test_r2_option_uses_tenant_scoped_r2_disk_and_dedupes_media(): void
    {
        config(['filesystems.disks.r2.bucket' => 'datn-fashion-test']);
        Storage::fake('r2', ['url' => 'https://cdn.test']);
        $uploader = $this->fakeUploader();
        $this->app->instance(FashionR2Uploader::class, $uploader);

        $exit = $this->runImport(['--r2' => true]);
        $output = Artisan::output();
        $this->assertSame(0, $exit, $output);
        $this->assertDirectoryDoesNotExist($this->publicDir);
        $this->assertCount(30, $uploader->calls);

        foreach (['nep-studio', 'nhip-daily'] as $shop) {
            tenancy()->initialize(Tenant::query()->findOrFail($shop));

            try {
                $media = Media::query()->get();
                $this->assertSame(15, $media->count());
                $this->assertSame(15, Media::query()->where('disk', 'r2')->count());

                foreach ($media as $item) {
                    $this->assertStringStartsWith('tenants/'.$shop.'/media/fashion/', $item->path);
                    $this->assertStringEndsWith('.webp', $item->path);
                    $this->assertNotSame('', (string) $item->url);
                    Storage::disk('r2')->assertExists($item->path);
                }

                $this->assertSame(15, count(array_unique($media->pluck('path')->all())));
            } finally {
                tenancy()->end();
            }
        }

        $this->assertSame(0, $this->runImport(['--r2' => true]), Artisan::output());
        $this->assertCount(30, $uploader->calls);

        foreach (['nep-studio', 'nhip-daily'] as $shop) {
            tenancy()->initialize(Tenant::query()->findOrFail($shop));

            try {
                $this->assertSame(15, Media::query()->count());
            } finally {
                tenancy()->end();
            }
        }
    }

    public function test_r2_preupload_failure_leaves_no_catalog_writes(): void
    {
        config(['filesystems.disks.r2.bucket' => 'datn-fashion-test']);
        Storage::fake('r2', ['url' => 'https://cdn.test']);
        $this->app->instance(FashionR2Uploader::class, new class extends FashionR2Uploader
        {
            public function preupload(string $tenantId, array $files, int $concurrency = self::DEFAULT_CONCURRENCY): array
            {
                throw new \RuntimeException('simulated upload failure');
            }
        });

        $this->assertSame(1, $this->runImport(['--r2' => true]));
        $this->assertSame([], $this->pages->calls);

        tenancy()->initialize(Tenant::query()->findOrFail('nep-studio'));

        try {
            $this->assertSame(0, Category::query()->count());
            $this->assertSame(0, Product::query()->count());
            $this->assertSame(0, Media::query()->count());
        } finally {
            tenancy()->end();
        }
    }

    public function test_r2_uploader_is_bounded_without_acl_and_verifies_failures(): void
    {
        config(['filesystems.disks.r2.bucket' => 'datn-fashion-test']);
        $files = [];

        for ($i = 0; $i < 7; $i++) {
            $path = $this->root.'/uploader-'.$i.'.webp';
            File::put($path, 'uploader-payload-'.$i);
            $hash = hash('sha256', 'uploader-'.$i);
            $files[$hash] = ['path' => $path, 'hash' => $hash, 'size' => filesize($path)];
        }

        $client = new class
        {
            public array $calls = [];

            public ?int $failAt = null;

            public function putObjectAsync(array $args)
            {
                $index = count($this->calls);
                $this->calls[] = $args;

                if ($this->failAt === $index) {
                    return Create::rejectionFor(new \RuntimeException('simulated r2 failure'));
                }

                return Create::promiseFor(new Result(['ETag' => '"etag-'.$index.'"']));
            }
        };
        $uploader = new class extends FashionR2Uploader
        {
            public array $batches = [];

            protected function settlePromises(array $promises): array
            {
                $this->batches[] = count($promises);

                return parent::settlePromises($promises);
            }
        };
        $uploader->useClient($client);

        $result = $uploader->preupload('nep-studio', $files, 3);

        $this->assertSame(7, $result['uploaded']);
        $this->assertSame([3, 3, 1], $uploader->batches);
        $this->assertCount(7, $client->calls);

        foreach ($client->calls as $call) {
            $this->assertSame('datn-fashion-test', $call['Bucket']);
            $this->assertStringStartsWith('tenants/nep-studio/media/fashion/', $call['Key']);
            $this->assertStringEndsWith('.webp', $call['Key']);
            $this->assertSame('image/webp', $call['ContentType']);
            $this->assertArrayNotHasKey('ACL', $call);
        }

        $client->calls = [];
        $client->failAt = 4;
        $uploader->batches = [];

        try {
            $uploader->preupload('nep-studio', $files, 3);
            $this->fail('Expected uploader failure');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Fashion R2 preupload failed', $exception->getMessage());
            $this->assertStringContainsString('simulated r2 failure', $exception->getMessage());
        }

        $this->assertSame([3, 3], $uploader->batches);
        $this->assertCount(6, $client->calls);
    }

    public function test_real_fashion_pages_builds_published_pages_without_stub(): void
    {
        $this->app->forgetInstance('App\\Services\\Fashion\\FashionPages');

        $exit = $this->runImport();
        $output = Artisan::output();
        $this->assertSame(0, $exit, $output);
        $this->assertSame([], $this->pages->calls);

        foreach (['nep-studio', 'nhip-daily'] as $shop) {
            tenancy()->initialize(Tenant::query()->findOrFail($shop));

            try {
                $pages = SitePage::query()->get()->keyBy('slug');

                foreach (['home', 'collection-layout', 'product-layout', 'about', 'size-guide', 'shipping-policy', 'return-policy', 'privacy-policy'] as $slug) {
                    $this->assertTrue($pages->has($slug), "{$shop} is missing page [{$slug}]");
                    $this->assertNotNull($pages[$slug]->published_version, "{$shop} page [{$slug}] is not published");
                    $this->assertArrayHasKey('_fashionPages', $pages[$slug]->published_data['root']['props'] ?? [], $slug);
                }

                $this->assertGreaterThanOrEqual(
                    5,
                    $pages->keys()->filter(fn (string $slug) => str_starts_with($slug, 'product-layout-product-'))->count(),
                );
                $this->assertSame(15, Media::query()->count());
                $this->assertSame(
                    $shop === 'nep-studio' ? '#F7F1E6' : '#0B0F17',
                    $pages['home']->published_data['root']['props']['theme']['background'],
                );
            } finally {
                tenancy()->end();
            }
        }
    }

    public function test_it_refuses_production_non_sqlite_and_unmarked_directories(): void
    {
        $originalEnvironment = $this->app['env'];
        $this->app['env'] = 'production';
        $this->assertSame(1, $this->runImport());
        $this->assertDirectoryDoesNotExist($this->platformDir);
        $this->app['env'] = $originalEnvironment;

        $originalDefault = config('database.default');
        config(['database.default' => 'mysql']);
        $this->assertSame(1, $this->runImport());
        $this->assertDirectoryDoesNotExist($this->platformDir);
        config(['database.default' => $originalDefault]);

        $this->assertSame(1, $this->runImport(['--no-interaction' => true], password: 'short'));
        $this->assertDirectoryDoesNotExist($this->platformDir);

        File::ensureDirectoryExists($this->platformDir);
        File::put($this->platformDir.'/central.sqlite', 'foreign');

        $this->assertSame(1, $this->runImport());
        $this->assertSame('foreign', File::get($this->platformDir.'/central.sqlite'));
        $this->assertFileDoesNotExist($this->platformDir.'/.datn-fashion-platform.json');

        $originalSqlite = config('database.connections.sqlite');
        config(['database.connections.sqlite.database' => $this->platformDir.'/central.sqlite']);

        try {
            $this->assertSame(1, $this->runImport());
            $this->assertFileDoesNotExist($this->platformDir.'/.datn-fashion-platform.json');
        } finally {
            config(['database.connections.sqlite' => $originalSqlite]);
        }
    }

    private function runImport(array $options = [], bool $withPassword = true, ?string $password = null): int
    {
        $previousFashion = getenv('DATN_FASHION_PASSWORD');
        $previousDemo = getenv('DATN_DEMO_PASSWORD');

        if ($withPassword) {
            putenv('DATN_FASHION_PASSWORD='.($password ?? $this->password));
            putenv('DATN_DEMO_PASSWORD');
        } else {
            putenv('DATN_FASHION_PASSWORD');
            putenv('DATN_DEMO_PASSWORD');
        }

        try {
            return Artisan::call('fashion:import', array_merge([
                '--database-directory' => $this->platformDir,
                '--catalog' => $this->catalogPath,
            ], $options));
        } finally {
            $previousFashion === false
                ? putenv('DATN_FASHION_PASSWORD')
                : putenv('DATN_FASHION_PASSWORD='.$previousFashion);
            $previousDemo === false
                ? putenv('DATN_DEMO_PASSWORD')
                : putenv('DATN_DEMO_PASSWORD='.$previousDemo);
        }
    }

    private function fakeUploader(): FashionR2Uploader
    {
        return new class extends FashionR2Uploader
        {
            public array $calls = [];

            public function preupload(string $tenantId, array $files, int $concurrency = self::DEFAULT_CONCURRENCY): array
            {
                $keys = [];

                foreach ($files as $hash => $file) {
                    $key = self::objectKey($tenantId, (string) $hash);
                    Storage::disk('r2')->put($key, File::get($file['path']));
                    $this->calls[] = ['tenant' => $tenantId, 'key' => $key];
                    $keys[] = $key;
                }

                return ['uploaded' => count($keys), 'keys' => $keys];
            }
        };
    }

    private function writeFixture(): array
    {
        $writeImage = function (string $relative): void {
            $absolute = $this->assetDir.'/'.$relative;
            File::ensureDirectoryExists(dirname($absolute));
            $payload = hash('sha256', 'datn-fashion-'.$relative, true);
            File::put($absolute, 'RIFF'.pack('V', 4 + strlen($payload)).'WEBP'.$payload);
        };

        $categories = [];

        for ($parent = 0; $parent < 5; $parent++) {
            $parentSlug = 'parent-'.$parent;
            $image = 'categories/parent-'.$parent.'.webp';
            $writeImage($image);
            $categories[] = [
                'slug' => $parentSlug,
                'name' => 'Nhóm '.$parent,
                'parent' => null,
                'image' => $image,
            ];

            for ($child = 0; $child < 3; $child++) {
                $categories[] = [
                    'slug' => 'child-'.$parent.'-'.$child,
                    'name' => 'Danh mục '.$parent.'-'.$child,
                    'parent' => $parentSlug,
                    'image' => $image,
                ];
            }
        }

        $writeImage('products/den.webp');
        $writeImage('products/trang.webp');
        $writeImage('products/gallery-1.webp');
        $writeImage('products/gallery-2.webp');
        $childSlugs = array_values(array_map(
            fn (array $category): string => $category['slug'],
            array_filter($categories, fn (array $category): bool => $category['parent'] !== null),
        ));

        $products = [];

        for ($i = 0; $i < 75; $i++) {
            $black = $i % 2 === 0;
            $colorLabel = $black ? 'Đen' : 'Trắng';
            $internalColor = $i === 74
                ? $colorLabel
                : sprintf('san-pham-%03d-%s', $i, $black ? 'den' : 'trang');
            $variants = [];

            foreach (['M', 'L'] as $variantIndex => $size) {
                $variant = [
                    'sku' => sprintf('FASH-%03d-%s', $i, $size),
                    'color' => $internalColor,
                    'hex' => $black ? '#111111' : '#FAFAFA',
                    'size' => $size,
                    'price' => 199000 + $i * 1000,
                    'compareAtPrice' => $variantIndex === 0 ? 249000 + $i * 1000 : null,
                    'stock' => $variantIndex === 0 ? 10 : ($i % 7 === 0 ? 0 : 5),
                    'image' => $black ? 'products/den.webp' : 'products/trang.webp',
                ];

                if ($i !== 74) {
                    $variant['colorLabel'] = $colorLabel;
                }

                $variants[] = $variant;
            }

            $product = [
                'slug' => sprintf('san-pham-%03d', $i),
                'name' => 'Sản phẩm thời trang '.$i,
                'category' => $childSlugs[$i % 15],
                'description' => 'Mô tả '.$i,
                'material' => 'Cotton '.($i % 100).'%',
                'variants' => $variants,
            ];

            if ($i === 0) {
                $product['gallery'] = ['products/gallery-1.webp', 'products/gallery-2.webp'];
            } elseif ($i === 1) {
                $product['gallery'] = ['products/gallery-1.webp'];
            }

            $products[] = $product;
        }

        $banners = [];

        foreach (['nep-studio' => 'nep', 'nhip-daily' => 'nhip'] as $shop => $prefix) {
            $banners[$shop] = [];

            for ($n = 1; $n <= 6; $n++) {
                $image = 'banners/'.$prefix.'-'.$n.'.webp';
                $writeImage($image);
                $banners[$shop][] = $image;
            }
        }

        $catalog = ['categories' => $categories, 'products' => $products, 'banners' => $banners];
        $this->putCatalog($catalog);

        return $catalog;
    }

    private function putCatalog(array $catalog): void
    {
        File::ensureDirectoryExists($this->assetDir);
        File::put(
            $this->catalogPath,
            json_encode($catalog, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }
}
