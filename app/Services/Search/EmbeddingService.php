<?php

namespace App\Services\Search;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class EmbeddingService
{
    private const BREAKER_FAILURE_THRESHOLD = 3;

    private const BREAKER_COOLDOWN_SECONDS = 60;

    private const HEALTH_CACHE_SECONDS = 30;

    /**
     * @return array{available: bool, status: string, model: ?string, dimensions: ?int, error: ?string}
     */
    public function health(): array
    {
        $failed = [
            'available' => false,
            'status' => 'unavailable',
            'model' => null,
            'dimensions' => null,
            'error' => null,
        ];

        if (! $this->configured()) {
            return ['error' => 'not_configured'] + $failed;
        }

        try {
            $response = $this->client('query')->get('/health');
        } catch (Throwable $exception) {
            $this->logException('health', $exception);

            return ['error' => 'request_failed'] + $failed;
        }

        if (! $response->successful()) {
            return $this->healthFailure('http_status_'.$response->status(), $failed);
        }

        $payload = $response->json();

        if (! is_array($payload)) {
            return $this->healthFailure('invalid_json', $failed);
        }

        $model = $payload['model'] ?? null;
        $dimensions = $payload['dimensions'] ?? null;
        $details = [
            'model' => is_string($model) ? $model : null,
            'dimensions' => is_numeric($dimensions) ? (int) $dimensions : null,
        ];

        if (($payload['status'] ?? null) !== 'ok') {
            return $this->healthFailure('unhealthy_status', $details + $failed);
        }

        if ($model !== $this->model()) {
            return $this->healthFailure('model_mismatch', $details + $failed);
        }

        if (! is_numeric($dimensions) || (int) $dimensions !== $this->dimensions()) {
            return $this->healthFailure('dimensions_mismatch', $details + $failed);
        }

        return [
            'available' => true,
            'status' => 'ok',
            'model' => $this->model(),
            'dimensions' => $this->dimensions(),
            'error' => null,
        ];
    }

    public function isAvailable(): bool
    {
        if (! $this->configured() || $this->breakerIsOpen()) {
            return false;
        }

        $cacheKey = $this->healthCacheKey();
        $cached = Cache::get($cacheKey);

        if (is_bool($cached)) {
            return $cached;
        }

        $available = ($this->health()['available'] ?? false) === true;
        Cache::put($cacheKey, $available, self::HEALTH_CACHE_SECONDS);

        return $available;
    }

    /**
     * @return array<int, float>|null
     */
    public function embedQuery(string $query): ?array
    {
        $normalized = $this->normalizeQuery($query);
        $minimumLength = max(1, (int) config('semantic-search.min_length', 3));

        if ($normalized === '' || mb_strlen($normalized) < $minimumLength || ! $this->configured()) {
            return null;
        }

        $cacheKey = $this->queryCacheKey($normalized);
        $cached = $this->readCachedVector($cacheKey);

        if ($cached !== null) {
            return $cached;
        }

        if ($this->breakerIsOpen()) {
            return null;
        }

        try {
            return Cache::lock($this->queryLockKey($normalized), $this->lockSeconds())->block(
                $this->lockWaitSeconds(),
                function () use ($cacheKey, $normalized): ?array {
                    $cached = $this->readCachedVector($cacheKey);

                    if ($cached !== null) {
                        return $cached;
                    }

                    if ($this->breakerIsOpen()) {
                        return null;
                    }

                    return $this->requestAndCacheQuery($normalized, $cacheKey);
                },
            );
        } catch (LockTimeoutException) {
            return $this->readCachedVector($cacheKey);
        } catch (Throwable $exception) {
            $this->logException('query_lock', $exception);

            $cached = $this->readCachedVector($cacheKey);

            if ($cached !== null || $this->breakerIsOpen()) {
                return $cached;
            }

            return $this->requestAndCacheQuery($normalized, $cacheKey);
        }
    }

    /**
     * @return array<int, float>|null
     */
    public function embedProduct(string $title, string $content): ?array
    {
        $title = $this->normalizeQuery($title);
        $content = $this->normalizeQuery($content);

        if ($title === '' && $content === '' || ! $this->configured() || $this->breakerIsOpen()) {
            return null;
        }

        return $this->requestVector('/embed/product', [
            'title' => $title,
            'text' => $content,
        ], 'product');
    }

    /**
     * @return array<int, float>|null
     */
    private function requestAndCacheQuery(string $query, string $cacheKey): ?array
    {
        $vector = $this->requestVector('/embed/query', ['text' => $query], 'query');

        if ($vector !== null) {
            $ttl = (int) config('semantic-search.query_cache_ttl', 86400);

            if ($ttl > 0) {
                Cache::put($cacheKey, $vector, $ttl);
            }
        }

        return $vector;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<int, float>|null
     */
    private function requestVector(string $path, array $payload, string $kind): ?array
    {
        try {
            $response = $this->client($kind)->post($path, $payload);
        } catch (Throwable $exception) {
            $this->recordFailure();
            $this->logException($kind, $exception);

            return null;
        }

        if (! $response->successful()) {
            $this->recordFailure();
            $this->logFailure($kind, 'http_status_'.$response->status());

            return null;
        }

        $data = $response->json();

        if (! is_array($data)) {
            $this->recordFailure();
            $this->logFailure($kind, 'invalid_json');

            return null;
        }

        if (($data['model'] ?? null) !== $this->model()) {
            $this->recordFailure();
            $this->logFailure($kind, 'model_mismatch');

            return null;
        }

        if (array_key_exists('dimensions', $data)
            && (! is_numeric($data['dimensions']) || (int) $data['dimensions'] !== $this->dimensions())) {
            $this->recordFailure();
            $this->logFailure($kind, 'dimensions_mismatch');

            return null;
        }

        $vector = $this->validateVector($data['embedding'] ?? null);

        if ($vector === null) {
            $this->recordFailure();
            $this->logFailure($kind, 'invalid_embedding');

            return null;
        }

        $this->recordSuccess();

        return $vector;
    }

    /**
     * @param  array<string, mixed>  $failed
     * @return array{available: bool, status: string, model: ?string, dimensions: ?int, error: ?string}
     */
    private function healthFailure(string $reason, array $failed): array
    {
        $this->logFailure('health', $reason);

        return ['error' => $reason] + $failed;
    }

    private function client(string $kind): PendingRequest
    {
        $timeout = $kind === 'product'
            ? $this->positiveFloat(config('semantic-search.product_timeout', 5.0), 5.0)
            : $this->positiveFloat(config('semantic-search.query_timeout', 1.0), 1.0);

        return Http::baseUrl($this->baseUrl())
            ->acceptJson()
            ->asJson()
            ->withoutRedirecting()
            ->connectTimeout($this->positiveFloat(config('semantic-search.connect_timeout', 0.3), 0.3))
            ->timeout($timeout);
    }

    private function positiveFloat(mixed $value, float $fallback): float
    {
        if (! is_numeric($value) || (float) $value <= 0) {
            return $fallback;
        }

        return (float) $value;
    }

    private function configured(): bool
    {
        return $this->baseUrl() !== '' && $this->model() !== '' && $this->dimensions() > 0;
    }

    private function baseUrl(): string
    {
        return rtrim(trim((string) config('semantic-search.url', 'http://127.0.0.1:8100')), '/');
    }

    private function model(): string
    {
        return trim((string) config('semantic-search.model', 'embeddinggemma-300m-q4'));
    }

    private function dimensions(): int
    {
        return (int) config('semantic-search.dimensions', 768);
    }

    private function normalizeQuery(string $text): string
    {
        $collapsed = preg_replace('/[\s\x{00A0}]+/u', ' ', trim($text));

        return trim(is_string($collapsed) ? $collapsed : $text);
    }

    private function tenantKey(): string
    {
        $tenantId = function_exists('tenant') ? tenant('id') : null;

        return $tenantId === null || $tenantId === '' ? 'central' : (string) $tenantId;
    }

    private function queryCacheKey(string $query): string
    {
        return 'embedding:'.$this->tenantKey().':'.$this->modelFingerprint().':'.hash('sha256', mb_strtolower($query));
    }

    private function queryLockKey(string $query): string
    {
        return 'embedding_lock:'.$this->tenantKey().':'.$this->modelFingerprint().':'.hash('sha256', mb_strtolower($query));
    }

    private function breakerKey(): string
    {
        return 'embedding_breaker:'.$this->tenantKey().':'.sha1($this->model());
    }

    private function healthCacheKey(): string
    {
        return 'embedding_health:'.sha1($this->baseUrl().'|'.$this->model().'|'.$this->dimensions());
    }

    private function modelFingerprint(): string
    {
        return sha1($this->model().'|'.$this->dimensions());
    }

    /**
     * @return array<int, float>|null
     */
    private function readCachedVector(string $cacheKey): ?array
    {
        $cached = Cache::get($cacheKey);

        if ($cached === null) {
            return null;
        }

        $vector = $this->validateVector($cached);

        if ($vector === null) {
            Cache::forget($cacheKey);

            return null;
        }

        return $vector;
    }

    /**
     * @return array<int, float>|null
     */
    private function validateVector(mixed $value): ?array
    {
        $dimensions = $this->dimensions();

        if (! is_array($value) || ! array_is_list($value) || count($value) !== $dimensions) {
            return null;
        }

        $vector = [];

        foreach ($value as $component) {
            if (! is_int($component) && ! is_float($component)) {
                return null;
            }

            $component = (float) $component;

            if (! is_finite($component)) {
                return null;
            }

            $vector[] = $component;
        }

        return $vector;
    }

    private function breakerIsOpen(): bool
    {
        $state = Cache::get($this->breakerKey());

        if (! is_array($state)) {
            return false;
        }

        $openUntil = (int) ($state['open_until'] ?? 0);

        if ($openUntil <= 0) {
            return false;
        }

        if ($openUntil > now()->timestamp) {
            return true;
        }

        Cache::forget($this->breakerKey());

        return false;
    }

    private function recordFailure(): void
    {
        $cacheKey = $this->breakerKey();
        $state = Cache::get($cacheKey);
        $failures = (is_array($state) ? (int) ($state['failures'] ?? 0) : 0) + 1;
        $openUntil = $failures >= self::BREAKER_FAILURE_THRESHOLD
            ? now()->timestamp + self::BREAKER_COOLDOWN_SECONDS
            : 0;
        $ttl = $openUntil > 0 ? self::BREAKER_COOLDOWN_SECONDS : 3600;

        Cache::put($cacheKey, ['failures' => $failures, 'open_until' => $openUntil], $ttl);
    }

    private function recordSuccess(): void
    {
        Cache::forget($this->breakerKey());
    }

    private function lockSeconds(): int
    {
        $connect = $this->positiveFloat(config('semantic-search.connect_timeout', 0.3), 0.3);
        $timeout = $this->positiveFloat(config('semantic-search.query_timeout', 1.0), 1.0);

        return max(2, (int) ceil($connect + $timeout) + 2);
    }

    private function lockWaitSeconds(): int
    {
        $connect = $this->positiveFloat(config('semantic-search.connect_timeout', 0.3), 0.3);
        $timeout = $this->positiveFloat(config('semantic-search.query_timeout', 1.0), 1.0);

        return max(1, (int) ceil($connect + $timeout) + 1);
    }

    private function logFailure(string $kind, string $reason): void
    {
        Log::warning('Embedding service request failed.', [
            'tenant' => $this->tenantKey(),
            'kind' => $kind,
            'reason' => $reason,
        ]);
    }

    private function logException(string $kind, Throwable $exception): void
    {
        Log::warning('Embedding service request failed.', [
            'tenant' => $this->tenantKey(),
            'kind' => $kind,
            'reason' => 'exception',
            'exception' => $exception::class,
        ]);
    }
}
