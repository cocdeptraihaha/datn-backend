<?php

namespace Tests\Feature;

use App\Models\Media;
use App\Models\SitePage;
use App\Services\SitePage\SitePageService;
use Illuminate\Support\Facades\Storage;
use Tests\TenantApiTestCase;

class PuckProductionValidationTest extends TenantApiTestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.disks.r2.bucket' => 'datn-bucket']);
        Storage::fake('r2');
    }

    public function test_low_contrast_palette_saves_as_draft_but_is_blocked_on_publish(): void
    {
        $this->actingAsTenantRole('owner');
        $this->page('home', [
            'page_type' => 'home',
            'published_data' => null,
            'published_version' => null,
            'published_at' => null,
        ]);

        $lowContrast = $this->themePayload(['foreground' => '#ffffff', 'surface' => '#ffffff']);

        $this->putJson($this->adminUrl('admin/site-pages/home/draft'), [
            'expected_version' => 1,
            'data' => $lowContrast,
        ])->assertOk()->assertJsonPath('data.draft_version', 2);

        $this->postJson($this->adminUrl('admin/site-pages/home/publish'), [
            'expected_version' => 2,
        ])->assertUnprocessable()->assertJsonValidationErrors('data.root.props.theme');

        $this->assertNull(SitePage::where('slug', 'home')->firstOrFail()->published_data);
    }

    public function test_published_banners_are_public_and_draft_stays_private(): void
    {
        [$tenantA] = $this->actingAsTenantRole('owner');
        tenancy()->initialize($tenantA);
        $mediaA = $this->media('image/png');
        $homeA = $this->page('home', ['page_type' => 'home']);
        $service = app(SitePageService::class);

        $draft = $this->themePayload(['primary' => '#000000']);
        $draft['root']['props']['storefrontBanners'] = [
            [
                'id' => 'tenant-a-banner',
                'placement' => 'above-header',
                'delay' => 0,
                'content' => [
                    'title' => 'A banner',
                    'desktopImage' => ['mediaId' => $mediaA->id],
                ],
            ],
        ];

        $homeA->update(['draft_data' => $draft, 'draft_version' => 1]);

        $this->assertSame([], $service->publishedStorefrontAppearance()['banners']);

        $service->publish($homeA, 1);

        $published = $service->publishedStorefrontAppearance()['banners'];
        $this->assertSame('tenant-a-banner', $published[0]['id'] ?? null);
    }

    private function media(string $mime): Media
    {
        return Media::create([
            'disk' => 'public',
            'path' => 'media/'.uniqid().'.bin',
            'url' => 'http://cdn.test/media/'.uniqid().'.bin',
            'mime_type' => $mime,
            'size_bytes' => 10,
            'alt_text' => 'Icon',
        ]);
    }

    private function page(string $slug, array $overrides = []): SitePage
    {
        return SitePage::create(array_merge([
            'slug' => $slug,
            'title' => 'Trang',
            'page_type' => 'content',
            'draft_data' => ['content' => [], 'root' => ['props' => []]],
            'published_data' => ['content' => [], 'root' => ['props' => []]],
            'draft_version' => 1,
            'published_version' => 1,
            'published_at' => now(),
        ], $overrides));
    }

    private function themePayload(array $theme): array
    {
        return [
            'content' => [],
            'root' => ['props' => ['title' => 'Trang chủ', 'theme' => $theme]],
        ];
    }
}
