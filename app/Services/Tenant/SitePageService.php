<?php

namespace App\Services\Tenant;

use App\Exceptions\SitePageVersionConflict;
use App\Models\Media;
use App\Models\SitePage;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SitePageService
{
    public const COMPONENT_TYPES = [
        'HeroSection',
        'RichTextSection',
        'ImageSection',
        'ProductGrid',
        'CategoryGrid',
        'BenefitsSection',
    ];

    public const MAX_BLOCKS = 100;

    public const MAX_PAYLOAD_BYTES = 1048576;

    public const MAX_DEPTH = 12;

    public const PAGE_TYPES = ['home', 'content', 'policy'];

    public function listPages(): Collection
    {
        return SitePage::query()->orderBy('id')->get();
    }

    public function find(string $slug): SitePage
    {
        return SitePage::query()->where('slug', $slug)->firstOrFail();
    }

    public function saveDraft(SitePage $page, array $data, int $expectedVersion, ?string $title = null): SitePage
    {
        $data = $this->sanitizePayload($data);
        $this->validatePayload($data);

        return DB::transaction(function () use ($page, $data, $expectedVersion, $title) {
            $locked = SitePage::query()->whereKey($page->id)->lockForUpdate()->firstOrFail();

            if ($locked->draft_version !== $expectedVersion) {
                throw new SitePageVersionConflict($locked->draft_version);
            }

            $locked->draft_data = $data;
            $locked->draft_version++;
            if ($title !== null) {
                $locked->title = $title;
            }
            $locked->save();

            return $locked;
        });
    }

    public function publish(SitePage $page, ?int $expectedVersion = null): SitePage
    {
        return DB::transaction(function () use ($page, $expectedVersion) {
            $locked = SitePage::query()->whereKey($page->id)->lockForUpdate()->firstOrFail();

            if ($expectedVersion !== null && $locked->draft_version !== $expectedVersion) {
                throw new SitePageVersionConflict($locked->draft_version);
            }

            $draft = $this->sanitizePayload($locked->draft_data ?? []);
            $this->validatePayload($draft);

            $previousVersion = $locked->published_version;
            $locked->published_title = $locked->title;
            $locked->published_data = $draft;
            $locked->published_version = $locked->draft_version;
            $locked->published_at = now();
            $locked->save();

            if ($previousVersion !== null) {
                Cache::forget($this->publicCacheKey($locked->slug, $previousVersion));
            }

            return $locked;
        });
    }

    public function publishedPage(string $slug): ?array
    {
        $page = SitePage::query()->where('slug', $slug)->first();

        if (! $page || ! is_array($page->published_data)) {
            return null;
        }

        $version = $page->published_version ?? 0;
        $payload = Cache::remember(
            $this->publicCacheKey($page->slug, $version),
            now()->addMinutes(10),
            fn () => $this->hydrateMedia($page->published_data ?? []),
        );

        return [
            'slug' => $page->slug,
            'title' => $page->published_title ?? $page->title,
            'published_data' => $payload,
        ];
    }

    public function hydrateMedia(array $payload): array
    {
        $ids = [];
        $this->collectMediaIds($payload, $ids);

        if ($ids === []) {
            return $payload;
        }

        $media = Media::query()
            ->whereIn('id', array_values(array_unique($ids)))
            ->get()
            ->keyBy('id');

        return $this->hydrateValue($payload, $media);
    }

    public function validatePayload(array $data): void
    {
        if (! isset($data['content']) || ! is_array($data['content'])) {
            throw ValidationException::withMessages(['data' => ['Nội dung trang phải có mảng content.']]);
        }

        if (count($data['content']) > self::MAX_BLOCKS) {
            throw ValidationException::withMessages(['data' => ['Trang có quá nhiều block.']]);
        }

        if (! isset($data['root']) || ! is_array($data['root'])) {
            throw ValidationException::withMessages(['data' => ['Nội dung trang phải có root.']]);
        }

        if (strlen((string) json_encode($data)) > self::MAX_PAYLOAD_BYTES) {
            throw ValidationException::withMessages(['data' => ['Nội dung trang vượt quá giới hạn kích thước.']]);
        }

        if ($this->depth($data) > self::MAX_DEPTH) {
            throw ValidationException::withMessages(['data' => ['Nội dung trang lồng quá sâu.']]);
        }

        $this->assertBlocks($data['content']);

        if (isset($data['zones'])) {
            if (! is_array($data['zones'])) {
                throw ValidationException::withMessages(['data' => ['Zones phải là một object.']]);
            }

            foreach ($data['zones'] as $blocks) {
                if (! is_array($blocks)) {
                    throw ValidationException::withMessages(['data' => ['Zone không hợp lệ.']]);
                }

                $this->assertBlocks($blocks);
            }
        }

        $ids = [];
        $this->collectMediaIds($data, $ids);

        if ($ids !== []) {
            $existing = Media::query()
                ->whereIn('id', array_values(array_unique($ids)))
                ->pluck('id')
                ->all();
            $missing = array_diff(array_unique($ids), $existing);

            if ($missing !== []) {
                throw ValidationException::withMessages([
                    'data' => ['Ảnh không tồn tại trong thư viện media: '.implode(', ', $missing)],
                ]);
            }
        }

        $this->validateLinks($data);
    }

    /**
     * @param  array<int, mixed>  $blocks
     */
    private function assertBlocks(array $blocks): void
    {
        foreach ($blocks as $block) {
            if (! is_array($block) || ! is_string($block['type'] ?? null)) {
                throw ValidationException::withMessages(['data' => ['Block không hợp lệ.']]);
            }

            if (! in_array($block['type'], self::COMPONENT_TYPES, true)) {
                throw ValidationException::withMessages(['data' => ['Block không được phép: '.$block['type']]]);
            }

            if (! isset($block['props']) || ! is_array($block['props'])) {
                throw ValidationException::withMessages(['data' => ['Block thiếu props hợp lệ.']]);
            }
        }
    }

    private function sanitizePayload(array $payload): array
    {
        $clean = [];

        foreach ($payload as $key => $value) {
            // Server resolves media URLs from the tenant media table.
            if (in_array($key, ['media', 'url', 'src'], true)) {
                continue;
            }

            $clean[$key] = is_array($value) ? $this->sanitizePayload($value) : $value;
        }

        return $clean;
    }

    private function collectMediaIds(mixed $value, array &$ids): void
    {
        if (! is_array($value)) {
            return;
        }

        foreach ($value as $key => $item) {
            if ($key === 'mediaId') {
                if (! is_int($item) || $item <= 0) {
                    throw ValidationException::withMessages(['data' => ['mediaId phải là số nguyên dương.']]);
                }

                $ids[] = $item;

                continue;
            }

            $this->collectMediaIds($item, $ids);
        }
    }

    private function hydrateValue(mixed $value, Collection $media): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $hydrated = [];

        foreach ($value as $key => $item) {
            if ($key === 'mediaId' && is_int($item)) {
                $hydrated[$key] = $item;
                $record = $media->get($item);

                if ($record) {
                    $hydrated['media'] = [
                        'url' => $record->url,
                        'alt_text' => $record->alt_text,
                        'mime_type' => $record->mime_type,
                    ];
                }

                continue;
            }

            $hydrated[$key] = $this->hydrateValue($item, $media);
        }

        return $hydrated;
    }

    private function validateLinks(mixed $value): void
    {
        if (! is_array($value)) {
            return;
        }

        foreach ($value as $key => $item) {
            if (is_string($key) && str_ends_with(strtolower($key), 'href') && is_string($item) && $item !== '') {
                if (! preg_match('~^(/|https?://)~i', $item)) {
                    throw ValidationException::withMessages([
                        'data' => ['Liên kết chỉ được là đường dẫn nội bộ hoặc http/https.'],
                    ]);
                }
            }

            $this->validateLinks($item);
        }
    }

    private function depth(mixed $value): int
    {
        if (! is_array($value)) {
            return 1;
        }

        $max = 0;

        foreach ($value as $item) {
            $max = max($max, $this->depth($item));
        }

        return $max + 1;
    }

    private function publicCacheKey(string $slug, int $version): string
    {
        return 'tenant_'.(tenant('id') ?? 'central').'_site_page_'.$slug.'_v'.$version;
    }
}
