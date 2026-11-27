<?php

namespace App\Services\Tenant;

/**
 * Compares a saved site page draft with its published snapshot.
 *
 * The comparison ignores editor hydration metadata (`media`, `url`, `src`),
 * object key order, the computed `activeColumns`, legacy empty zones and theme
 * colours that resolve to the storefront default. Blocks are identified by
 * `props.id`; legacy id-less blocks are paired by type and occurrence inside
 * the same container so old payloads do not read as removed plus added.
 */
final class SitePageDiff
{
    private const IGNORED_KEYS = ['media', 'url', 'src', 'activeColumns'];

    private const GRID_SLOTS = ['column1', 'column2', 'column3', 'column4'];

    private const ROOT_PATH = ['root'];

    /**
     * Effective storefront palette. A colour equal to its default is not a
     * change, because the storefront renders the same pixels without it.
     * background/surface/foreground come from SitePageTheme; primary and accent
     * are the storefront baseline (globals.css / frontend theme.ts).
     */
    public const THEME_DEFAULTS = [
        'primary' => '#2563eb',
        'accent' => '#d97706',
        'background' => SitePageTheme::DEFAULTS['background'],
        'surface' => SitePageTheme::DEFAULTS['surface'],
        'foreground' => SitePageTheme::DEFAULTS['foreground'],
    ];

    public static function hasChanges(
        mixed $draft,
        mixed $published,
        ?string $draftTitle = null,
        ?string $publishedTitle = null,
    ): bool {
        return self::changes($draft, $published, $draftTitle, $publishedTitle) !== [];
    }

    /**
     * @return array<int, array{kind: string, block_id: string|null, block_type: string|null, path: array<int, string>, fields: array<int, string>}>
     */
    public static function changes(
        mixed $draft,
        mixed $published,
        ?string $draftTitle = null,
        ?string $publishedTitle = null,
    ): array {
        $draftData = is_array($draft) ? $draft : [];
        $publishedData = is_array($published) ? $published : [];

        [$draftBlocks, $draftOrders] = self::flatten($draftData);
        [$publishedBlocks, $publishedOrders] = self::flatten($publishedData);

        $pairs = self::pairBlocks($draftBlocks, $publishedBlocks);
        $moved = self::movedDraftIndexes($draftBlocks, $publishedBlocks, $draftOrders, $publishedOrders, $pairs);

        $changes = [];

        $rootFields = self::rootFields($draftData, $publishedData, $draftTitle, $publishedTitle);
        if ($rootFields !== []) {
            $changes[] = self::entry('modified', null, null, self::ROOT_PATH, $rootFields);
        }

        foreach ($draftBlocks as $index => $block) {
            if (! isset($pairs[$index])) {
                $changes[] = self::entry('added', $block['id'], $block['type'], $block['path']);

                continue;
            }

            $previous = $publishedBlocks[$pairs[$index]];

            $fields = self::blockFields($previous['props'], $block['props']);
            if ($previous['type'] !== $block['type']) {
                $fields = array_values(array_unique([...$fields, 'type']));
                sort($fields, SORT_STRING);
            }

            if ($fields !== []) {
                $changes[] = self::entry('modified', $block['id'], $block['type'], $block['path'], $fields);
            }

            if (isset($moved[$index])) {
                $changes[] = self::entry('moved', $block['id'], $block['type'], $block['path']);
            }
        }

        $matched = array_flip(array_values($pairs));

        foreach ($publishedBlocks as $index => $block) {
            if (! isset($matched[$index])) {
                $changes[] = self::entry('removed', $block['id'], $block['type'], $block['path']);
            }
        }

        return $changes;
    }

    /**
     * Index every block with the container it lives in and the path used for
     * display. Only declared GridSection slots and legacy zones are traversed.
     *
     * @return array{0: array<int, array{id: string|null, type: string, path: array<int, string>, container: string, bucket: string, props: array<string, mixed>}>, 1: array<string, array<int, int>>}
     */
    private static function flatten(array $data): array
    {
        $blocks = [];
        $orders = [];
        $gridKeys = [];
        $gridOrdinals = [];

        $walk = function (array $list, string $container, array $path) use (&$walk, &$blocks, &$orders, &$gridKeys, &$gridOrdinals): void {
            $orders[$container] = $orders[$container] ?? [];

            foreach ($list as $raw) {
                if (! is_array($raw)) {
                    continue;
                }

                $type = is_string($raw['type'] ?? null) ? $raw['type'] : '';
                $props = is_array($raw['props'] ?? null) ? $raw['props'] : [];
                $id = is_string($props['id'] ?? null) && $props['id'] !== '' ? $props['id'] : null;

                $index = count($blocks);
                $blocks[] = [
                    'id' => $id,
                    'type' => $type,
                    'path' => $path,
                    'container' => $container,
                    'bucket' => $container.'|'.$type,
                    'props' => self::normalizeProps($props, $type),
                ];
                $orders[$container][] = $index;

                if ($type !== 'GridSection') {
                    continue;
                }

                // Anchor the child container on the grid's stable id so that
                // inserting a sibling above it cannot re-key its children.
                // Id-less grids fall back to their ordinal among sibling grids,
                // so a non-grid sibling inserted above does not shift them.
                if ($id === null) {
                    $ordinal = $gridOrdinals[$container] ?? 0;
                    $gridOrdinals[$container] = $ordinal + 1;
                    $gridKey = $container.'/grid@'.$ordinal;
                } else {
                    $gridKey = $container.'/grid:id='.rawurlencode($id);
                }

                // Duplicate ids inside one parent would otherwise collide.
                $occurrence = $gridKeys[$gridKey] ?? 0;
                $gridKeys[$gridKey] = $occurrence + 1;
                if ($occurrence > 0) {
                    $gridKey .= '#'.$occurrence;
                }

                foreach (self::GRID_SLOTS as $slot) {
                    $children = $props[$slot] ?? null;
                    if (! is_array($children) || $children === []) {
                        continue;
                    }

                    $walk($children, $gridKey.'/'.$slot, [...$path, $type, $slot]);
                }
            }
        };

        $content = $data['content'] ?? null;
        $walk(is_array($content) ? $content : [], 'root', self::ROOT_PATH);

        $zones = $data['zones'] ?? null;
        if (is_array($zones)) {
            foreach ($zones as $zone => $list) {
                // Legacy editors left empty zones behind; they are not content.
                if (! is_array($list) || $list === [] || ! array_is_list($list)) {
                    continue;
                }

                $walk($list, 'root/zone:'.$zone, [...self::ROOT_PATH, (string) $zone]);
            }
        }

        return [$blocks, $orders];
    }

    /**
     * @param  array<string, mixed>  $props
     * @return array<string, mixed>
     */
    private static function normalizeProps(array $props, string $type): array
    {
        unset($props['id']);

        if ($type === 'GridSection') {
            // Slot content is compared through the child blocks themselves.
            foreach (self::GRID_SLOTS as $slot) {
                unset($props[$slot]);
            }
        }

        $normalized = self::normalizeValue($props);

        return is_array($normalized) ? $normalized : [];
    }

    /**
     * Pair draft blocks with published blocks: stable ids first, then legacy
     * id-less blocks by container, type and order.
     *
     * @param  array<int, array{id: string|null, type: string, container: string, bucket: string}>  $draftBlocks
     * @param  array<int, array{id: string|null, type: string, container: string, bucket: string}>  $publishedBlocks
     * @return array<int, int> draft index => published index
     */
    private static function pairBlocks(array $draftBlocks, array $publishedBlocks): array
    {
        $publishedById = [];

        foreach ($publishedBlocks as $index => $block) {
            if ($block['id'] !== null) {
                $publishedById[$block['id']][] = $index;
            }
        }

        $pairs = [];
        $occurrences = [];

        foreach ($draftBlocks as $index => $block) {
            if ($block['id'] === null) {
                continue;
            }

            $occurrence = $occurrences[$block['id']] ?? 0;
            $occurrences[$block['id']] = $occurrence + 1;
            $candidate = $publishedById[$block['id']][$occurrence] ?? null;

            if ($candidate !== null) {
                $pairs[$index] = $candidate;
            }
        }

        // Legacy payloads predate stable block ids: pair the leftovers by
        // container, type and order, but never invent an id for either side.
        $claimed = array_flip(array_values($pairs));
        $legacyByBucket = [];

        foreach ($publishedBlocks as $index => $block) {
            if ($block['id'] === null && ! isset($claimed[$index])) {
                $legacyByBucket[$block['bucket']][] = $index;
            }
        }

        foreach ($draftBlocks as $index => $block) {
            if ($block['id'] !== null || ! isset($legacyByBucket[$block['bucket']]) || $legacyByBucket[$block['bucket']] === []) {
                continue;
            }

            $pairs[$index] = array_shift($legacyByBucket[$block['bucket']]);
        }

        return $pairs;
    }

    /**
     * @param  array<int, array{id: string|null, container: string}>  $draftBlocks
     * @param  array<int, array{id: string|null, container: string}>  $publishedBlocks
     * @param  array<string, array<int, int>>  $draftOrders
     * @param  array<string, array<int, int>>  $publishedOrders
     * @param  array<int, int>  $pairs
     * @return array<int, true>
     */
    private static function movedDraftIndexes(
        array $draftBlocks,
        array $publishedBlocks,
        array $draftOrders,
        array $publishedOrders,
        array $pairs,
    ): array {
        $moved = [];

        foreach ($pairs as $draftIndex => $publishedIndex) {
            if ($draftBlocks[$draftIndex]['id'] === null) {
                continue;
            }

            if ($draftBlocks[$draftIndex]['container'] !== $publishedBlocks[$publishedIndex]['container']) {
                $moved[$draftIndex] = true;
            }
        }

        $containers = array_values(array_unique(array_merge(array_keys($draftOrders), array_keys($publishedOrders))));

        foreach ($containers as $container) {
            $draftSequence = [];
            $publishedSequence = [];

            foreach ($draftOrders[$container] ?? [] as $draftIndex) {
                $publishedIndex = $pairs[$draftIndex] ?? null;

                if (
                    $publishedIndex === null
                    || isset($moved[$draftIndex])
                    || $draftBlocks[$draftIndex]['id'] === null
                    || $publishedBlocks[$publishedIndex]['id'] === null
                    || $publishedBlocks[$publishedIndex]['container'] !== $container
                ) {
                    continue;
                }

                $draftSequence[] = $publishedIndex;
            }

            foreach ($publishedOrders[$container] ?? [] as $publishedIndex) {
                if ($publishedBlocks[$publishedIndex]['container'] !== $container) {
                    continue;
                }

                $publishedSequence[] = $publishedIndex;
            }

            // Compare the relative order of blocks present on both sides only,
            // so adding or removing a block never reads as a move.
            $shared = array_intersect($draftSequence, $publishedSequence);
            $expected = array_values(array_filter($publishedSequence, fn (int $index): bool => in_array($index, $shared, true)));
            $actual = array_values(array_filter($draftSequence, fn (int $index): bool => in_array($index, $shared, true)));

            if (count($actual) < 2 || $actual === $expected) {
                continue;
            }

            $stable = self::longestCommonSubsequence($expected, $actual);
            $draftIndexByPublished = array_flip($pairs);

            foreach ($actual as $publishedIndex) {
                if (! in_array($publishedIndex, $stable, true)) {
                    $moved[$draftIndexByPublished[$publishedIndex]] = true;
                }
            }
        }

        return $moved;
    }

    /**
     * @param  array<int, int>  $published
     * @param  array<int, int>  $draft
     * @return array<int, int>
     */
    private static function longestCommonSubsequence(array $published, array $draft): array
    {
        $publishedCount = count($published);
        $draftCount = count($draft);
        $lengths = array_fill(0, $publishedCount + 1, array_fill(0, $draftCount + 1, 0));

        for ($i = $publishedCount - 1; $i >= 0; $i--) {
            for ($j = $draftCount - 1; $j >= 0; $j--) {
                $lengths[$i][$j] = $published[$i] === $draft[$j]
                    ? $lengths[$i + 1][$j + 1] + 1
                    : max($lengths[$i + 1][$j], $lengths[$i][$j + 1]);
            }
        }

        $common = [];
        $i = 0;
        $j = 0;

        while ($i < $publishedCount && $j < $draftCount) {
            if ($published[$i] === $draft[$j]) {
                $common[] = $published[$i];
                $i++;
                $j++;
            } elseif ($lengths[$i + 1][$j] >= $lengths[$i][$j + 1]) {
                $i++;
            } else {
                $j++;
            }
        }

        return $common;
    }

    /**
     * @return array<int, string>
     */
    private static function rootFields(
        array $draft,
        array $published,
        ?string $draftTitle,
        ?string $publishedTitle,
    ): array {
        $fields = self::changedFields(self::normalizedRoot($published), self::normalizedRoot($draft));

        // A title is only comparable once the page has a published snapshot;
        // before that every block is already reported as added.
        if ($draftTitle !== null && $publishedTitle !== null && $draftTitle !== $publishedTitle) {
            $fields[] = 'title';
        }

        $fields = array_values(array_unique($fields));
        sort($fields, SORT_STRING);

        return $fields;
    }

    /**
     * @return array<string, mixed>
     */
    private static function normalizedRoot(array $data): array
    {
        $props = $data['root']['props'] ?? null;

        if (! is_array($props) || array_is_list($props)) {
            return [];
        }

        $normalized = self::normalizeValue($props);

        return is_array($normalized) ? $normalized : [];
    }

    /**
     * Block fields use the top-level prop name (image, items, title) because
     * that is the label the editor shows.
     *
     * @param  array<string, mixed>  $published
     * @param  array<string, mixed>  $draft
     * @return array<int, string>
     */
    private static function blockFields(array $published, array $draft): array
    {
        $fields = array_map(
            static fn (string $path): string => preg_split('/[.\[]/', $path)[0],
            self::changedFields($published, $draft),
        );

        $fields = array_values(array_unique($fields));
        sort($fields, SORT_STRING);

        return $fields;
    }

    /**
     * Leaf paths joined with dots, list members suffixed with [index].
     *
     * @return array<int, string>
     */
    private static function changedFields(mixed $published, mixed $draft, string $prefix = ''): array
    {
        if ($published === $draft) {
            return [];
        }

        if (! is_array($published) || ! is_array($draft)) {
            return [$prefix === '' ? 'value' : $prefix];
        }

        if (array_is_list($published) && array_is_list($draft)) {
            $fields = [];
            $length = max(count($published), count($draft));

            for ($index = 0; $index < $length; $index++) {
                $child = $prefix.'['.$index.']';

                if (! array_key_exists($index, $published) || ! array_key_exists($index, $draft)) {
                    $fields[] = $child;

                    continue;
                }

                $fields = array_merge($fields, self::changedFields($published[$index], $draft[$index], $child));
            }

            return array_values(array_unique($fields));
        }

        $fields = [];

        foreach (array_unique(array_merge(array_keys($published), array_keys($draft))) as $key) {
            $child = match (true) {
                is_int($key) => $prefix.'['.$key.']',
                $prefix === '' => (string) $key,
                default => $prefix.'.'.$key,
            };

            $inPublished = array_key_exists($key, $published);
            $inDraft = array_key_exists($key, $draft);

            if ($inPublished !== $inDraft) {
                // A whole sub-object appearing or disappearing is reported by
                // its leaf names (theme.primary), not by the container name.
                $present = $inPublished ? $published[$key] : $draft[$key];

                if (is_array($present) && $present !== []) {
                    $fields = array_merge(
                        $fields,
                        self::changedFields($inPublished ? $present : [], $inDraft ? $present : [], $child),
                    );

                    continue;
                }

                $fields[] = $child;

                continue;
            }

            $fields = array_merge($fields, self::changedFields($published[$key], $draft[$key], $child));
        }

        return array_values(array_unique($fields));
    }

    private static function normalizeValue(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(static fn (mixed $item): mixed => self::normalizeValue($item), $value);
        }

        $normalized = [];

        foreach ($value as $key => $item) {
            // Hydrated media is resolved per request and must not read as an edit.
            if (in_array($key, self::IGNORED_KEYS, true)) {
                continue;
            }

            if ($key === 'theme') {
                $theme = self::normalizeTheme($item);
                if ($theme !== []) {
                    $normalized[$key] = $theme;
                }

                continue;
            }

            // An omitted prop and an explicit null render the same.
            if ($item === null) {
                continue;
            }

            $normalized[$key] = self::normalizeValue($item);
        }

        ksort($normalized);

        return $normalized;
    }

    /**
     * @return array<string, string>
     */
    private static function normalizeTheme(mixed $theme): array
    {
        if (! is_array($theme) || array_is_list($theme)) {
            return [];
        }

        $normalized = [];

        foreach ($theme as $key => $value) {
            if ($value === null) {
                continue;
            }

            if (is_string($value)) {
                $value = strtolower(trim($value));

                if (isset(self::THEME_DEFAULTS[$key]) && $value === self::THEME_DEFAULTS[$key]) {
                    continue;
                }
            }

            $normalized[$key] = $value;
        }

        ksort($normalized);

        return $normalized;
    }

    /**
     * @param  array<int, string>  $path
     * @param  array<int, string>  $fields
     * @return array{kind: string, block_id: string|null, block_type: string|null, path: array<int, string>, fields: array<int, string>}
     */
    private static function entry(string $kind, ?string $blockId, ?string $blockType, array $path, array $fields = []): array
    {
        return [
            'kind' => $kind,
            'block_id' => $blockId,
            'block_type' => $blockType,
            'path' => array_values($path),
            'fields' => array_values($fields),
        ];
    }
}
