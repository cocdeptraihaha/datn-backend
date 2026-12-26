<?php

namespace App\Services\Ai;

use App\Exceptions\AiUnavailableException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

class GeminiClient
{
    public const MODEL = 'gemini-3.5-flash-lite';

    public const SHARED_SYSTEM_INSTRUCTION = 'Write all user-facing Vietnamese text in natural, correctly spelled Vietnamese with full UTF-8 diacritics, even if the input has no accents. Check spelling and grammar before responding. Preserve brand names, product identifiers, SKUs, JSON keys, enum values, search terms, IDs and hex colors exactly as required by the task.';

    private const ENDPOINT = 'https://generativelanguage.googleapis.com/v1beta/models/'.self::MODEL.':generateContent';

    private const UNKNOWN_GOOGLE_ERROR_STATUS = 'UNKNOWN';

    private const GOOGLE_ERROR_STATUSES = [
        'CANCELLED',
        'UNKNOWN',
        'INVALID_ARGUMENT',
        'DEADLINE_EXCEEDED',
        'NOT_FOUND',
        'ALREADY_EXISTS',
        'PERMISSION_DENIED',
        'RESOURCE_EXHAUSTED',
        'FAILED_PRECONDITION',
        'ABORTED',
        'OUT_OF_RANGE',
        'UNIMPLEMENTED',
        'INTERNAL',
        'UNAVAILABLE',
        'DATA_LOSS',
        'UNAUTHENTICATED',
    ];

    public function configured(): bool
    {
        return trim((string) config('services.gemini.key', '')) !== '';
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $payload
     * @param  array<int, array<string, mixed>>  $inlineMedia  Optional media descriptors validated before creating provider parts.
     * @return array<string, mixed>|null
     *
     * @throws AiUnavailableException
     */
    public function generateJson(
        string $systemInstruction,
        array $payload,
        array $schema,
        ?int $maxOutputTokens = 512,
        float $temperature = 0.0,
        ?float $timeoutSeconds = null,
        array $inlineMedia = [],
    ): ?array {
        $key = trim((string) config('services.gemini.key', ''));

        if ($key === '') {
            throw new AiUnavailableException;
        }

        $this->reserveGlobalDailyCall();

        $timeout = max(1.0, $timeoutSeconds ?? (float) config('services.gemini.timeout', 15));
        $connectTimeout = max(0.5, (float) config('services.gemini.connect_timeout', 5));

        $parts = [[
            'text' => (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
        ]];

        foreach ($inlineMedia as $media) {
            $mimeType = $media['mime_type'] ?? null;
            $data = $media['data'] ?? null;

            if (! is_string($mimeType) || $mimeType === '' || ! is_string($data) || $data === '') {
                continue;
            }

            $mediaId = $media['media_id'] ?? null;

            if (is_int($mediaId) && $mediaId > 0) {
                $parts[] = ['text' => 'media_id: '.$mediaId];
            }

            $parts[] = [
                'inlineData' => [
                    'mimeType' => $mimeType,
                    'data' => base64_encode($data),
                ],
            ];
        }

        try {
            $response = Http::withHeaders(['x-goog-api-key' => $key])
                ->acceptJson()
                ->asJson()
                ->withoutRedirecting()
                ->connectTimeout($connectTimeout)
                ->timeout($timeout)
                ->post(self::ENDPOINT, [
                    'systemInstruction' => [
                        'parts' => [['text' => $systemInstruction."\n\n".self::SHARED_SYSTEM_INSTRUCTION]],
                    ],
                    'contents' => [[
                        'role' => 'user',
                        'parts' => $parts,
                    ]],
                    'generationConfig' => array_merge(
                        [
                            'responseMimeType' => 'application/json',
                            'responseJsonSchema' => $schema,
                        ],
                        $maxOutputTokens !== null ? ['maxOutputTokens' => $maxOutputTokens] : [],
                        ['temperature' => $temperature],
                    ),
                ]);
        } catch (Throwable) {
            throw new AiUnavailableException;
        }

        if (! $response->successful()) {
            Log::warning('Gemini upstream returned a non-success response.', [
                'http_status' => $response->status(),
                'google_status' => $this->googleErrorStatus($response),
            ]);

            throw new AiUnavailableException;
        }

        $text = $response->json('candidates.0.content.parts.0.text');

        if (! is_string($text) || trim($text) === '') {
            return null;
        }

        try {
            $decoded = json_decode($text, true, 32, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    private function googleErrorStatus(Response $response): string
    {
        $status = $response->json('error.status');

        return is_string($status) && in_array($status, self::GOOGLE_ERROR_STATUSES, true)
            ? $status
            : self::UNKNOWN_GOOGLE_ERROR_STATUS;
    }

    /**
     * Hard budget guard: reserve one outbound Gemini call in a single global daily
     * counter shared by all shops and endpoints. Exceeding the cap fails closed
     * before any HTTP request is made.
     *
     * @throws AiUnavailableException
     */
    private function reserveGlobalDailyCall(): void
    {
        $limit = (int) config('services.gemini.daily_limit', 100);

        if ($limit <= 0) {
            throw new AiUnavailableException;
        }

        $bucket = 'ai-gemini:global:daily:'.now()->toDateString();
        $attempts = RateLimiter::hit($bucket, 86400);

        if ($attempts > $limit) {
            throw new AiUnavailableException;
        }
    }
}
