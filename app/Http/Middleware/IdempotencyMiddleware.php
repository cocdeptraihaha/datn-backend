<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class IdempotencyMiddleware
{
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

            if ($response->getStatusCode() < 500) {
                $responseData = [
                    'content' => $response->getContent(),
                    'status' => $response->getStatusCode(),
                    'headers' => $response->headers->all(),
                ];

                Cache::put($cacheKey, $responseData, 86400);
            }

            return $response;
        } finally {
            $lock->release();
        }
    }
}
