<?php

namespace Tests\Feature;

use App\Models\Media;
use App\Models\SitePage;
use Database\Seeders\TenantSitePageSeeder;
use Illuminate\Testing\TestResponse;
use Tests\TenantApiTestCase;

class SitePageApiTest extends TenantApiTestCase
{
    public function test_autosave_increments_draft_version_and_rejects_stale_writes(): void
    {
        [, , $domain] = $this->actingAsTenantRole('staff');
        $this->page('about');

        $this->putJson($this->adminUrl('admin/site-pages/about/draft'), [
            'expected_version' => 1,
            'data' => $this->payload('Bản nháp mới'),
        ])
            ->assertOk()
            ->assertJsonPath('data.draft_version', 2)
            ->assertJsonPath('data.draft_data.content.0.props.title', 'Bản nháp mới');

        $this->putJson($this->adminUrl('admin/site-pages/about/draft'), [
            'expected_version' => 1,
            'data' => $this->payload('Ghi đè cũ'),
        ])
            ->assertStatus(409)
            ->assertJsonPath('current_version', 2);

        $this->assertSame('Bản nháp mới', SitePage::where('slug', 'about')->firstOrFail()->draft_data['content'][0]['props']['title']);
    }

    public function test_only_publish_changes_the_public_payload(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $this->page('about', [
            'draft_version' => 2,
            'draft_data' => $this->payload('Bản nháp mới'),
            'published_version' => 1,
            'published_data' => $this->payload('Bản công khai cũ'),
        ]);

        $this->getJson($this->tenantUrl($domain, 'site-pages/about'))
            ->assertOk()
            ->assertJsonPath('data.published_data.content.0.props.title', 'Bản công khai cũ')
            ->assertJsonMissingPath('data.draft_data');

        $this->postJson($this->adminUrl('admin/site-pages/about/publish'), [
            'expected_version' => 2,
        ])
            ->assertOk()
            ->assertJsonPath('data.published_version', 2);

        $this->getJson($this->tenantUrl($domain, 'site-pages/about'))
            ->assertOk()
            ->assertJsonPath('data.published_data.content.0.props.title', 'Bản nháp mới');

        $this->putJson($this->adminUrl('admin/site-pages/about/draft'), [
            'expected_version' => 2,
            'data' => $this->payload('Bản nháp tiếp theo'),
        ])->assertOk();

        $this->getJson($this->tenantUrl($domain, 'site-pages/about'))
            ->assertOk()
            ->assertJsonPath('data.published_data.content.0.props.title', 'Bản nháp mới');
    }

    public function test_publish_rejects_a_stale_expected_version(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $this->page('about', ['draft_version' => 3]);

        $this->postJson($this->adminUrl('admin/site-pages/about/publish'), [
            'expected_version' => 2,
        ])
            ->assertStatus(409)
            ->assertJsonPath('current_version', 3);
    }

    public function test_payload_component_media_and_link_rules_are_enforced(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $this->page('about');

        $this->putJson($this->adminUrl('admin/site-pages/about/draft'), [
            'expected_version' => 1,
            'data' => [
                'content' => [['type' => 'ScriptBlock', 'props' => []]],
                'root' => ['props' => []],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('data.content.0.type');

        $this->putJson($this->adminUrl('admin/site-pages/about/draft'), [
            'expected_version' => 1,
            'data' => [
                'content' => [[
                    'type' => 'ImageSection',
                    'props' => ['image' => ['mediaId' => 999999]],
                ]],
                'root' => ['props' => []],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('data');

        $this->putJson($this->adminUrl('admin/site-pages/about/draft'), [
            'expected_version' => 1,
            'data' => [
                'content' => [[
                    'type' => 'HeroSection',
                    'props' => ['buttonHref' => 'javascript:alert(1)'],
                ]],
                'root' => ['props' => []],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('data');
    }

    public function test_autosave_accepts_the_full_puck_payload_shape(): void
    {
        $this->actingAsTenantRole('owner');
        $this->page('about');

        $this->putJson($this->adminUrl('admin/site-pages/about/draft'), [
            'expected_version' => 1,
            'data' => [
                'content' => [
                    [
                        'type' => 'HeroSection',
                        'props' => ['id' => 'hero-1', 'title' => 'Tiêu đề mới'],
                        'readOnly' => ['title' => true],
                    ],
                ],
                'root' => [
                    'props' => ['title' => 'Trang giới thiệu'],
                    'readOnly' => true,
                ],
                'zones' => [
                    'hero-slot' => [
                        [
                            'type' => 'RichTextSection',
                            'props' => ['id' => 'rich-1', 'content' => 'Nội dung trong slot'],
                            'readOnly' => ['content' => true],
                        ],
                    ],
                ],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data.draft_version', 2)
            ->assertJsonPath('data.draft_data.zones.hero-slot.0.type', 'RichTextSection');
    }

    public function test_autosave_accepts_an_empty_draft_page(): void
    {
        $this->actingAsTenantRole('owner');
        $this->page('about');

        $this->putJson($this->adminUrl('admin/site-pages/about/draft'), [
            'expected_version' => 1,
            'data' => ['content' => [], 'root' => ['props' => []]],
        ])
            ->assertOk()
            ->assertJsonPath('data.draft_version', 2)
            ->assertJsonCount(0, 'data.draft_data.content');
    }

    public function test_zone_blocks_are_allowlisted(): void
    {
        $this->actingAsTenantRole('owner');
        $this->page('about');

        $this->putJson($this->adminUrl('admin/site-pages/about/draft'), [
            'expected_version' => 1,
            'data' => [
                'content' => [],
                'root' => ['props' => []],
                'zones' => [
                    'hero-slot' => [
                        ['type' => 'ScriptBlock', 'props' => []],
                    ],
                ],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('data.zones.hero-slot.0.type');
    }

    public function test_media_is_resolved_from_the_tenant_media_table(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $media = Media::create([
            'disk' => 'public',
            'path' => 'media/hero.jpg',
            'url' => 'http://cdn.test/media/hero.jpg',
            'mime_type' => 'image/jpeg',
            'size_bytes' => 12,
            'alt_text' => 'Ảnh hero',
        ]);
        $this->page('about', [
            'draft_data' => [
                'content' => [[
                    'type' => 'ImageSection',
                    'props' => ['image' => ['mediaId' => $media->id, 'alt' => 'Ảnh']],
                ]],
                'root' => ['props' => ['title' => 'Giới thiệu']],
            ],
        ]);

        $this->putJson($this->adminUrl('admin/site-pages/about/draft'), [
            'expected_version' => 1,
            'data' => [
                'content' => [[
                    'type' => 'ImageSection',
                    'props' => ['image' => ['mediaId' => $media->id, 'alt' => 'Ảnh']],
                ]],
                'root' => ['props' => ['title' => 'Giới thiệu']],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data.draft_data.content.0.props.image.media.url', 'http://cdn.test/media/hero.jpg')
            ->assertJsonPath('data.draft_data.content.0.props.image.media.alt_text', 'Ảnh hero');
    }

    public function test_tenant_seeder_is_idempotent_and_does_not_overwrite_edits(): void
    {
        app(TenantSitePageSeeder::class)->run();
        $this->assertSame(6, SitePage::count());

        $page = SitePage::where('slug', 'about')->firstOrFail();
        $page->update(['title' => 'Tiêu đề merchant đã sửa']);

        app(TenantSitePageSeeder::class)->run();

        $this->assertSame(6, SitePage::count());
        $this->assertSame('Tiêu đề merchant đã sửa', $page->fresh()->title);
    }

    public function test_public_title_stays_on_the_published_version_until_a_new_publish(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $this->page('about', [
            'title' => 'Tiêu đề cũ',
            'draft_data' => $this->payload('Bản công khai cũ'),
            'published_data' => null,
            'published_version' => null,
            'published_at' => null,
        ]);

        $this->postJson($this->adminUrl('admin/site-pages/about/publish'), [
            'expected_version' => 1,
        ])->assertOk();

        $this->putJson($this->adminUrl('admin/site-pages/about/draft'), [
            'expected_version' => 1,
            'title' => 'Tiêu đề nháp mới',
            'data' => $this->payload('Bản nháp mới'),
        ])
            ->assertOk()
            ->assertJsonPath('data.title', 'Tiêu đề nháp mới');

        $this->getJson($this->tenantUrl($domain, 'site-pages/about'))
            ->assertOk()
            ->assertJsonPath('data.title', 'Tiêu đề cũ')
            ->assertJsonPath('data.published_data.content.0.props.title', 'Bản công khai cũ');

        $this->postJson($this->adminUrl('admin/site-pages/about/publish'), [
            'expected_version' => 2,
        ])->assertOk();

        $this->getJson($this->tenantUrl($domain, 'site-pages/about'))
            ->assertOk()
            ->assertJsonPath('data.title', 'Tiêu đề nháp mới')
            ->assertJsonPath('data.published_data.content.0.props.title', 'Bản nháp mới');
    }

    public function test_empty_zones_is_serialized_as_json_object_on_wire(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $this->page('about');

        $save = $this->putJson($this->adminUrl('admin/site-pages/about/draft'), [
            'expected_version' => 1,
            'data' => [
                'content' => [],
                'root' => ['props' => []],
                'zones' => (object) [],
            ],
        ])->assertOk();

        $this->assertZonesObject($save, 'data.draft_data.zones');

        $detail = $this->getJson($this->adminUrl('admin/site-pages/about'))->assertOk();
        $this->assertZonesObject($detail, 'data.draft_data.zones');

        $this->postJson($this->adminUrl('admin/site-pages/about/publish'), [
            'expected_version' => 2,
        ])->assertOk();

        $public = $this->getJson($this->tenantUrl($domain, 'site-pages/about'))->assertOk();
        $this->assertZonesObject($public, 'data.published_data.zones');
    }

    public function test_serialized_cache_keeps_puck_wire_shape_for_empty_objects_and_lists(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');

        config([
            'cache.stores.serialized_array' => [
                'driver' => 'array',
                'serialize' => true,
            ],
            'cache.default' => 'serialized_array',
        ]);
        $this->assertNotContains(\stdClass::class, config('cache.serializable_classes'));

        $media = Media::create([
            'disk' => 'public',
            'path' => 'media/serialized.jpg',
            'url' => 'http://cdn.test/media/serialized.jpg',
            'mime_type' => 'image/jpeg',
            'size_bytes' => 12,
            'alt_text' => 'Ảnh cache',
        ]);
        $this->page('about', [
            'published_version' => 7,
            'published_data' => [
                'content' => [
                    ['type' => 'ImageSection', 'props' => ['image' => ['mediaId' => $media->id, 'alt' => 'Ảnh']]],
                    ['type' => 'RichTextSection', 'props' => []],
                    ['type' => 'GridSection', 'props' => [
                        'column1' => [['type' => 'FaqCategories', 'props' => []]],
                        'column2' => [],
                    ]],
                ],
                'root' => ['props' => []],
                'zones' => [],
            ],
        ]);
        $this->page('contact', [
            'published_version' => 2,
            'published_data' => [
                'content' => [['type' => 'RichTextSection', 'props' => []]],
                'root' => ['props' => ['title' => 'Liên hệ']],
                'zones' => [
                    'hero-slot' => [['type' => 'FaqCategories', 'props' => []]],
                    'empty-slot' => [],
                ],
            ],
        ]);

        $read = function (string $slug) use ($domain): object {
            $response = $this->getJson($this->tenantUrl($domain, 'site-pages/'.$slug))->assertOk();
            $this->assertStringNotContainsString('__PHP_Incomplete_Class_Name', $response->getContent());

            return json_decode($response->getContent(), false, 512, JSON_THROW_ON_ERROR)->data->published_data;
        };

        foreach (['cold', 'warm'] as $cacheState) {
            $about = $read('about');
            $this->assertSame([], (array) $about->zones, $cacheState);
            $this->assertSame([], (array) $about->root->props, $cacheState);
            $this->assertIsArray($about->content, $cacheState);
            $this->assertCount(3, $about->content, $cacheState);
            $this->assertSame('http://cdn.test/media/serialized.jpg', $about->content[0]->props->image->media->url, $cacheState);
            $this->assertSame([], (array) $about->content[1]->props, $cacheState);
            $this->assertIsArray($about->content[2]->props->column1, $cacheState);
            $this->assertSame([], (array) $about->content[2]->props->column1[0]->props, $cacheState);
            $this->assertIsArray($about->content[2]->props->column2, $cacheState);

            $contact = $read('contact');
            $this->assertSame(['hero-slot', 'empty-slot'], array_keys((array) $contact->zones), $cacheState);
            $this->assertIsArray($contact->zones->{'hero-slot'}, $cacheState);
            $this->assertSame([], (array) $contact->zones->{'hero-slot'}[0]->props, $cacheState);
            $this->assertIsArray($contact->zones->{'empty-slot'}, $cacheState);
        }
    }

    public function test_empty_zones_in_old_persisted_rows_is_normalized_on_read(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $this->page('about', [
            'draft_data' => [
                'content' => [],
                'root' => ['props' => []],
                'zones' => [],
            ],
            'published_data' => [
                'content' => [],
                'root' => ['props' => []],
                'zones' => [],
            ],
        ]);

        $detail = $this->getJson($this->adminUrl('admin/site-pages/about'))->assertOk();
        $this->assertZonesObject($detail, 'data.draft_data.zones');

        $public = $this->getJson($this->tenantUrl($domain, 'site-pages/about'))->assertOk();
        $this->assertZonesObject($public, 'data.published_data.zones');
    }

    public function test_campaign_banner_is_allowlisted_and_hydrates_slide_media(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $desktop = Media::create([
            'disk' => 'public',
            'path' => 'media/desktop.jpg',
            'url' => 'http://cdn.test/desktop.jpg',
            'mime_type' => 'image/jpeg',
            'size_bytes' => 12,
            'alt_text' => 'Desktop',
        ]);
        $mobile = Media::create([
            'disk' => 'public',
            'path' => 'media/mobile.jpg',
            'url' => 'http://cdn.test/mobile.jpg',
            'mime_type' => 'image/jpeg',
            'size_bytes' => 12,
            'alt_text' => 'Mobile',
        ]);
        $this->page('about');

        $this->putJson($this->adminUrl('admin/site-pages/about/draft'), [
            'expected_version' => 1,
            'data' => [
                'content' => [[
                    'type' => 'CampaignBanner',
                    'props' => [
                        'layout' => 'hero',
                        'slides' => [
                            [
                                'preset' => 'discount',
                                'eyebrow' => 'Ưu đãi',
                                'title' => 'Giảm giá',
                                'ctaLabel' => 'Mua ngay',
                                'ctaHref' => '/sale',
                                'desktopImage' => ['mediaId' => $desktop->id, 'alt' => 'Desktop'],
                                'mobileImage' => ['mediaId' => $mobile->id, 'alt' => 'Mobile'],
                            ],
                        ],
                    ],
                ]],
                'root' => ['props' => ['title' => 'Giới thiệu']],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data.draft_data.content.0.props.slides.0.desktopImage.media.url', 'http://cdn.test/desktop.jpg')
            ->assertJsonPath('data.draft_data.content.0.props.slides.0.mobileImage.media.url', 'http://cdn.test/mobile.jpg');
    }

    public function test_admin_index_returns_a_data_list_the_pages_screen_can_read(): void
    {
        $this->actingAsTenantRole('owner');
        $this->page('about');

        $response = $this->getJson($this->adminUrl('admin/site-pages'))->assertOk();

        // FE đọc list qua unwrapList: phải là `data: [...]`, không phải `pages`.
        $this->assertArrayHasKey('data', $response->json());
        $this->assertArrayNotHasKey('pages', $response->json());
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.slug', 'about');
        $response->assertJsonPath('data.0.draft_version', 1);
    }

    private function assertZonesObject(TestResponse $response, string $path): void
    {
        $payload = json_decode($response->getContent(), false);
        $value = $payload;

        foreach (explode('.', $path) as $key) {
            $value = $value->$key;
        }

        $this->assertInstanceOf(\stdClass::class, $value, "Expected {$path} to be a JSON object.");
    }

    private function page(string $slug, array $overrides = []): SitePage
    {
        return SitePage::create(array_merge([
            'slug' => $slug,
            'title' => 'Giới thiệu',
            'page_type' => 'content',
            'draft_data' => $this->payload('Bản nháp'),
            'published_data' => $this->payload('Bản công khai'),
            'draft_version' => 1,
            'published_version' => 1,
            'published_at' => now(),
        ], $overrides));
    }

    private function payload(string $title): array
    {
        return [
            'content' => [
                [
                    'type' => 'RichTextSection',
                    'props' => ['id' => 'block-1', 'title' => $title, 'content' => 'Nội dung'],
                ],
            ],
            'root' => ['props' => ['title' => $title]],
        ];
    }
}
