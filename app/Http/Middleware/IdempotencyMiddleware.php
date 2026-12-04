<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class IdempotencyMiddleware
{
    /**
     * Bump khi hình dạng response của route được idempotency bọc thay đổi.
     *
     * Middleware cache nguyên response body trong 24h; nếu không version hoá
     * key thì sau khi đổi envelope, client gửi lại cùng Idempotency-Key sẽ
     * nhận body định dạng cũ và frontend vỡ. Version nằm trong key để bản
     * mới tự bỏ qua toàn bộ entry cũ mà không cần cache:clear khi deploy.
     *
     * 1: envelope phẳng cũ. 2: envelope {data, meta}.
     */
    public const CACHE_VERSION = 2;

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! in_array($request->method(), ['POST', 'PUT'])) {
            return $next($request);
        }

        $idempotencyKey = $request->header('Idempotency-Key');

        if (! $idempotencyKey) {
            return $next($request);
        }

        $actorId = auth()->id() ?? 'guest';
        $sessionId = $request->input('session_id') ?? $request->header('X-Cart-Session');
        $sessionScope = $sessionId === null
            ? 'no-session'
            : hash('sha256', (string) $sessionId);

        // Bind the cache key to the exact payload. Reusing a key with different
        // buyer details, or re-confirming a repriced quote (new token), is a
        // different submission and must reach the controller instead of being
        // short-circuited by a cached earlier body.
        $payloadScope = hash('sha256', (string) json_encode($request->all()));

        $cacheKey = 'idempotency:v'.self::CACHE_VERSION.':'.tenant('id').':'.$actorId.':'.$sessionScope.':'.$idempotencyKey.':'.$payloadScope;

        if (Cache::has($cacheKey)) {
            $cachedResponse = Cache::get($cacheKey);

            return response(
                $cachedResponse['content'],
                $cachedResponse['status'],
                $cachedResponse['headers']
            );
        }

        $lock = Cache::lock('lock_'.$cacheKey, 10);

        if (! $lock->get()) {
            return response('Request is processing', 409);
        }

        try {
            /** @var Response $response */
            $response = $next($request);

            // Optional: only cache successful responses (2xx) to avoid caching validation errors
            // But some systems cache all responses so the same error is returned.
            // I will cache if status code is < 500 so that 400 Bad Request / 422 Validation errors are also idempotent.
            if ($response->getStatusCode() < 500) {
                $responseData = [
                    'content' => $response->getContent(),
                    'status' => $response->getStatusCode(),
                    'headers' => $response->headers->all(),
                ];

                // TTL 24 hours (86400 seconds)
                Cache::put($cacheKey, $responseData, 86400);
            }

            return $response;
        } finally {
            $lock->release();
        }
    }
}
