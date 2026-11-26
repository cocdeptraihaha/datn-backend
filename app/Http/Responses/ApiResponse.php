<?php

namespace App\Http\Responses;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;

/**
 * Dựng envelope `{data, meta}` cho các endpoint resource.
 *
 * Bốn dạng (xem docs/refactor-conventions.md):
 *  A. list/paginated  -> { data: [...], meta: {...} }
 *  B. entity          -> { message?, data: {...}, meta?: {...} }
 *  C. singleton       -> { data: {...} }
 *  D. protocol        -> phẳng, KHÔNG dùng helper này
 *
 * Helper cố tình KHÔNG tự resolve JsonResource hay unwrap collection:
 * payload được đưa nguyên trạng vào `response()->json()`, nơi Laravel tự
 * gọi `jsonSerialize()`. Nhờ vậy `data` luôn đúng bằng payload call site
 * truyền vào, không bao giờ bị bọc thêm một tầng `{data: ...}`.
 *
 * Vì lý do đó, KHÔNG truyền `Resource::collection(...)` (AnonymousResourceCollection)
 * vào helper này — nó tự render thành `{data: [...]}` và sẽ bị lồng hai lần.
 * Dùng `Resource::collection(...)->resolve()` hoặc một mảng Resource.
 */
class ApiResponse
{
    /**
     * Dạng C — toàn bộ payload nghiệp vụ nằm trong `data`.
     */
    public static function item(mixed $payload, int $status = 200, array $headers = []): JsonResponse
    {
        return response()->json(['data' => $payload], $status, $headers);
    }

    /**
     * Dạng B — `{message?, data, meta?}`. `meta` bị bỏ khi rỗng.
     */
    public static function entity(
        mixed $payload,
        ?string $message = null,
        array $meta = [],
        int $status = 200,
        array $headers = [],
    ): JsonResponse {
        $body = ['data' => $payload];

        if ($message !== null) {
            $body = ['message' => $message] + $body;
        }

        if ($meta !== []) {
            $body['meta'] = $meta;
        }

        return response()->json($body, $status, $headers);
    }

    /**
     * Dạng A không phân trang — `{data: [...], meta?}`.
     *
     * @param  iterable<mixed>  $items
     */
    public static function collection(iterable $items, array $meta = [], int $status = 200): JsonResponse
    {
        $body = ['data' => self::listOf($items)];

        if ($meta !== []) {
            $body['meta'] = $meta;
        }

        return response()->json($body, $status);
    }

    /**
     * Dạng A có phân trang — tách paginator thành `data` và `meta`.
     *
     * Giữ nguyên mọi field paginator của Laravel trong `meta`
     * (current_page, last_page, per_page, total, links, first_page_url, ...)
     * để frontend `adminPageInfo()` đọc được mà không phải đổi.
     */
    public static function paginated(LengthAwarePaginator|Paginator $paginator, array $meta = []): JsonResponse
    {
        return self::paginatedArray($paginator->toArray(), $meta);
    }

    /**
     * Dạng A từ một mảng phân trang đã được cache.
     *
     * Cache chỉ được chứa plain array (config cache.serializable_classes là
     * allowlist 3 class), nên không thể cache Eloquent model/Resource.
     *
     * @param  array{data?: array<int, mixed>}  $paginatorArray
     */
    public static function paginatedArray(array $paginatorArray, array $meta = []): JsonResponse
    {
        $items = $paginatorArray['data'] ?? [];
        $page = Arr::except($paginatorArray, ['data']);

        return response()->json([
            'data' => $items,
            'meta' => $page + $meta,
        ]);
    }

    /**
     * Giữ nguyên Resource object (để Laravel tự serialize) nhưng chuẩn hoá
     * mọi iterable khác (Collection, generator, ...) thành array có chỉ số.
     *
     * @param  iterable<mixed>  $items
     * @return array<int, mixed>
     */
    private static function listOf(iterable $items): array
    {
        return is_array($items) ? array_values($items) : iterator_to_array($items, false);
    }
}
