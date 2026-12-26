<?php

namespace App\Services\Fashion;

use App\Services\SitePage\SitePageService;
use RuntimeException;

class FashionStorefrontTemplate
{
    public const FILE_NAME = 'storefront.json';

    private const MEDIA_FIELDS = ['image', 'iconImage', 'desktopImage', 'mobileImage', 'photo', 'avatar'];

    private const MEDIA_LIST_FIELDS = ['images'];

    private const PORTABLE_KEYS = ['mediaPath', 'catalogPath', 'relative', 'path', 'url', 'src', 'mediaKey', 'filePath', 'filename'];

    /**
     * Validate a Puck published_data payload and normalize media references to catalog paths.
     *
     * @param  array<array-key, mixed>  $data  Decoded JSON; lists and unsupported object keys are rejected.
     * @param  array<string, array<string, mixed>>  $files
     * @return array<string, mixed>
     */
    public function normalize(array $data, array $files): array
    {
        if ($data === [] || array_is_list($data)) {
            throw new RuntimeException('Template must be a JSON object.');
        }

        $unknown = array_diff(array_keys($data), ['content', 'root', 'zones']);

        if ($unknown !== []) {
            throw new RuntimeException('Template may contain only root, content and zones.');
        }

        if (! array_key_exists('root', $data) || ! array_key_exists('content', $data)) {
            throw new RuntimeException('Template must contain root and content.');
        }

        if (! $this->isObjectArray($data['root']) || ! $this->isObjectArray($data['root']['props'] ?? null)) {
            throw new RuntimeException('Template [root] must be an object with a props object.');
        }

        if (! is_array($data['content']) || ! array_is_list($data['content'])) {
            throw new RuntimeException('Template [content] must be an array of blocks.');
        }

        $zones = $data['zones'] ?? [];

        if (! is_array($zones)) {
            throw new RuntimeException('Template [zones] must be an object.');
        }

        if ($zones !== [] && array_is_list($zones)) {
            throw new RuntimeException('Template [zones] must be an object.');
        }

        foreach ($zones as $zone => $blocks) {
            if (! is_string($zone) || ! is_array($blocks) || ! array_is_list($blocks)) {
                throw new RuntimeException('Template zones must map zone names to block arrays.');
            }
        }

        $normalized = [
            'root' => $this->normalizeNode($data['root'], $files, 'root'),
            'content' => $this->normalizeNode($data['content'], $files, 'content'),
            'zones' => $this->normalizeNode($zones, $files, 'zones'),
        ];

        $encoded = json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($encoded === false || strlen($encoded) > SitePageService::MAX_PAYLOAD_BYTES) {
            throw new RuntimeException('Template exceeds the maximum Puck payload size.');
        }

        if ($this->depth($normalized) > SitePageService::MAX_DEPTH) {
            throw new RuntimeException('Template exceeds the maximum Puck nesting depth.');
        }

        if ($this->blockCount($normalized) > SitePageService::MAX_BLOCKS) {
            throw new RuntimeException('Template exceeds the maximum Puck block count.');
        }

        return $normalized;
    }

    /**
     * Replace normalized catalog media references with tenant media IDs resolved during import.
     *
     * @param  array<string, mixed>  $normalized
     * @param  callable(string, string): array<string, mixed>  $resolveMedia  Import callback; the tenant media ID is validated.
     * @return array<string, mixed>
     */
    public function finalize(array $normalized, callable $resolveMedia): array
    {
        return $this->finalizeNode($normalized, $resolveMedia);
    }

    /**
     * @param  array<string, array<string, mixed>>  $files
     */
    private function normalizeNode(mixed $value, array $files, string $label): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $normalized = [];

        foreach ($value as $key => $item) {
            $path = $label.'.'.(is_int($key) ? (string) $key : $key);

            if ($key === 'mediaId' && is_int($item)) {
                throw new RuntimeException("{$path} must not contain a hardcoded mediaId.");
            }

            if (is_string($key) && in_array($key, self::MEDIA_FIELDS, true)) {
                $normalized[$key] = $this->normalizeMediaValue($item, $files, $path);

                continue;
            }

            if (is_string($key) && in_array($key, self::MEDIA_LIST_FIELDS, true)) {
                if ($item === null) {
                    $normalized[$key] = null;

                    continue;
                }

                if (! is_array($item) || ! array_is_list($item)) {
                    throw new RuntimeException("{$path} must be an array of media references.");
                }

                $list = [];

                foreach ($item as $index => $entry) {
                    $list[] = $this->normalizeMediaValue($entry, $files, $path.'['.$index.']');
                }

                $normalized[$key] = $list;

                continue;
            }

            if ($key === 'mediaId') {
                throw new RuntimeException("{$path} must not contain a hardcoded mediaId.");
            }

            $normalized[$key] = $this->normalizeNode($item, $files, $path);
        }

        return $normalized;
    }

    /**
     * @param  array<string, array<string, mixed>>  $files
     * @return array{mediaPath: string, alt: string}|null
     */
    private function normalizeMediaValue(mixed $value, array $files, string $label): ?array
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            return [
                'mediaPath' => $this->resolveCatalogPath($value, $files, $label),
                'alt' => '',
            ];
        }

        if (! is_array($value) || array_is_list($value)) {
            throw new RuntimeException("{$label} must be null, a catalog image path or a media reference object.");
        }

        $alt = $value['alt'] ?? null;

        if ($alt === null && is_array($value['media'] ?? null) && is_string($value['media']['alt_text'] ?? null)) {
            $alt = $value['media']['alt_text'];
        }

        if ($alt !== null && ! is_string($alt)) {
            throw new RuntimeException("{$label}.alt must be a string or null.");
        }

        $token = $this->portableToken($value);

        if ($token === null) {
            throw new RuntimeException(
                "{$label} must reference a catalog file by relative path or URL; a numeric mediaId is not allowed."
            );
        }

        return [
            'mediaPath' => $this->resolveCatalogPath($token, $files, $label),
            'alt' => $alt ?? '',
        ];
    }

    /**
     * @param  array<string, mixed>  $value
     */
    private function portableToken(array $value): ?string
    {
        foreach (self::PORTABLE_KEYS as $key) {
            if (array_key_exists($key, $value) && is_string($value[$key]) && trim($value[$key]) !== '') {
                return trim($value[$key]);
            }
        }

        if (array_key_exists('mediaId', $value) && is_string($value['mediaId']) && trim($value['mediaId']) !== '') {
            return trim($value['mediaId']);
        }

        $media = $value['media'] ?? null;

        if (is_string($media) && trim($media) !== '') {
            return trim($media);
        }

        if (is_array($media)) {
            foreach (self::PORTABLE_KEYS as $key) {
                if (array_key_exists($key, $media) && is_string($media[$key]) && trim($media[$key]) !== '') {
                    return trim($media[$key]);
                }
            }

            if (array_key_exists('mediaId', $media) && is_string($media['mediaId']) && trim($media['mediaId']) !== '') {
                return trim($media['mediaId']);
            }
        }

        return null;
    }

    /**
     * @param  array<string, array<string, mixed>>  $files
     */
    private function resolveCatalogPath(string $token, array $files, string $label): string
    {
        $token = trim($token);

        if ($token === '') {
            throw new RuntimeException("{$label} references an empty catalog path.");
        }

        if (preg_match('/^(?:\{\{|\$\{)\s*(?:media|asset|catalog):?\s*(.+?)\s*(?:\}\}|\})\s*$/i', $token, $matches) === 1) {
            $token = trim($matches[1]);
        } elseif (preg_match('/^(?:media|catalog|asset):\/\/?(.+)$/i', $token, $matches) === 1) {
            $token = trim($matches[1]);
        }

        if (str_starts_with($token, '@')) {
            $token = ltrim(substr($token, 1), '/');
        }

        if (preg_match('#^[A-Za-z][A-Za-z0-9+.-]*:#', $token) === 1) {
            if (preg_match('#^https?://#i', $token) !== 1) {
                throw new RuntimeException("{$label} uses an unsupported media URL scheme.");
            }

            return $this->resolveUrlPath($token, $files, $label);
        }

        $normalized = str_replace('\\', '/', $token);

        if (str_starts_with($normalized, '/') || preg_match('#^[A-Za-z]:#', $normalized) === 1) {
            throw new RuntimeException("{$label} must be a catalog-relative path.");
        }

        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new RuntimeException("{$label} contains an invalid path segment.");
            }
        }

        if (isset($files[$normalized])) {
            return $normalized;
        }

        $bannerRole = 'banners/nhip-daily/'.$normalized.'.webp';

        if (isset($files[$bannerRole])) {
            return $bannerRole;
        }

        $decoded = rawurldecode($normalized);

        if ($decoded !== $normalized && isset($files[$decoded])) {
            return $decoded;
        }

        throw new RuntimeException("{$label} references an unknown catalog file [{$token}].");
    }

    /**
     * @param  array<string, array<string, mixed>>  $files
     */
    private function resolveUrlPath(string $url, array $files, string $label): string
    {
        $parts = parse_url($url);

        if ($parts === false || ! is_string($parts['path'] ?? null) || $parts['path'] === '') {
            throw new RuntimeException("{$label} contains an invalid media URL.");
        }

        $path = rawurldecode(ltrim($parts['path'], '/'));

        if (isset($files[$path])) {
            return $path;
        }

        foreach (array_keys($files) as $relative) {
            if (str_ends_with($path, '/'.$relative)) {
                return $relative;
            }
        }

        $basename = strtolower(basename($path));

        foreach ($files as $relative => $file) {
            $hash = strtolower((string) ($file['hash'] ?? ''));

            if ($hash !== '' && ($basename === $hash || $basename === $hash.'.webp')) {
                return $relative;
            }
        }

        throw new RuntimeException("{$label} references a URL that does not match a catalog file.");
    }

    /**
     * @param  callable(string, string): array<string, mixed>  $resolveMedia  Import callback; the tenant media ID is validated.
     */
    private function finalizeNode(mixed $value, callable $resolveMedia): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_key_exists('mediaPath', $value) && is_string($value['mediaPath'])) {
            $keys = array_keys($value);
            sort($keys);

            if ($keys === ['mediaPath'] || $keys === ['alt', 'mediaPath']) {
                $alt = isset($value['alt']) && is_string($value['alt']) ? $value['alt'] : '';
                $resolved = $resolveMedia($value['mediaPath'], $alt);
                $mediaId = $resolved['mediaId'] ?? null;

                if (! is_int($mediaId) || $mediaId < 1) {
                    throw new RuntimeException('Storefront template media reference did not resolve to a tenant media ID.');
                }

                return [
                    'mediaId' => $mediaId,
                    'alt' => (string) ($resolved['alt'] ?? $alt),
                ];
            }
        }

        $finalized = [];

        foreach ($value as $key => $item) {
            $finalized[$key] = $this->finalizeNode($item, $resolveMedia);
        }

        return $finalized;
    }

    private function isObjectArray(mixed $value): bool
    {
        return is_array($value) && ($value === [] || ! array_is_list($value));
    }

    private function depth(mixed $value, int $current = 0): int
    {
        if (! is_array($value)) {
            return $current;
        }

        $max = $current;

        foreach ($value as $item) {
            $max = max($max, $this->depth($item, $current + 1));
        }

        return $max;
    }

    private function blockCount(mixed $value): int
    {
        if (! is_array($value)) {
            return 0;
        }

        $count = isset($value['type'], $value['props']) && is_string($value['type']) && is_array($value['props']) ? 1 : 0;

        foreach ($value as $item) {
            $count += $this->blockCount($item);
        }

        return $count;
    }
}
