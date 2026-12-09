<?php

namespace Tests\Feature;

use App\Models\Media;
use App\Models\SitePage;
use App\Services\Tenant\SitePageService;
use Illuminate\Http\UploadedFile;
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

    public function test_grid_section_accepts_slot_children_and_valid_spans(): void
    {
        $this->actingAsTenantRole('owner');
        $this->page('about');

        $this->putJson($this->adminUrl('admin/site-pages/about/draft'), [
            'expected_version' => 1,
            'data' => $this->gridPayload([
                'spans' => ['column1' => ['mobile' => 12, 'tablet' => 6, 'desktop' => 6]],
            ]),
        ])
            ->assertOk()
            ->assertJsonPath('data.draft_data.content.0.type', 'GridSection')
            ->assertJsonPath('data.draft_data.content.0.props.column1.0.type', 'RichTextSection')
            ->assertJsonPath('data.draft_data.content.0.props.column2.0.type', 'FaqSection');
    }

    public function test_grid_section_rejects_nested_grids_invalid_spans_and_disallowed_children(): void
    {
        $this->actingAsTenantRole('owner');
        $this->page('about');

        $nested = $this->gridPayload([
            'column1' => [[
                'type' => 'GridSection',
                'props' => ['preset' => 'halves', 'column1' => [], 'column2' => []],
            ]],
        ]);
        $this->putJson($this->adminUrl('admin/site-pages/about/draft'), [
            'expected_version' => 1,
            'data' => $nested,
        ])->assertUnprocessable()->assertJsonValidationErrors('data');

        $outOfRange = $this->gridPayload(['spans' => ['column2' => ['desktop' => 13]]]);
        $this->putJson($this->adminUrl('admin/site-pages/about/draft'), [
            'expected_version' => 1,
            'data' => $outOfRange,
        ])->assertUnprocessable()->assertJsonValidationErrors('data');

        $badChild = $this->gridPayload([
            'column1' => [['type' => 'ScriptBlock', 'props' => []]],
        ]);
        $this->putJson($this->adminUrl('admin/site-pages/about/draft'), [
            'expected_version' => 1,
            'data' => $badChild,
        ])->assertUnprocessable()->assertJsonValidationErrors('data');
    }

    public function test_block_limit_is_counted_across_content_zones_and_grid_slots(): void
    {
        $this->actingAsTenantRole('owner');
        $this->page('about');

        $block = fn (int $i) => ['type' => 'RichTextSection', 'props' => ['id' => 'b'.$i, 'content' => 'x']];

        $payload = [
            'content' => array_map($block, range(1, 60)),
            'root' => ['props' => ['title' => 'Giới thiệu']],
            'zones' => ['hero-slot' => array_map($block, range(61, 101))],
        ];

        $this->putJson($this->adminUrl('admin/site-pages/about/draft'), [
            'expected_version' => 1,
            'data' => $payload,
        ])->assertUnprocessable()->assertJsonValidationErrors('data');

        // 100 exactly (content 60 + zone 40) is still allowed.
        $payload['zones']['hero-slot'] = array_map($block, range(61, 100));
        $this->putJson($this->adminUrl('admin/site-pages/about/draft'), [
            'expected_version' => 1,
            'data' => $payload,
        ])->assertOk()->assertJsonPath('data.draft_version', 2);
    }

    public function test_icon_attachment_must_reference_a_tenant_raster_image(): void
    {
        $this->actingAsTenantRole('owner');
        $this->page('about');

        $svg = $this->media('image/svg+xml');
        $png = $this->media('image/png');

        $this->putJson($this->adminUrl('admin/site-pages/about/draft'), [
            'expected_version' => 1,
            'data' => $this->iconPayload($svg->id),
        ])->assertUnprocessable()->assertJsonValidationErrors('data');

        $this->putJson($this->adminUrl('admin/site-pages/about/draft'), [
            'expected_version' => 1,
            'data' => $this->iconPayload($png->id),
        ])->assertOk();
    }

    public function test_theme_is_allowed_only_on_home_and_must_be_partial_hex_tokens(): void
    {
        $this->actingAsTenantRole('owner');
        $this->page('home', ['page_type' => 'home']);
        $this->page('about');

        $this->putJson($this->adminUrl('admin/site-pages/home/draft'), [
            'expected_version' => 1,
            'data' => $this->themePayload(['primary' => '#112233', 'surface' => '#ffffff']),
        ])->assertOk()->assertJsonPath('data.draft_data.root.props.theme.primary', '#112233');

        $this->putJson($this->adminUrl('admin/site-pages/about/draft'), [
            'expected_version' => 1,
            'data' => $this->themePayload(['primary' => '#112233']),
        ])->assertUnprocessable()->assertJsonValidationErrors('data.root.props.theme');

        $this->putJson($this->adminUrl('admin/site-pages/home/draft'), [
            'expected_version' => 2,
            'data' => $this->themePayload(['primary' => 'blue']),
        ])->assertUnprocessable()->assertJsonValidationErrors('data.root.props.theme');

        $this->putJson($this->adminUrl('admin/site-pages/home/draft'), [
            'expected_version' => 2,
            'data' => $this->themePayload(['primary' => '#112233', 'danger' => '#ff0000']),
        ])->assertUnprocessable()->assertJsonValidationErrors('data.root.props.theme');
    }

    public function test_storefront_theme_returns_only_the_published_partial_palette(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $this->page('home', [
            'page_type' => 'home',
            'draft_data' => $this->themePayload(['primary' => '#000000']),
            'published_data' => $this->themePayload([
                'primary' => '#112233',
                'accent' => '#445566',
                'unknown' => '#778899',
                'background' => 'rgb(0,0,0)',
            ]),
        ]);

        $this->getJson($this->tenantUrl($domain, 'storefront-theme'))
            ->assertOk()
            ->assertExactJson(['data' => [
                'theme' => [
                    'primary' => '#112233',
                    'accent' => '#445566',
                ],
                'banners' => [],
            ]]);
    }

    public function test_storefront_theme_is_null_without_a_published_home(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $this->page('home', [
            'page_type' => 'home',
            'draft_data' => $this->themePayload(['primary' => '#112233']),
            'published_data' => null,
            'published_version' => null,
            'published_at' => null,
        ]);

        // Draft palette must never be exposed publicly.
        $this->getJson($this->tenantUrl($domain, 'storefront-theme'))
            ->assertOk()
            ->assertExactJson(['data' => ['theme' => null, 'banners' => []]]);
    }

    public function test_site_icon_upload_is_limited_to_raster_images_under_2_mib(): void
    {
        $this->actingAsTenantRole('owner');

        $this->post($this->adminUrl('admin/media'), [
            'file' => $this->pngFile('icon.png'),
            'purpose' => 'site_icon',
            'alt_text' => 'Icon',
        ], ['Accept' => 'application/json'])->assertCreated();

        $this->post($this->adminUrl('admin/media'), [
            'file' => UploadedFile::fake()->createWithContent('icon.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'),
            'purpose' => 'site_icon',
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('file');

        $this->post($this->adminUrl('admin/media'), [
            'file' => UploadedFile::fake()->createWithContent(
                'big.png',
                base64_decode(self::PNG).str_repeat("\0", 2100 * 1024),
            ),
            'purpose' => 'site_icon',
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('file');
    }

    public function test_uploads_without_a_purpose_keep_the_existing_rules(): void
    {
        $this->actingAsTenantRole('owner');

        $this->post($this->adminUrl('admin/media'), [
            'file' => UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'),
        ], ['Accept' => 'application/json'])->assertCreated();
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

        // Text #ffffff on the default-ish #ffffff surface fails 4.5:1 …
        $lowContrast = $this->themePayload(['foreground' => '#ffffff', 'surface' => '#ffffff']);

        $this->putJson($this->adminUrl('admin/site-pages/home/draft'), [
            'expected_version' => 1,
            'data' => $lowContrast,
        ])->assertOk()->assertJsonPath('data.draft_version', 2);

        // … drafts may hold intermediate colors, but publishing must refuse.
        $this->postJson($this->adminUrl('admin/site-pages/home/publish'), [
            'expected_version' => 2,
        ])->assertUnprocessable()->assertJsonValidationErrors('data.root.props.theme');

        $this->assertNull(SitePage::where('slug', 'home')->firstOrFail()->published_data);
    }

    public function test_theme_contrast_is_checked_against_the_default_background_and_surface(): void
    {
        $this->actingAsTenantRole('owner');
        $this->page('home', [
            'page_type' => 'home',
            'published_data' => null,
            'published_version' => null,
            'published_at' => null,
        ]);

        // Only foreground is set; the defaults (#f7f8fa / #ffffff) apply.
        $this->putJson($this->adminUrl('admin/site-pages/home/draft'), [
            'expected_version' => 1,
            'data' => $this->themePayload(['foreground' => '#eeeeee']),
        ])->assertOk();

        $this->postJson($this->adminUrl('admin/site-pages/home/publish'), [
            'expected_version' => 2,
        ])->assertUnprocessable()->assertJsonValidationErrors('data.root.props.theme');
    }

    public function test_storefront_banners_are_only_allowed_on_home_and_validated(): void
    {
        $this->actingAsTenantRole('owner');
        $this->page('home', ['page_type' => 'home']);
        $this->page('about');

        $validHome = $this->themePayload(['primary' => '#000000']);
        $validHome['root']['props']['storefrontBanners'] = [
            [
                'id' => 'banner-1',
                'placement' => 'popup',
                'delay' => 3,
                'content' => ['title' => 'Popup'],
            ],
        ];

        $this->putJson($this->adminUrl('admin/site-pages/home/draft'), [
            'expected_version' => 1,
            'data' => $validHome,
        ])->assertOk()->assertJsonPath('data.draft_data.root.props.storefrontBanners.0.id', 'banner-1');

        $this->putJson($this->adminUrl('admin/site-pages/about/draft'), [
            'expected_version' => 1,
            'data' => [
                'content' => [],
                'root' => [
                    'props' => [
                        'title' => 'Giới thiệu',
                        'storefrontBanners' => [['id' => 'banner-2', 'placement' => 'footer']],
                    ],
                ],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('data.root.props.storefrontBanners');

        $duplicateId = $this->themePayload(['primary' => '#000000']);
        $duplicateId['root']['props']['storefrontBanners'] = [
            ['id' => 'dup', 'placement' => 'footer'],
            ['id' => 'dup', 'placement' => 'popup'],
        ];

        $this->putJson($this->adminUrl('admin/site-pages/home/draft'), [
            'expected_version' => 1,
            'data' => $duplicateId,
        ])->assertUnprocessable()->assertJsonValidationErrors('data.root.props.storefrontBanners');
    }

    public function test_storefront_theme_endpoint_projects_published_banners(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $media = $this->media('image/png');
        $page = $this->page('home', ['page_type' => 'home']);

        $draft = $this->themePayload(['primary' => '#000000']);
        $draft['root']['props']['storefrontBanners'] = [
            [
                'id' => 'pub-1',
                'placement' => 'above-header',
                'content' => [
                    'title' => 'Sale',
                    'desktopImage' => ['mediaId' => $media->id],
                ],
            ],
        ];

        $page->update(['draft_data' => $draft, 'draft_version' => 1]);

        $this->postJson($this->adminUrl('admin/site-pages/home/publish'), [
            'expected_version' => 1,
        ])->assertOk();

        $response = $this->getJson($this->tenantUrl($domain, 'storefront-theme'))->assertOk();
        $response->assertJsonPath('data.banners.0.id', 'pub-1');
        $this->assertStringStartsWith('http://cdn.test/media/', $response->json('data.banners.0.content.desktopImage.media.url'));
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

        // Draft must not be public before publish.
        $this->assertSame([], $service->publishedStorefrontAppearance()['banners']);

        $service->publish($homeA, 1);

        // Published banner is now public.
        $published = $service->publishedStorefrontAppearance()['banners'];
        $this->assertSame('tenant-a-banner', $published[0]['id'] ?? null);
    }

    public function test_accessible_palette_publishes_and_pages_without_theme_stay_untouched(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $this->page('home', [
            'page_type' => 'home',
            'published_data' => null,
            'published_version' => null,
            'published_at' => null,
        ]);
        // An existing content page with no palette must publish as before.
        $this->page('about');

        $this->putJson($this->adminUrl('admin/site-pages/home/draft'), [
            'expected_version' => 1,
            'data' => $this->themePayload([
                'foreground' => '#0f172a',
                'background' => '#ffffff',
                'surface' => '#f7f8fa',
                'primary' => '#2563eb',
            ]),
        ])->assertOk();

        $this->postJson($this->adminUrl('admin/site-pages/home/publish'), [
            'expected_version' => 2,
        ])->assertOk()->assertJsonPath('data.published_version', 2);

        $this->getJson($this->tenantUrl($domain, 'storefront-theme'))
            ->assertOk()
            ->assertJsonPath('data.theme.foreground', '#0f172a')
            ->assertJsonPath('data.theme.primary', '#2563eb');

        $this->postJson($this->adminUrl('admin/site-pages/about/publish'), [
            'expected_version' => 1,
        ])->assertOk();

        $this->getJson($this->tenantUrl($domain, 'site-pages/about'))->assertOk();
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

    private function gridPayload(array $props = []): array
    {
        return [
            'content' => [[
                'type' => 'GridSection',
                'props' => array_merge([
                    'preset' => 'halves',
                    'column1' => [['type' => 'RichTextSection', 'props' => ['content' => 'Cột một']]],
                    'column2' => [['type' => 'FaqSection', 'props' => ['items' => []]]],
                ], $props),
            ]],
            'root' => ['props' => ['title' => 'Giới thiệu']],
        ];
    }

    private function iconPayload(int $mediaId): array
    {
        return [
            'content' => [[
                'type' => 'IconCard',
                'props' => [
                    'title' => 'Thẻ',
                    'description' => 'Mô tả',
                    'iconImage' => ['mediaId' => $mediaId, 'alt' => 'Icon'],
                ],
            ]],
            'root' => ['props' => ['title' => 'Giới thiệu']],
        ];
    }

    private function themePayload(array $theme): array
    {
        return [
            'content' => [],
            'root' => ['props' => ['title' => 'Trang chủ', 'theme' => $theme]],
        ];
    }

    private function pngFile(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, base64_decode(self::PNG));
    }
}
