<?php

namespace Tests\Feature\Contract;

use App\Models\SitePage;
use App\Models\User;
use App\Services\Ai\AiLayoutCatalog;
use App\Services\Ai\AiLayoutService;
use App\Services\Ai\AiSettingsService;
use App\Services\Ai\GeminiClient;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TenantApiTestCase;

class AiPuckTreeContractTest extends TenantApiTestCase
{
    private function enable(): void
    {
        $this->actingAsTenantRole('owner');
        app(AiSettingsService::class)->save(['merchant' => true, 'layout_reorder' => true]);
        Http::preventStrayRequests();
    }

    private function payload(): array
    {
        return [
            'action' => 'auto',
            'prompt' => 'Sắp xếp lại các khối trong bố cục',
            'page' => 'collection',
            'blocks' => [
                ['id' => 'grid', 'type' => 'GridSection'],
                ['id' => 'listing', 'type' => 'CollectionListing'],
                // An existing legacy detail-only block stays intact, but is not offered in the catalog.
                ['id' => 'old-heading', 'type' => 'ProductHeading'],
            ],
            'context' => [
                'nodes' => [
                    ['id' => 'grid', 'type' => 'GridSection', 'parent' => null, 'preset' => 'halves'],
                    ['id' => 'text-a', 'type' => 'RichTextSection', 'parent' => 0, 'slot' => 'column1', 'title' => 'Thông tin', 'headingLevel' => 'h3', 'headingSize' => 'lg'],
                    ['id' => 'text-b', 'type' => 'ImageSection', 'parent' => 0, 'slot' => 'column1'],
                    ['id' => 'catalog', 'type' => 'CategoryGrid', 'parent' => 0, 'slot' => 'column2'],
                    ['id' => 'listing', 'type' => 'CollectionListing', 'parent' => null],
                    ['id' => 'old-heading', 'type' => 'ProductHeading', 'parent' => null],
                    ['id' => 'zone-a', 'type' => 'IconCard', 'parent' => null, 'slot' => 'legacy-zone-1'],
                ],
                'colors' => ['primary' => '#123456'],
            ],
        ];
    }

    private function layoutResponse(array $order): array
    {
        $types = array_column($this->payload()['context']['nodes'], 'type', 'id');

        return [
            'action' => 'reorder',
            'sections' => array_map(static fn (string $id): array => [
                'id' => $id, 'type' => $types[$id] ?? 'RichTextSection', 'title' => '', 'subtitle' => '', 'cta' => '',
            ], $order),
            'colors' => ['primary' => '', 'background' => '', 'foreground' => ''],
        ];
    }

    public function test_layout_receives_full_page_catalog_and_tree_then_reorders_only_siblings_without_saving(): void
    {
        $this->enable();
        $before = SitePage::count();
        $payload = $this->payload();
        $order = ['listing', 'grid', 'text-b', 'text-a', 'catalog', 'old-heading', 'zone-a'];
        $model = $this->mock(GeminiClient::class);
        $model->shouldReceive('configured')->andReturnTrue();
        $model->shouldReceive('generateJson')->once()->andReturnUsing(function ($prompt, $request, $schema) use ($payload, $order) {
            $this->assertStringContainsString('full_tree_reorder is true', $prompt);
            $this->assertTrue($request['full_tree_reorder']);
            $this->assertSame(array_column($payload['context']['nodes'], 'id'), array_column($request['context']['nodes'], 'id'));
            $this->assertSame('h3', $request['context']['nodes'][1]['headingLevel']);
            $this->assertArrayHasKey('CollectionListing', $request['available_block_catalog']);
            $this->assertArrayHasKey('StorySection', $request['available_block_catalog']);
            $this->assertArrayHasKey('GridSection', $request['available_block_catalog']);
            $this->assertArrayNotHasKey('ProductHeading', $request['available_block_catalog']);
            $this->assertArrayNotHasKey('ProductPurchase', $request['available_block_catalog']);
            $this->assertArrayHasKey('ProductHeading', $request['block_types']); // legacy metadata preserved
            $this->assertFalse($request['available_block_catalog']['RichTextSection']['ai_create']);
            $this->assertFalse($request['available_block_catalog']['RichTextSection']['ai_copy']);
            $this->assertSame([], $request['allowed_new_types']);
            $this->assertSame([], $request['allowed_copy_types']);
            $this->assertContains('ImageSection', $schema['properties']['sections']['items']['properties']['type']['enum']);

            return $this->layoutResponse($order);
        });

        $response = $this->postJson($this->adminUrl('admin/ai/layout'), $payload)->assertOk();
        $this->assertSame($order, array_column($response->json('data.sections'), 'id'));
        $this->assertSame($before, SitePage::count());
    }

    public function test_unsafe_tree_permutations_fail_closed(): void
    {
        $this->enable();
        $model = $this->mock(GeminiClient::class);
        $model->shouldReceive('configured')->andReturnTrue();
        $model->shouldReceive('generateJson')->times(3)->andReturn(
            $this->layoutResponse(['listing', 'grid', 'catalog', 'text-b', 'text-a', 'old-heading', 'zone-a']),
            $this->layoutResponse(['listing', 'grid', 'text-b', 'text-b', 'catalog', 'old-heading', 'zone-a']),
            $this->layoutResponse(['listing', 'grid', 'text-b', 'catalog', 'old-heading', 'zone-a']),
        );

        for ($i = 0; $i < 3; $i++) {
            $this->postJson($this->adminUrl('admin/ai/layout'), $this->payload())->assertUnprocessable();
        }
    }

    public function test_invalid_tree_and_membership_rejected_before_model_call(): void
    {
        $this->enable();
        $model = $this->mock(GeminiClient::class);
        $model->shouldNotReceive('generateJson');
        $payload = $this->payload();
        $payload['context']['nodes'][1]['id'] = 'grid';
        $this->postJson($this->adminUrl('admin/ai/layout'), $payload)->assertUnprocessable();

        $payload = $this->payload();
        $payload['context']['nodes'][1]['slot'] = 'unknown';
        $this->postJson($this->adminUrl('admin/ai/layout'), $payload)->assertUnprocessable();

        $payload = $this->payload();
        unset($payload['context']['nodes'][1]['id']);
        $this->postJson($this->adminUrl('admin/ai/layout'), $payload)->assertUnprocessable();

        Sanctum::actingAs(User::factory()->create());
        $this->postJson($this->adminUrl('admin/ai/layout'), $this->payload())->assertForbidden();
    }

    public function test_legacy_root_only_client_remains_compatible(): void
    {
        $this->enable();
        $payload = $this->payload();
        foreach ($payload['context']['nodes'] as &$node) {
            unset($node['id']);
        }
        unset($node);

        $model = $this->mock(GeminiClient::class);
        $model->shouldReceive('configured')->andReturnTrue();
        $model->shouldReceive('generateJson')->once()->andReturnUsing(function ($prompt, $request) {
            $this->assertFalse($request['full_tree_reorder']);

            return $this->layoutResponse(['listing', 'grid', 'old-heading']);
        });

        $this->postJson($this->adminUrl('admin/ai/layout'), $payload)
            ->assertOk()
            ->assertJsonPath('data.sections.0.id', 'listing')
            ->assertJsonCount(3, 'data.sections');
    }

    public function test_ai_cannot_insert_new_product_only_block_on_collection_page(): void
    {
        $this->enable();
        app(AiSettingsService::class)->save(['merchant' => true, 'layout_create' => true]);

        $catalog = $this->mock(AiLayoutCatalog::class);
        $catalog->shouldReceive('build')->once()->andReturn([
            'products' => [], 'categories' => [], 'media' => [],
            'category_slugs' => [], 'media_ids' => [], 'response_media' => [], 'thumbnails' => [],
        ]);
        $model = $this->mock(GeminiClient::class);
        $model->shouldReceive('configured')->andReturnTrue();
        $model->shouldReceive('generateJson')->once()->andReturnUsing(function ($prompt, $request) {
            $this->assertNotContains('ProductHeading', $request['allowed_new_types']);
            $this->assertArrayNotHasKey('ProductHeading', $request['available_block_catalog']);
            $sections = $this->layoutResponse(['grid', 'listing', 'old-heading'])['sections'];
            $sections[] = ['id' => '', 'type' => 'ProductHeading', 'title' => '', 'subtitle' => '', 'cta' => ''];

            return ['action' => 'create', 'sections' => $sections, 'colors' => ['primary' => '', 'background' => '', 'foreground' => '']];
        });

        $this->postJson($this->adminUrl('admin/ai/layout'), $this->payload())->assertUnprocessable();
    }

    public function test_global_color_action_is_home_only_and_preserves_existing_permissions(): void
    {
        $this->enable();
        app(AiSettingsService::class)->save(['merchant' => true, 'layout_colors' => true]);
        $model = $this->mock(GeminiClient::class);
        $model->shouldReceive('configured')->once()->andReturnTrue();
        $model->shouldReceive('generateJson')->once()->andReturnUsing(function ($prompt, $request) {
            $this->assertSame('home', $request['page']);
            $this->assertSame('home', $request['global_theme_page']);
            $this->assertSame(['colors'], $request['allowed_actions']);

            return ['action' => 'colors', 'sections' => [], 'colors' => [
                'primary' => '#225544', 'background' => '#FFFFFF', 'foreground' => '#112233',
            ]];
        });

        foreach (['collection', 'product', 'custom'] as $page) {
            $payload = [
                'action' => 'colors', 'prompt' => 'Đổi bảng màu', 'page' => $page, 'blocks' => [],
            ];
            $this->postJson($this->adminUrl('admin/ai/layout'), $payload)->assertUnprocessable();
            $payload['action'] = 'auto';
            $payload['context'] = ['nodes' => [], 'colors' => []];
            $this->postJson($this->adminUrl('admin/ai/layout'), $payload)->assertUnprocessable();
        }

        $this->postJson($this->adminUrl('admin/ai/layout'), [
            'action' => 'colors', 'prompt' => 'Đổi bảng màu', 'page' => 'home', 'blocks' => [],
        ])->assertOk()->assertJsonPath('data.colors.primary', '#225544');
    }

    public function test_catalog_is_scoped_to_page(): void
    {
        $this->assertContains('ProductHeading', AiLayoutService::availableTypesForPage('product'));
        $this->assertNotContains('CollectionListing', AiLayoutService::availableTypesForPage('product'));
        $this->assertContains('CollectionListing', AiLayoutService::availableTypesForPage('collection'));
        foreach (['home', 'custom'] as $page) {
            $this->assertNotContains('ProductHeading', AiLayoutService::availableTypesForPage($page));
            $this->assertNotContains('CollectionListing', AiLayoutService::availableTypesForPage($page));
            $this->assertContains('RichTextSection', AiLayoutService::availableTypesForPage($page));
        }
    }
}
