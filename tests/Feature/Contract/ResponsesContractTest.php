<?php

namespace Tests\Feature\Contract;

use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\AssertsJsonShape;
use Tests\TestCase;

/**
 * Khoá hợp đồng envelope `{data, meta}` của ApiResponse.
 *
 * Test này độc lập DB: nó chỉ kiểm tra hình dạng JSON mà helper sinh ra,
 * để mọi module refactor sau đó có một chuẩn tham chiếu duy nhất.
 */
class ResponsesContractTest extends TestCase
{
    use AssertsJsonShape;

    public function test_item_wraps_the_payload_in_data(): void
    {
        $response = $this->wrap(ApiResponse::item(['enabled' => true, 'account' => null]));

        $response->assertOk();
        $this->assertEnvelope($response);
        $this->assertJsonKeys($response, ['enabled', 'account']);
        $response->assertJsonPath('data.enabled', true);
    }

    public function test_item_keeps_the_requested_status(): void
    {
        $this->wrap(ApiResponse::item(['ok' => true], 201))->assertCreated();
    }

    public function test_entity_includes_message_only_when_given(): void
    {
        $withMessage = $this->wrap(ApiResponse::entity(['id' => 1], 'Đã tạo'));
        $withMessage->assertJsonPath('message', 'Đã tạo');
        $withMessage->assertJsonPath('data.id', 1);
        $this->assertSame(['message', 'data'], array_keys($withMessage->json()));

        $withoutMessage = $this->wrap(ApiResponse::entity(['id' => 1]));
        $this->assertSame(['data'], array_keys($withoutMessage->json()));
    }

    public function test_entity_omits_empty_meta_but_keeps_extras(): void
    {
        $plain = $this->wrap(ApiResponse::entity(['id' => 1], 'ok', []));
        $this->assertArrayNotHasKey('meta', $plain->json());

        $withMeta = $this->wrap(ApiResponse::entity(['id' => 1], 'ok', ['payment_url' => 'https://pay']));
        $this->assertSame(['message', 'data', 'meta'], array_keys($withMeta->json()));
        $withMeta->assertJsonPath('meta.payment_url', 'https://pay');
    }

    public function test_collection_is_an_indexed_list(): void
    {
        $response = $this->wrap(ApiResponse::collection(collect(['a' => 1, 'b' => 2])));

        $this->assertEnvelope($response);
        // Collection của Laravel giữ key 'a'/'b'; helper phải trả list có chỉ số.
        $this->assertSame([1, 2], $response->json('data'));
    }

    public function test_collection_adds_meta_only_when_given(): void
    {
        $this->assertArrayNotHasKey('meta', $this->wrap(ApiResponse::collection([]))->json());
        $this->assertArrayHasKey('meta', $this->wrap(ApiResponse::collection([], ['total' => 0]))->json());
    }

    public function test_paginated_splits_paginator_into_data_and_meta(): void
    {
        $paginator = new LengthAwarePaginator(
            items: [['id' => 1], ['id' => 2]],
            total: 30,
            perPage: 2,
            currentPage: 2,
        );

        $response = $this->wrap(ApiResponse::paginated($paginator, ['tenant' => 'store-abc']));

        $this->assertEnvelope($response, ['current_page', 'last_page', 'per_page', 'total', 'tenant']);
        $response->assertJsonPath('data.0.id', 1);
        $response->assertJsonPath('meta.current_page', 2);
        $response->assertJsonPath('meta.per_page', 2);
        $response->assertJsonPath('meta.total', 30);
        $response->assertJsonPath('meta.last_page', 15);
        $response->assertJsonPath('meta.tenant', 'store-abc');
    }

    public function test_paginated_meta_keeps_laravel_pagination_links(): void
    {
        $paginator = new LengthAwarePaginator([['id' => 1]], 5, 1, 1, ['path' => 'http://localhost/api/items']);
        $meta = $this->wrap(ApiResponse::paginated($paginator))->json('meta');

        foreach (['current_page', 'first_page_url', 'last_page_url', 'links', 'next_page_url', 'path', 'per_page', 'prev_page_url', 'total'] as $key) {
            $this->assertArrayHasKey($key, $meta, "meta thiếu [{$key}] mà paginator gốc có.");
        }
    }

    public function test_paginated_array_matches_the_object_variant(): void
    {
        $paginator = new LengthAwarePaginator([['id' => 1]], 3, 1, 1);
        $fromObject = $this->wrap(ApiResponse::paginated($paginator))->json();
        $fromArray = $this->wrap(ApiResponse::paginatedArray($paginator->toArray()))->json();

        $this->assertSame($fromObject, $fromArray);
    }

    public function test_meta_extras_do_not_override_pagination_fields(): void
    {
        $paginator = new LengthAwarePaginator([], 7, 5, 1);
        $meta = $this->wrap(ApiResponse::paginated($paginator, ['total' => 999]))->json('meta');

        // Paginator thắng: extras không được ghi đè số liệu phân trang thật.
        $this->assertSame(7, $meta['total']);
    }

    private function wrap(JsonResponse $response): TestResponse
    {
        return TestResponse::fromBaseResponse($response);
    }
}
