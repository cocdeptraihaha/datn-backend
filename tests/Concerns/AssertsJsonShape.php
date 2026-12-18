<?php

namespace Tests\Concerns;

use Illuminate\Testing\TestResponse;

trait AssertsJsonShape
{
    /**
     * Khẳng định JSON tại `$path` có đúng bộ key `$expected` (không hơn, không kém).
     *
     * @param  array<int, string>  $expected  danh sách key ở tầng đầu của object
     */
    protected function assertJsonKeys(TestResponse $response, array $expected, string $path = 'data'): void
    {
        $node = $response->json($path);

        $this->assertIsArray($node, "JSON path [{$path}] phải là array/object.");
        $this->assertSame(
            $this->sorted($expected),
            $this->sorted(array_map('strval', array_keys($node))),
            "Key của [{$path}] không khớp.",
        );
    }

    /**
     * Khẳng định JSON tại `$path` có đủ các key bắt buộc `$keys` (cho phép key thừa/nullable).
     *
     * @param  array<int, string>  $keys
     */
    protected function assertRequiredJsonKeys(TestResponse $response, array $keys, string $path = 'data'): void
    {
        $node = $response->json($path);

        $this->assertIsArray($node, "JSON path [{$path}] phải là array/object.");

        foreach ($keys as $key) {
            $this->assertArrayHasKey($key, $node, "JSON path [{$path}] thiếu key [{$key}].");
        }
    }

    /**
     * Khẳng định mọi item trong list tại `$path` có cùng bộ key `$expected`.
     *
     * @param  array<int, string>  $expected
     */
    protected function assertJsonListKeys(TestResponse $response, array $expected, string $path = 'data'): void
    {
        $items = $response->json($path);

        $this->assertIsArray($items, "JSON path [{$path}] phải là array.");
        $this->assertNotEmpty($items, "JSON path [{$path}] không được rỗng để kiểm tra shape.");

        $want = $this->sorted($expected);

        foreach ($items as $index => $item) {
            $this->assertIsArray($item, "Item [{$path}.{$index}] phải là array/object.");
            $this->assertSame(
                $want,
                $this->sorted(array_map('strval', array_keys($item))),
                "Key của [{$path}.{$index}] không khớp.",
            );
        }
    }

    /**
     * Khẳng định envelope chuẩn: chỉ có `data` hoặc `data` + `meta`,
     * và `meta` (nếu có) chứa các key bắt buộc.
     *
     * @param  array<int, string>  $metaKeys
     */
    protected function assertEnvelope(TestResponse $response, array $metaKeys = []): void
    {
        $body = $response->json();

        $this->assertIsArray($body, 'Response body phải là JSON object.');
        $this->assertArrayHasKey('data', $body);

        $allowed = ['data', 'meta', 'message', 'code'];
        $this->assertSame(
            [],
            array_values(array_diff(array_keys($body), $allowed)),
            'Envelope chỉ được chứa data/meta/message/code.',
        );

        if ($metaKeys !== []) {
            $this->assertArrayHasKey('meta', $body, 'Response phải có meta.');
            foreach ($metaKeys as $key) {
                $this->assertArrayHasKey($key, $body['meta'], "meta thiếu key [{$key}].");
            }
        }
    }

    /**
     * @param  array<int, string>  $values
     * @return array<int, string>
     */
    private function sorted(array $values): array
    {
        sort($values);

        return $values;
    }
}
