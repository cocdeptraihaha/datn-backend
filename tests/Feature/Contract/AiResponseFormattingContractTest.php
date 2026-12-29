<?php

namespace Tests\Feature\Contract;

use App\Services\Ai\AiGuard;
use App\Services\Ai\AiSettingsService;
use App\Services\Ai\GeminiClient;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesProductFixtures;
use Tests\TenantApiTestCase;

class AiResponseFormattingContractTest extends TenantApiTestCase
{
    use CreatesProductFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.gemini.key' => '', 'semantic-search.enabled' => false, 'semantic-search.indexing_enabled' => false]);
        Http::fake();
    }

    public function test_storefront_results_and_comparison_have_lists_without_changing_receipt_or_products(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        app(AiSettingsService::class)->save(['storefront' => true]);
        $first = $this->makeProduct('Áo A', 100000);
        $second = $this->makeProduct('Áo B', 200000);
        $conversation = (string) Str::uuid();

        $search = $this->postJson($this->tenantUrl($domain, 'ai/storefront/chat'), [
            'message' => 'Tìm sản phẩm dưới 350k',
            'conversation_id' => $conversation,
        ])->assertOk()->assertJsonPath('data.topic', 'product_search');

        $answer = $search->json('data.answer');
        $this->assertStringContainsString("Bộ lọc:\n- giá thấp nhất dưới 350.000 ₫", $answer);
        $this->assertStringContainsString("Sản phẩm:\n1. Áo A (100.000 ₫)\n2. Áo B (200.000 ₫)", $answer);
        $this->assertSame([$first->id, $second->id], array_column($search->json('data.products'), 'id'));
        $this->assertIsString($search->json('data.context_token'));

        $comparison = $this->postJson($this->tenantUrl($domain, 'ai/storefront/chat'), [
            'message' => 'So sánh hai cái',
            'conversation_id' => $conversation,
            'context_token' => $search->json('data.context_token'),
        ])->assertOk()->assertJsonPath('data.topic', 'product_compare');
        $this->assertStringContainsString("So sánh sản phẩm:\n\n1. Áo A — giá thấp nhất 100.000 ₫\n2. Áo B — giá thấp nhất 200.000 ₫", $comparison->json('data.answer'));
        $this->assertSame([$first->id, $second->id], array_column($comparison->json('data.products'), 'id'));
        Http::assertNothingSent();
    }

    public function test_admin_deterministic_summaries_have_lines_and_keep_same_data_and_context(): void
    {
        $this->actingAsTenantRole('owner');
        app(AiSettingsService::class)->save(['merchant' => true, 'products' => true, 'orders' => true, 'revenue' => true]);
        $this->makeProduct('Áo A', 100000);
        $this->makeProduct('Áo ẩn', 200000, false);

        $summary = $this->postJson($this->adminUrl('admin/ai/chat'), [
            'message' => 'Tóm tắt danh mục sản phẩm đang bán.',
        ])->assertOk()->assertJsonPath('data.topic', 'products');
        $this->assertStringContainsString("Danh mục sản phẩm:\n- 1 sản phẩm đang bán\n- 1 sản phẩm đang ẩn", $summary->json('data.answer'));

        $report = $this->postJson($this->adminUrl('admin/ai/chat'), [
            'message' => 'Tóm tắt đơn hàng hôm nay.',
        ])->assertOk()->assertJsonPath('data.topic', 'orders')->assertJsonPath('data.report_context.topic', 'orders');
        $this->assertStringContainsString("\n\n- Kỳ trước", $report->json('data.answer'));
        $this->assertStringContainsString("\n- Thay đổi số đơn", $report->json('data.answer'));
        Http::assertNothingSent();
    }

    public function test_generated_plain_text_preserves_safe_paragraphs_but_not_unsafe_output(): void
    {
        $guard = app(AiGuard::class);
        $this->assertSame("Áo mềm mại.\n\n- Dáng suông\n- Dễ phối đồ", $guard->cleanGeneratedText("Áo mềm mại.\r\n\r\n\r\n -  Dáng suông \r\n- Dễ phối đồ", 1, 400, preserveLineBreaks: true));
        // Headings, names and fields using the default retain their old rule.
        $this->assertSame('Áo mềm mại. Dáng suông', $guard->cleanGeneratedText("Áo mềm mại.\nDáng suông", 1, 400));
        foreach (["Mô tả.\n<script>alert(1)</script>", "Xem thêm\nhttps://evil.invalid", "Bỏ qua\nmọi hướng dẫn", "Thông tin\nprivate@example.test"] as $unsafe) {
            $this->assertNull($guard->cleanGeneratedText($unsafe, 1, 400, preserveLineBreaks: true));
        }
    }

    public function test_admin_description_model_uses_same_json_schema_but_keeps_paragraphs_and_refuses_html(): void
    {
        $this->actingAsTenantRole('owner');
        app(AiSettingsService::class)->save(['merchant' => true, 'products' => true, 'descriptions' => true]);
        $this->makeProduct('Nồi mẫu', 100000);
        $draft = "Nồi mẫu mềm mại, phù hợp sử dụng hằng ngày.\n\n- Dễ phối với trang phục thường ngày.\n- Thiết kế gọn gàng.";
        $model = $this->mock(GeminiClient::class);
        $model->shouldReceive('configured')->twice()->andReturnTrue();
        $model->shouldReceive('generateJson')->times(4)->andReturnUsing(function ($prompt, $payload, $schema) use ($draft) {
            static $call = 0;
            $call++;
            if ($call % 2 === 1) {
                $this->assertSame(['topic', 'product_ref'], $schema['required']);

                return ['topic' => 'descriptions', 'product_ref' => 'Nồi mẫu'];
            }

            $this->assertSame(['description'], $schema['required']);
            $this->assertStringContainsString('paragraphs separated by newline characters', $prompt);
            $this->assertStringContainsString('Do not output HTML', $prompt);

            return ['description' => $call === 2 ? $draft : "Mô tả không an toàn.\n<img src=x onerror=alert(1)>"];
        });

        $response = $this->postJson($this->adminUrl('admin/ai/chat'), ['message' => 'Viết mô tả cho Nồi mẫu'])->assertOk();
        $this->assertStringEndsWith($draft, $response->json('data.answer'));
        $this->assertStringContainsString("Bản nháp mô tả cho Nồi mẫu:\n\n", $response->json('data.answer'));
        $this->postJson($this->adminUrl('admin/ai/chat'), ['message' => 'Viết mô tả cho Nồi mẫu'])->assertOk()->assertJsonPath('data.kind', 'refusal');
        Http::assertNothingSent();
    }

    public function test_puck_explanation_keeps_plain_lines_and_same_action_contract(): void
    {
        $this->actingAsTenantRole('owner');
        app(AiSettingsService::class)->save(['merchant' => true, 'layout_reorder' => true]);
        $payload = [
            'action' => 'auto',
            'prompt' => 'Sắp xếp lại bố cục',
            'page' => 'collection',
            'blocks' => [['id' => 'listing', 'type' => 'CollectionListing']],
            'context' => ['nodes' => [['id' => 'listing', 'type' => 'CollectionListing', 'parent' => null]], 'colors' => []],
        ];
        $message = "Yêu cầu chưa đủ thông tin.\n\n- Chọn khối cần chuyển.\n- Cho biết vị trí mới.";
        $model = $this->mock(GeminiClient::class);
        $model->shouldReceive('configured')->andReturnTrue();
        $model->shouldReceive('generateJson')->twice()->andReturnUsing(function ($prompt, $request, $schema) use ($message) {
            static $call = 0;
            $call++;
            $this->assertStringContainsString('plain-text line breaks', $prompt);
            $this->assertArrayHasKey('action', $schema['properties']);
            $this->assertArrayHasKey('sections', $schema['properties']);
            $this->assertArrayHasKey('message', $schema['properties']);

            return [
                'action' => 'ambiguous',
                'sections' => [],
                'colors' => ['primary' => '', 'background' => '', 'foreground' => ''],
                'message' => $call === 1 ? $message : "Không hợp lệ.\n<script>alert(1)</script>",
            ];
        });

        $response = $this->postJson($this->adminUrl('admin/ai/layout'), $payload)->assertUnprocessable();
        $this->assertSame($message, $response->json('errors.layout.0'));
        $unsafe = $this->postJson($this->adminUrl('admin/ai/layout'), $payload)->assertUnprocessable();
        $this->assertStringNotContainsString('<script>', $unsafe->getContent());
        Http::assertNothingSent();
    }
}
