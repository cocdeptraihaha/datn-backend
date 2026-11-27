<?php

namespace Tests\Feature;

use App\Models\SitePage;
use App\Services\Tenant\SitePageDiff;
use Tests\TenantApiTestCase;

class SitePageDiffTest extends TenantApiTestCase
{
    public function test_identical_payloads_and_hydrated_media_are_not_changes(): void
    {
        $published = $this->pageData([
            [
                'type' => 'ImageSection',
                'props' => ['id' => 'image-1', 'image' => ['mediaId' => 3, 'alt' => 'Ảnh']],
            ],
        ]);

        $draft = $published;
        $draft['content'][0]['props']['image']['media'] = [
            'url' => 'http://cdn.test/media/hero.jpg',
            'alt_text' => 'Ảnh hero',
            'mime_type' => 'image/jpeg',
        ];

        $this->assertFalse(SitePageDiff::hasChanges($draft, $published));
        $this->assertSame([], SitePageDiff::changes($draft, $published));
    }

    public function test_computed_active_columns_and_legacy_empty_zones_are_ignored(): void
    {
        $published = [
            'content' => [[
                'type' => 'GridSection',
                'props' => ['id' => 'grid-1', 'preset' => 'halves', 'column1' => [], 'column2' => []],
            ]],
            'root' => ['props' => []],
        ];

        $draft = [
            'content' => [[
                'type' => 'GridSection',
                'props' => ['id' => 'grid-1', 'preset' => 'halves', 'activeColumns' => 2, 'column1' => [], 'column2' => []],
            ]],
            'root' => ['props' => []],
            'zones' => ['legacy-slot' => []],
        ];

        $this->assertSame([], SitePageDiff::changes($draft, $published));
    }

    public function test_object_key_order_does_not_create_changes(): void
    {
        $published = [
            'content' => [[
                'type' => 'HeroSection',
                'props' => ['id' => 'hero-1', 'title' => 'A', 'description' => 'B'],
            ]],
            'root' => ['props' => ['theme' => ['primary' => '#111111', 'background' => '#f7f8fa']]],
        ];

        $draft = [
            'root' => ['props' => ['theme' => ['background' => '#f7f8fa', 'primary' => '#111111']]],
            'content' => [[
                'type' => 'HeroSection',
                'props' => ['description' => 'B', 'title' => 'A', 'id' => 'hero-1'],
            ]],
        ];

        $this->assertSame([], SitePageDiff::changes($draft, $published));
    }

    public function test_title_and_theme_changes_are_reported_with_dotted_fields(): void
    {
        $published = $this->pageData([], ['title' => 'Trang chủ']);

        $draft = $this->pageData([], ['title' => 'Trang chủ mới', 'theme' => ['primary' => '#dc2626']]);

        $changes = SitePageDiff::changes($draft, $published, 'Trang chủ mới', 'Trang chủ');

        $this->assertCount(1, $changes);
        $this->assertSame('modified', $changes[0]['kind']);
        $this->assertNull($changes[0]['block_id']);
        $this->assertSame(['root'], $changes[0]['path']);
        $this->assertSame(['theme.primary', 'title'], $changes[0]['fields']);
    }

    public function test_default_theme_colours_are_not_changes_but_real_ones_are(): void
    {
        $published = $this->pageData([], ['theme' => []]);

        $explicitDefaults = $this->pageData([], ['theme' => [
            'primary' => '#2563EB',
            'accent' => '#d97706',
            'background' => '#f7f8fa',
            'surface' => '#ffffff',
            'foreground' => '#0f172a',
        ]]);

        $this->assertSame([], SitePageDiff::changes($explicitDefaults, $published));

        $customAccent = $this->pageData([], ['theme' => ['accent' => '#f59e0b']]);

        $changes = SitePageDiff::changes($customAccent, $published);

        $this->assertSame(['theme.accent'], $changes[0]['fields']);
    }

    public function test_block_fields_use_top_level_prop_names(): void
    {
        $published = $this->pageData([
            ['type' => 'BenefitsSection', 'props' => ['id' => 'benefits-1', 'items' => [['title' => 'Cũ']]]],
            ['type' => 'HeroSection', 'props' => ['id' => 'hero-1', 'title' => 'Tiêu đề']],
        ]);

        $draft = $this->pageData([
            ['type' => 'BenefitsSection', 'props' => ['id' => 'benefits-1', 'items' => [['title' => 'Mới']]]],
            ['type' => 'HeroSection', 'props' => ['id' => 'hero-1', 'title' => 'Tiêu đề mới', 'eyebrow' => 'Mới']],
        ]);

        $changes = SitePageDiff::changes($draft, $published);

        $this->assertCount(2, $changes);
        $this->assertSame('benefits-1', $changes[0]['block_id']);
        $this->assertSame(['items'], $changes[0]['fields']);
        $this->assertSame('hero-1', $changes[1]['block_id']);
        $this->assertSame(['eyebrow', 'title'], $changes[1]['fields']);
    }

    public function test_added_and_removed_blocks_are_reported(): void
    {
        $published = $this->pageData([
            ['type' => 'HeroSection', 'props' => ['id' => 'hero-1', 'title' => 'A']],
            ['type' => 'RichTextSection', 'props' => ['id' => 'rich-1', 'content' => 'B']],
        ]);

        $draft = $this->pageData([
            ['type' => 'HeroSection', 'props' => ['id' => 'hero-1', 'title' => 'A']],
            ['type' => 'FaqSection', 'props' => ['id' => 'faq-1', 'items' => []]],
        ]);

        $changes = SitePageDiff::changes($draft, $published);

        $this->assertSame([
            ['added', 'faq-1', 'FaqSection', ['root']],
            ['removed', 'rich-1', 'RichTextSection', ['root']],
        ], array_map(
            fn (array $change): array => [$change['kind'], $change['block_id'], $change['block_type'], $change['path']],
            $changes,
        ));
    }

    public function test_inserting_a_block_does_not_report_later_blocks_as_moved(): void
    {
        $published = $this->pageData([
            ['type' => 'HeroSection', 'props' => ['id' => 'hero-1']],
            ['type' => 'RichTextSection', 'props' => ['id' => 'rich-1']],
            ['type' => 'FaqSection', 'props' => ['id' => 'faq-1']],
        ]);

        $draft = $this->pageData([
            ['type' => 'HeroSection', 'props' => ['id' => 'hero-1']],
            ['type' => 'ImageSection', 'props' => ['id' => 'image-1']],
            ['type' => 'RichTextSection', 'props' => ['id' => 'rich-1']],
            ['type' => 'FaqSection', 'props' => ['id' => 'faq-1']],
        ]);

        $changes = SitePageDiff::changes($draft, $published);

        $this->assertCount(1, $changes);
        $this->assertSame('added', $changes[0]['kind']);
        $this->assertSame('image-1', $changes[0]['block_id']);
    }

    public function test_reordering_blocks_reports_only_the_block_that_moved(): void
    {
        $published = $this->pageData([
            ['type' => 'HeroSection', 'props' => ['id' => 'hero-1']],
            ['type' => 'RichTextSection', 'props' => ['id' => 'rich-1']],
            ['type' => 'FaqSection', 'props' => ['id' => 'faq-1']],
        ]);

        $draft = $this->pageData([
            ['type' => 'RichTextSection', 'props' => ['id' => 'rich-1']],
            ['type' => 'HeroSection', 'props' => ['id' => 'hero-1']],
            ['type' => 'FaqSection', 'props' => ['id' => 'faq-1']],
        ]);

        $moved = array_values(array_filter(
            SitePageDiff::changes($draft, $published),
            fn (array $change): bool => $change['kind'] === 'moved',
        ));

        // Swapping two neighbours is ambiguous: either one may be reported as
        // the moved block, but exactly one move and no other kind may appear.
        $this->assertCount(1, $moved);
        $this->assertContains($moved[0]['block_id'], ['hero-1', 'rich-1']);
    }

    public function test_grid_slots_are_compared_recursively_with_column_paths(): void
    {
        $published = $this->pageData([
            [
                'type' => 'GridSection',
                'props' => [
                    'id' => 'grid-1',
                    'preset' => 'halves',
                    'column1' => [['type' => 'IconCard', 'props' => ['id' => 'icon-1', 'title' => 'Cũ']]],
                    'column2' => [],
                ],
            ],
        ]);

        $draft = $this->pageData([
            [
                'type' => 'GridSection',
                'props' => [
                    'id' => 'grid-1',
                    'preset' => 'halves',
                    'column1' => [['type' => 'IconCard', 'props' => ['id' => 'icon-1', 'title' => 'Mới']]],
                    'column2' => [],
                ],
            ],
        ]);

        $changes = SitePageDiff::changes($draft, $published);

        $this->assertCount(1, $changes);
        $this->assertSame('icon-1', $changes[0]['block_id']);
        $this->assertSame(['root', 'GridSection', 'column1'], $changes[0]['path']);
        $this->assertSame(['title'], $changes[0]['fields']);
    }

    public function test_moving_a_block_into_a_grid_column_is_a_move_with_the_new_path(): void
    {
        $published = $this->pageData([
            ['type' => 'HeroSection', 'props' => ['id' => 'hero-1']],
            ['type' => 'GridSection', 'props' => ['id' => 'grid-1', 'preset' => 'halves', 'column1' => [], 'column2' => []]],
        ]);

        $draft = $this->pageData([
            ['type' => 'GridSection', 'props' => [
                'id' => 'grid-1',
                'preset' => 'halves',
                'column1' => [['type' => 'HeroSection', 'props' => ['id' => 'hero-1']]],
                'column2' => [],
            ]],
        ]);

        $changes = SitePageDiff::changes($draft, $published);
        $moved = array_values(array_filter($changes, fn (array $change): bool => $change['kind'] === 'moved'));

        $this->assertCount(1, $moved);
        $this->assertSame('hero-1', $moved[0]['block_id']);
        $this->assertSame(['root', 'GridSection', 'column1'], $moved[0]['path']);
    }

    public function test_inserting_a_root_block_above_a_grid_does_not_move_its_children(): void
    {
        $grid = [
            'type' => 'GridSection',
            'props' => [
                'id' => 'grid-1',
                'preset' => 'halves',
                'column1' => [['type' => 'IconCard', 'props' => ['id' => 'icon-1', 'title' => 'Giữ nguyên']]],
                'column2' => [['type' => 'RichTextSection', 'props' => ['id' => 'rich-in-grid', 'content' => 'Giữ nguyên']]],
            ],
        ];

        $published = $this->pageData([
            ['type' => 'HeroSection', 'props' => ['id' => 'hero-1']],
            $grid,
        ]);

        $draft = $this->pageData([
            ['type' => 'HeroSection', 'props' => ['id' => 'hero-1']],
            ['type' => 'PromoBanner', 'props' => ['id' => 'promo-1', 'title' => 'Mới']],
            $grid,
        ]);

        $changes = SitePageDiff::changes($draft, $published);

        $this->assertSame(['added'], array_column($changes, 'kind'));
        $this->assertSame('promo-1', $changes[0]['block_id']);
    }

    public function test_legacy_blocks_without_ids_are_paired_by_type_and_position(): void
    {
        $published = $this->pageData([
            ['type' => 'HeroSection', 'props' => ['title' => 'Giữ nguyên']],
        ]);

        $draft = $this->pageData([
            ['type' => 'HeroSection', 'props' => ['title' => 'Giữ nguyên']],
            ['type' => 'RichTextSection', 'props' => ['content' => 'Mới thêm']],
        ]);

        $changes = SitePageDiff::changes($draft, $published);

        $this->assertCount(1, $changes);
        $this->assertSame('added', $changes[0]['kind']);
        $this->assertNull($changes[0]['block_id']);
    }

    public function test_first_publication_reports_every_block_as_added(): void
    {
        $draft = $this->pageData([
            ['type' => 'HeroSection', 'props' => ['id' => 'hero-1', 'title' => 'A']],
            ['type' => 'RichTextSection', 'props' => ['id' => 'rich-1', 'content' => 'B']],
        ]);

        $changes = SitePageDiff::changes($draft, null, 'Giới thiệu', null);

        $this->assertSame(['added', 'added'], array_column($changes, 'kind'));
        $this->assertSame(['hero-1', 'rich-1'], array_column($changes, 'block_id'));
    }

    public function test_admin_envelopes_expose_the_flag_and_the_change_list(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $this->page('about', [
            'draft_version' => 2,
            'draft_data' => $this->pageData([
                ['type' => 'RichTextSection', 'props' => ['id' => 'block-1', 'title' => 'Nháp mới']],
            ]),
            'published_data' => $this->pageData([
                ['type' => 'RichTextSection', 'props' => ['id' => 'block-1', 'title' => 'Bản cũ']],
            ]),
            'published_version' => 1,
        ]);

        $this->getJson($this->adminUrl('admin/site-pages'))
            ->assertOk()
            ->assertJsonPath('data.0.has_unpublished_changes', true);

        $this->getJson($this->adminUrl('admin/site-pages/about'))
            ->assertOk()
            ->assertJsonPath('data.has_unpublished_changes', true)
            ->assertJsonPath('data.unpublished_changes.0.kind', 'modified')
            ->assertJsonPath('data.unpublished_changes.0.block_id', 'block-1')
            ->assertJsonPath('data.unpublished_changes.0.fields.0', 'title');

        $this->postJson($this->adminUrl('admin/site-pages/about/publish'), ['expected_version' => 2])
            ->assertOk()
            ->assertJsonPath('data.has_unpublished_changes', false);

        $this->getJson($this->adminUrl('admin/site-pages/about'))
            ->assertOk()
            ->assertJsonPath('data.has_unpublished_changes', false)
            ->assertJsonPath('data.unpublished_changes', []);
    }

    public function test_saving_identical_content_clears_the_unpublished_flag(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $data = $this->pageData([
            ['type' => 'RichTextSection', 'props' => ['id' => 'block-1', 'title' => 'Giữ nguyên']],
        ]);

        $this->page('about', [
            'draft_data' => $this->pageData([
                ['type' => 'RichTextSection', 'props' => ['id' => 'block-1', 'title' => 'Khác']],
            ]),
            'published_data' => $data,
        ]);

        $this->putJson($this->adminUrl('admin/site-pages/about/draft'), [
            'expected_version' => 1,
            'data' => $data,
        ])
            ->assertOk()
            ->assertJsonPath('data.has_unpublished_changes', false)
            ->assertJsonPath('data.unpublished_changes', []);
    }

    /**
     * @param  array<int, array<string, mixed>>  $content
     * @param  array<string, mixed>  $rootProps
     * @return array<string, mixed>
     */
    private function pageData(array $content, array $rootProps = []): array
    {
        return [
            'content' => $content,
            'root' => ['props' => $rootProps],
        ];
    }

    private function page(string $slug, array $overrides = []): SitePage
    {
        return SitePage::create(array_merge([
            'slug' => $slug,
            'title' => 'Giới thiệu',
            'page_type' => 'content',
            'draft_data' => $this->pageData([]),
            'published_data' => $this->pageData([]),
            'draft_version' => 1,
            'published_version' => 1,
            'published_at' => now(),
        ], $overrides));
    }
}
