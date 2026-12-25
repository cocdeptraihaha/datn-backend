<?php

namespace Tests\Feature;

use App\Models\Media;
use App\Models\SitePage;
use App\Models\SitePageVersion;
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

    public function test_restore_rejects_scalar_snapshot_without_losing_existing_draft(): void
    {
        $this->actingAsTenantRole('owner');
        $page = $this->page('about', [
            'draft_version' => 3,
            'draft_data' => $this->payload('Current draft'),
            'published_version' => 1,
            'published_data' => $this->payload('Published snapshot'),
        ]);
        SitePageVersion::create([
            'site_page_id' => $page->id,
            'version' => 2,
            'title' => 'Corrupt snapshot',
            'data' => 'invalid legacy JSON scalar',
            'published_at' => now(),
        ]);

        $this->postJson($this->adminUrl('admin/site-pages/about/versions/2/restore'), ['expected_version' => 3])
            ->assertUnprocessable()->assertJsonValidationErrors(['version']);

        $this->assertSame(3, $page->fresh()->draft_version);
        $this->assertSame('Current draft', $page->fresh()->draft_data['content'][0]['props']['title']);
        $this->assertSame('Giới thiệu', $page->fresh()->title);
        $this->assertSame(1, $page->fresh()->published_version);

        $this->postJson($this->adminUrl('admin/site-pages/about/versions/1/restore'), ['expected_version' => 3])
            ->assertOk()->assertJsonPath('data.draft_version', 4)
            ->assertJsonPath('data.draft_data.content.0.props.title', 'Published snapshot');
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
