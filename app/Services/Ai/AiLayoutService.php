<?php

namespace App\Services\Ai;

use App\Exceptions\AiUnavailableException;
use App\Models\Media;
use App\Services\SitePage\SitePageService;
use Illuminate\Validation\ValidationException;

class AiLayoutService
{
    /** @var array<int, string> */
    public const ALLOWED_TYPES = ['HeroSection', 'CategoryGrid', 'ProductGrid', 'PromoBanner', 'RichTextSection'];

    /** @var array<int, string> */
    public const EXTENDED_TYPES = [
        'HeroSection',
        'CategoryGrid',
        'ProductGrid',
        'PromoBanner',
        'SplitHeroSection',
        'CategoryShowcase',
        'ImageGallery',
        'GridSection',
        'RichTextSection',
    ];

    /** @var array<int, string> */
    public const MEDIA_TYPES = ['HeroSection', 'PromoBanner', 'SplitHeroSection'];

    /** @var array<int, string> */
    public const CATEGORY_SLUG_TYPES = ['ProductGrid', 'HeroSection', 'PromoBanner', 'SplitHeroSection'];

    private const MAX_SECTION_ITEMS = 12;

    /** @var array<int, string> */
    private const AUTO_SECTION_KEYS = [
        'id', 'type', 'title', 'subtitle', 'cta', 'media_id', 'category_slug', 'items', 'columns',
    ];

    /** @var array<int, string> */
    public const COPY_TYPES = [
        'HeroSection',
        'PromoBanner',
        'CategoryGrid',
        'ProductGrid',
        'ProductDescription',
        'ProductSpecs',
        'ProductReviews',
        'ProductRelated',
        'CollectionListing',
        'RichTextSection',
    ];

    /** @var array<int, string> */
    public const ALLOWED_PAGES = ['home', 'product', 'collection', 'custom'];

    /** @var array<string, string> */
    private const BLOCK_TYPE_HINTS = [
        'HeroSection' => 'Hero banner with headline, description, call to action and image',
        'RichTextSection' => 'Text block (Văn bản): optional heading/title and plain-text body/content; the heading is a real semantic heading, not a separate block',
        'ImageSection' => 'Single image section with optional caption',
        'ProductGrid' => 'Grid of products',
        'CategoryGrid' => 'Grid of product categories',
        'BenefitsSection' => 'List of store benefits or commitments',
        'GridSection' => 'Multi-column layout grid with nested blocks; nested blocks are described only in context.nodes',
        'ProductSearch' => 'Product search box',
        'FaqSection' => 'Frequently asked questions accordion',
        'ImageGallery' => 'Image gallery',
        'PromoBanner' => 'Promotional action banner with call to action',
        'SplitHeroSection' => 'Split hero banner with text, call to action and image',
        'CategoryShowcase' => 'Curated category showcase with category cards and images',
        'IconCard' => 'Icon card with title, description and optional link',
        'CampaignBanner' => 'Campaign banner or slider',
        'ProductGallery' => 'Product detail page image gallery',
        'ProductHeading' => 'Product detail page name and heading',
        'ProductPrice' => 'Product detail page price display',
        'ProductVariants' => 'Product detail page variant or option selector',
        'ProductPurchase' => 'Product detail page quantity and add-to-cart controls',
        'ProductDescription' => 'Product detail page description text',
        'ProductSpecs' => 'Product detail page specifications',
        'ProductReviews' => 'Product detail page customer reviews',
        'ProductRelated' => 'Product detail page related or suggested products',
        'CollectionListing' => 'Collection page product listing and navigation',
        'StorySection' => 'Brand story section',
        'TeamSection' => 'Team members section',
        'ContactSection' => 'Contact information section',
        'PolicySection' => 'Policy content section',
        'TimelineSection' => 'Timeline or milestones section',
        'StatsSection' => 'Statistics section',
        'TestimonialsSection' => 'Customer testimonials section',
        'FaqCategories' => 'Categorized FAQ section',
    ];

    /** Product detail components are never offered for a collection/home/content page. */
    private const PRODUCT_ONLY_TYPES = [
        'ProductGallery', 'ProductHeading', 'ProductPrice', 'ProductVariants', 'ProductPurchase',
        'ProductDescription', 'ProductSpecs', 'ProductReviews', 'ProductRelated',
    ];

    /** @return array<int, string> */
    public static function availableTypesForPage(string $page): array
    {
        return array_values(array_filter(
            SitePageService::COMPONENT_TYPES,
            static fn (string $type): bool => (in_array($type, self::PRODUCT_ONLY_TYPES, true) ? $page === 'product'
                    : ($type === 'CollectionListing' ? $page === 'collection' : true)),
        ));
    }

    public const MAX_PROMPT_LENGTH = 2000;

    public const MAX_RICH_TEXT_BODY = 3000;

    private const MAX_SECTION_TEXT = 500;

    private const MAX_CTA_TEXT = 80;

    private const READ_TIMEOUT_SECONDS = 60.0;

    public function __construct(
        private readonly AiGuard $guard,
        private readonly GeminiClient $client,
        private readonly ?AiLayoutCatalog $catalog = null,
    ) {}

    /**
     * @param  array<int, array{id: string, type: string, title: string|null}>  $blocks
     * @param  array<int, int>  $mediaIds
     * @param  array{nodes?: array<int, array<string, mixed>>, colors?: array<string, string>}  $context
     * @param  array<int, string>  $allowedActions
     * @param  array<int, mixed>  $permissions
     * @return array{action: string, sections: array<int, array<string, mixed>>, colors: array<string, string>|null, media?: array<int, array<string, mixed>>}
     *
     * @throws AiUnavailableException
     * @throws ValidationException
     */
    public function generate(
        string $action,
        string $prompt,
        array $blocks,
        array $mediaIds,
        string $page = 'home',
        array $context = ['nodes' => [], 'colors' => []],
        array $allowedActions = [],
        array $permissions = [],
    ): array {
        if (! in_array($page, self::ALLOWED_PAGES, true)) {
            throw ValidationException::withMessages(['page' => ['Trang không được hỗ trợ.']]);
        }

        $isAuto = $action === 'auto';

        if (! $isAuto && ! array_key_exists($action, AiCapabilityMap::LAYOUT_ACTIONS)) {
            throw ValidationException::withMessages(['action' => ['Thao tác không được hỗ trợ.']]);
        }

        $allowedActions = $isAuto
            ? array_values(array_intersect($allowedActions, array_keys(AiCapabilityMap::LAYOUT_ACTIONS)))
            : [$action];

        // The storefront appearance is read from Home. A color proposal on a
        // different layout would be inert and misleading.
        if ($page !== 'home') {
            if (! $isAuto && $action === 'colors') {
                throw ValidationException::withMessages(['action' => ['Bảng màu dùng chung chỉ chỉnh ở trang chủ.']]);
            }

            $allowedActions = array_values(array_diff($allowedActions, ['colors']));
        }

        if ($isAuto && $allowedActions === []) {
            throw ValidationException::withMessages(['action' => ['Chưa có thao tác bố cục nào được bật cho cửa hàng này.']]);
        }

        $refusal = $this->guard->rejectLocally($prompt, 'layout');

        if ($refusal !== null) {
            throw ValidationException::withMessages(['prompt' => [$refusal]]);
        }

        $cleanBlocks = $this->cleanBlocks($blocks);
        $this->assertUniqueBlockIds($cleanBlocks);
        $context = $this->normalizeContext($context);
        $treeBlocks = $isAuto ? $this->verifiedTreeBlocks($cleanBlocks, $context['nodes']) : null;

        if (strlen((string) json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > SitePageService::MAX_PAYLOAD_BYTES) {
            throw ValidationException::withMessages(['context' => ['Ngữ cảnh vượt quá giới hạn cho phép.']]);
        }

        if ($action === 'reorder' || $action === 'copy') {
            $this->assertHasBlocks($cleanBlocks);
        }

        if ($action === 'copy' && $this->eligibleCopyBlocks($cleanBlocks) === []) {
            throw ValidationException::withMessages(['blocks' => ['Không có khối nào hỗ trợ viết lại nội dung.']]);
        }

        if ($isAuto && $cleanBlocks === [] && ($treeBlocks ?? []) === [] && array_diff($allowedActions, ['reorder', 'copy']) === []) {
            throw ValidationException::withMessages(['blocks' => ['Cần ít nhất một khối hiện có.']]);
        }

        $availableMedia = $action === 'create' ? $this->validatedMedia($mediaIds) : [];

        if (! $this->client->configured()) {
            throw new AiUnavailableException;
        }

        $cleanPrompt = $this->guard->sanitizeUntrusted($prompt, self::MAX_PROMPT_LENGTH, preserveLineBreaks: true);
        $schemaActions = $isAuto ? array_merge($allowedActions, ['unsupported', 'ambiguous']) : [$action];
        $expectMedia = $action === 'create';
        $autoExtensions = $isAuto && in_array('create', $allowedActions, true);
        $catalog = $autoExtensions
            ? ($this->catalog ?? app(AiLayoutCatalog::class))->build($cleanPrompt, $permissions)
            : null;

        $data = $this->client->generateJson(
            PuckSystemPrompt::LAYOUT,
            $this->modelPayload($cleanPrompt, $page, $cleanBlocks, $context, $schemaActions, $availableMedia, $catalog, $autoExtensions, $treeBlocks !== null),
            $this->responseSchema($schemaActions, $treeBlocks ?? $cleanBlocks, $expectMedia, $autoExtensions),
            null,
            0.2,
            self::READ_TIMEOUT_SECONDS,
            $catalog !== null ? $catalog['thumbnails'] : [],
        );

        if ($data === null) {
            throw ValidationException::withMessages(['layout' => ['AI chưa trả về đề xuất hoàn chỉnh. Vui lòng thử lại.']]);
        }

        if (! array_key_exists('action', $data)) {
            if ($isAuto) {
                $this->fail();
            }

            return $this->validateLegacyExplicit($action, $data, $cleanBlocks, $availableMedia, $page, $expectMedia);
        }

        if (array_diff(array_keys($data), ['action', 'sections', 'colors', 'message']) !== []) {
            $this->fail();
        }

        $resultAction = $data['action'];
        $message = $data['message'] ?? '';

        if (! is_string($resultAction) || ! is_string($message)) {
            $this->fail();
        }

        if (array_key_exists('sections', $data)) {
            $sections = $data['sections'];
            if (! is_array($sections) || ! array_is_list($sections)) {
                $this->fail();
            }
        } elseif (in_array($resultAction, ['colors', 'unsupported', 'ambiguous'], true)) {
            $sections = [];
        } else {
            $this->fail();
        }

        if ($isAuto && in_array($resultAction, ['unsupported', 'ambiguous'], true)) {
            if ($sections !== []) {
                $this->fail();
            }

            $this->assertNonColorPalette($data['colors'] ?? null);

            $fallback = $resultAction === 'ambiguous'
                ? 'Yêu cầu chưa rõ ràng. Vui lòng nói cụ thể hơn, ví dụ: "Đưa lưới sản phẩm lên đầu trang" hoặc "Viết lại tiêu đề ngắn gọn hơn".'
                : 'Yêu cầu này chưa được hỗ trợ. Bạn có thể yêu cầu tạo bố cục, sắp xếp lại khối, viết lại nội dung hoặc đổi màu.';

            $cleanMessage = trim($message) === '' ? null : $this->guard->cleanGeneratedText($message, 1, 500, preserveLineBreaks: true);

            throw ValidationException::withMessages(['layout' => [$cleanMessage ?? $fallback]]);
        }

        if (! in_array($resultAction, $isAuto ? $allowedActions : [$action], true)) {
            $this->fail();
        }

        if ($resultAction === 'colors') {
            if ($sections !== []) {
                $this->fail();
            }

            return ['action' => 'colors', 'sections' => [], 'colors' => $this->validatedPalette($data['colors'] ?? null)];
        }

        $this->assertNonColorPalette($data['colors'] ?? null);

        if ($resultAction === 'create' && $isAuto) {
            if ($catalog === null) {
                $this->fail();
            }

            $validated = $this->validateAutoCreate($sections, $cleanBlocks, $page, $catalog, count($treeBlocks ?? $cleanBlocks));
            $result = ['action' => 'create', 'sections' => $validated['sections'], 'colors' => null];

            if ($validated['referenced_media_ids'] !== []) {
                $result['media'] = $this->trustedMediaList($validated['referenced_media_ids'], $catalog);
            }

            return $result;
        }

        return match ($resultAction) {
            'create' => ['action' => 'create', 'sections' => $this->validateCreate($sections, $cleanBlocks, $availableMedia, $page, $expectMedia), 'colors' => null],
            'reorder' => ['action' => 'reorder', 'sections' => $treeBlocks !== null
                ? $this->validateTreeReorder($sections, $treeBlocks, $context['nodes'])
                : $this->validateReorder($sections, $cleanBlocks), 'colors' => null],
            'copy' => ['action' => 'copy', 'sections' => $this->validateCopy($sections, $treeBlocks ?? $cleanBlocks), 'colors' => null],
            default => $this->fail(),
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, array{id: string, type: string, title: string|null}>  $blocks
     * @param  array<int, array{id: int, alt_text: string|null}>  $availableMedia
     * @return array{action: string, sections: array<int, array<string, mixed>>, colors: array<string, string>|null}
     */
    private function validateLegacyExplicit(
        string $action,
        array $data,
        array $blocks,
        array $availableMedia,
        string $page,
        bool $expectMedia,
    ): array {
        if ($action === 'create') {
            if (! $this->hasExactKeys($data, ['sections']) || ! is_array($data['sections']) || ! array_is_list($data['sections'])) {
                $this->fail();
            }

            $rows = [];

            foreach ($data['sections'] as $row) {
                if (! is_array($row) || ! $this->hasExactKeys($row, ['type', 'title', 'subtitle', 'cta', 'media_id'])) {
                    $this->fail();
                }

                $rows[] = ['id' => ''] + $row;
            }

            return ['action' => 'create', 'sections' => $this->validateCreate($rows, $blocks, $availableMedia, $page, $expectMedia), 'colors' => null];
        }

        if ($action === 'reorder') {
            if (! $this->hasExactKeys($data, ['order']) || ! is_array($data['order']) || ! array_is_list($data['order'])) {
                $this->fail();
            }

            if (count($data['order']) !== count($blocks)) {
                $this->fail();
            }

            $rows = [];

            foreach ($data['order'] as $id) {
                if (! is_string($id)) {
                    $this->fail();
                }

                $rows[] = ['id' => $id, 'type' => $this->blockTypeForId($blocks, $id), 'title' => '', 'subtitle' => '', 'cta' => ''];
            }

            return ['action' => 'reorder', 'sections' => $this->validateReorder($rows, $blocks), 'colors' => null];
        }

        if ($action === 'colors') {
            return ['action' => 'colors', 'sections' => [], 'colors' => $this->validatedPalette($data)];
        }

        if (! $this->hasExactKeys($data, ['sections']) || ! is_array($data['sections']) || ! array_is_list($data['sections'])) {
            $this->fail();
        }

        return ['action' => 'copy', 'sections' => $this->validateCopy($data['sections'], $blocks), 'colors' => null];
    }

    /**
     * @param  array<int, array{id: string, type: string, title: string|null}>  $blocks
     */
    private function blockTypeForId(array $blocks, string $id): string
    {
        foreach ($blocks as $block) {
            if ($block['id'] === $id) {
                return $block['type'];
            }
        }

        $this->fail();
    }

    /**
     * @param  array<int, array{id: string, type: string, title: string|null}>  $blocks
     * @param  array{nodes: array<int, array<string, mixed>>, colors: array<string, string>}  $context
     * @param  array<int, string>  $schemaActions
     * @param  array<int, array{id: int, alt_text: string|null}>  $availableMedia
     * @param  array<string, mixed>|null  $catalog
     * @return array<string, mixed>
     */
    private function modelPayload(
        string $prompt,
        string $page,
        array $blocks,
        array $context,
        array $schemaActions,
        array $availableMedia,
        ?array $catalog = null,
        bool $autoExtensions = false,
        bool $fullTreeReorder = false,
    ): array {
        $availableTypes = self::availableTypesForPage($page);
        $newTypes = in_array('create', $schemaActions, true)
            ? array_values(array_intersect($autoExtensions ? self::EXTENDED_TYPES : self::ALLOWED_TYPES, $availableTypes))
            : [];
        $copyTypes = in_array('copy', $schemaActions, true) ? self::COPY_TYPES : [];
        $payload = [
            'prompt' => $prompt,
            'page' => $page,
            'blocks' => array_map(
                static fn (array $block): array => ['id' => $block['id'], 'type' => $block['type'], 'title' => $block['title']],
                $blocks,
            ),
            'context' => $context,
            'allowed_actions' => $schemaActions,
            'allowed_new_types' => $newTypes,
            'allowed_copy_types' => $copyTypes,
            'full_tree_reorder' => $fullTreeReorder,
            'global_theme_page' => 'home',
            'available_block_catalog' => $this->availableBlockCatalog($availableTypes, $newTypes, $copyTypes),
            'block_types' => $this->blockTypeHints($blocks, $context['nodes'], $availableTypes),
        ];

        if ($autoExtensions && $catalog !== null) {
            $payload['store_products'] = $catalog['products'];
            $payload['store_categories'] = $catalog['categories'];
            $payload['available_media'] = $catalog['media'];
        } elseif ($availableMedia !== [] || $schemaActions === ['create']) {
            $payload['available_media'] = $availableMedia;
        }

        return $payload;
    }

    /**
     * @param  array<int, string>  $schemaActions
     * @param  array<int, array{id: string, type: string, title: string|null}>  $blocks
     * @return array<string, mixed>
     */
    private function responseSchema(
        array $schemaActions,
        array $blocks,
        bool $expectMedia,
        bool $autoExtensions = false,
    ): array {
        $typeEnum = array_values(array_unique(array_merge(
            array_column($blocks, 'type'),
            $autoExtensions ? self::EXTENDED_TYPES : self::ALLOWED_TYPES,
            self::COPY_TYPES,
        )));

        $properties = [
            'id' => ['type' => 'string'],
            'type' => ['type' => 'string', 'enum' => $typeEnum],
            'title' => ['type' => 'string', 'description' => 'Heading/title up to 255 characters; shorter type-specific limits still apply.'],
            'subtitle' => ['type' => 'string', 'description' => 'RichTextSection body up to '.self::MAX_RICH_TEXT_BODY.' characters; other block subtitles up to '.self::MAX_SECTION_TEXT.' characters.'],
            'cta' => ['type' => 'string'],
        ];
        $required = ['id', 'type', 'title', 'subtitle', 'cta'];

        if ($expectMedia || $autoExtensions) {
            $properties['media_id'] = ['type' => 'integer'];
        }

        if ($expectMedia) {
            $required[] = 'media_id';
        }

        if ($autoExtensions) {
            $properties['category_slug'] = ['type' => 'string'];
            $properties['items'] = [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'title' => ['type' => 'string'],
                        'category_slug' => ['type' => 'string'],
                        'media_id' => ['type' => 'integer'],
                    ],
                    'additionalProperties' => false,
                ],
            ];

            $leafProperties = $properties;
            $leafProperties['type'] = [
                'type' => 'string',
                'enum' => array_values(array_diff(self::EXTENDED_TYPES, ['GridSection'])),
            ];
            $properties['columns'] = [
                'type' => 'array',
                'items' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => $leafProperties,
                        'required' => $required,
                        'additionalProperties' => false,
                    ],
                ],
            ];
        }

        $sectionSchema = [
            'type' => 'array',
            // Gemini rejects schemas with too many states; server validation still enforces item bounds.
            'items' => [
                'type' => 'object',
                'properties' => $properties,
                'required' => $required,
                'additionalProperties' => false,
            ],
        ];

        return [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => $schemaActions],
                'sections' => $sectionSchema,
                'colors' => [
                    'type' => 'object',
                    'properties' => [
                        'primary' => ['type' => 'string'],
                        'background' => ['type' => 'string'],
                        'foreground' => ['type' => 'string'],
                    ],
                    'required' => ['primary', 'background', 'foreground'],
                    'additionalProperties' => false,
                ],
                'message' => ['type' => 'string'],
            ],
            'required' => ['action', 'sections', 'colors'],
            'additionalProperties' => false,
        ];
    }

    /**
     * @param  array<int, array{id: string, type: string, title: string|null}>  $blocks
     * @return array<int, array{id: string, type: string, title: string|null}>
     */
    private function cleanBlocks(array $blocks): array
    {
        return array_map(function (array $block): array {
            if (! in_array($block['type'], SitePageService::COMPONENT_TYPES, true)) {
                throw ValidationException::withMessages(['blocks' => ['Khối không được phép: '.$block['type']]]);
            }

            $title = $block['title'] ?? null;

            if ($title !== null && ! $this->guard->untrustedInputIsSafe($title)) {
                throw ValidationException::withMessages(['blocks' => ['Nội dung bản nháp chưa phù hợp để gửi cho AI. Vui lòng kiểm tra các khối có sẵn.']]);
            }

            return [
                'id' => mb_substr($block['id'], 0, 150),
                'type' => $block['type'],
                'title' => $title !== null ? $this->guard->sanitizeUntrusted(strip_tags($title), 255) : null,
            ];
        }, $blocks);
    }

    /**
     * @param  array<string, mixed>  $context  Normalizes the containers even if a non-HTTP caller supplies malformed data.
     * @return array{nodes: array<int, array<string, mixed>>, colors: array<string, string>}
     */
    private function normalizeContext(array $context): array
    {
        return [
            'nodes' => isset($context['nodes']) && is_array($context['nodes']) ? array_values($context['nodes']) : [],
            'colors' => isset($context['colors']) && is_array($context['colors']) ? $context['colors'] : [],
        ];
    }

    /**
     * A new client supplies exact block identities for the entire layout tree.
     * The older context lacked IDs; keep its root-only reorder contract.
     * Reject mixed/mismatched identity, impossible parent/slot or duplicate IDs
     * before Gemini receives a request. The tree is supplied by the editor,
     * not trusted as authority to modify persisted pages.
     *
     * @return array<int, array{id: string, type: string, title: string|null}>|null
     */
    private function verifiedTreeBlocks(array $blocks, array $nodes): ?array
    {
        if ($nodes === [] || ! array_filter($nodes, static fn (array $node): bool => array_key_exists('id', $node))) {
            return null;
        }

        $sources = [];
        $seen = [];
        $top = [];

        foreach ($nodes as $index => $node) {
            $id = $node['id'] ?? null;
            $type = $node['type'] ?? null;
            $parent = $node['parent'] ?? null;
            $slot = $node['slot'] ?? null;

            if (! is_string($id) || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,149}\z/', $id) !== 1
                || isset($seen[$id]) || ! is_string($type) || ! in_array($type, SitePageService::COMPONENT_TYPES, true)
                || ! array_key_exists('parent', $node)) {
                throw ValidationException::withMessages(['context.nodes' => ['Mã hoặc loại khối không hợp lệ/trùng trong cây bố cục.']]);
            }

            if ($parent === null) {
                if ($slot === null) {
                    $top[] = ['id' => $id, 'type' => $type];
                } elseif (! is_string($slot) || preg_match('/\Alegacy-zone-[1-9][0-9]{0,2}\z/', $slot) !== 1) {
                    throw ValidationException::withMessages(['context.nodes' => ['Nhóm khối không hợp lệ.']]);
                }
            } elseif (! is_int($parent) || $parent < 0 || $parent >= $index
                || ($nodes[$parent]['type'] ?? null) !== 'GridSection'
                || ! is_string($slot) || ! in_array($slot, SitePageService::GRID_SLOT_NAMES, true)
                || $type === 'GridSection') {
                throw ValidationException::withMessages(['context.nodes' => ['Cấu trúc cha/cột của khối không hợp lệ.']]);
            }

            $seen[$id] = true;
            $sources[] = ['id' => $id, 'type' => $type, 'title' => $node['title'] ?? null];
        }

        $expected = array_map(static fn (array $block): array => ['id' => $block['id'], 'type' => $block['type']], $blocks);

        if ($top !== $expected) {
            throw ValidationException::withMessages(['context.nodes' => ['Cây khối không khớp với danh sách khối cấp cao nhất.']]);
        }

        return $sources;
    }

    /**
     * Model returns a flat depth-first permutation. Sort only sibling groups,
     * then require its order to match that traversal exactly. Legacy zones,
     * parents and grid columns stay in their original scope.
     */
    private function validateTreeReorder(array $rows, array $treeBlocks, array $nodes): array
    {
        $sections = $this->validateReorder($rows, $treeBlocks);
        $rank = array_flip(array_column($sections, 'id'));
        $groups = [];

        foreach ($nodes as $index => $node) {
            $parent = $node['parent'];
            $slot = $node['slot'] ?? '';
            $key = ($parent === null ? 'root' : 'parent-'.$parent).':'.$slot;
            $groups[$key][] = $index;
        }

        $ordered = [];
        $walk = function (string $key) use (&$walk, &$ordered, $groups, $nodes, $rank): void {
            $indexes = $groups[$key] ?? [];
            usort($indexes, static fn (int $a, int $b): int => $rank[$nodes[$a]['id']] <=> $rank[$nodes[$b]['id']]);

            foreach ($indexes as $index) {
                $ordered[] = $nodes[$index]['id'];

                foreach (SitePageService::GRID_SLOT_NAMES as $slot) {
                    $walk('parent-'.$index.':'.$slot);
                }
            }
        };

        $walk('root:');
        foreach (array_keys($groups) as $key) {
            if (str_starts_with($key, 'root:legacy-zone-')) {
                $walk($key);
            }
        }

        if ($ordered !== array_column($sections, 'id')) {
            throw ValidationException::withMessages(['layout' => ['Chỉ được sắp xếp trong cùng cha/cột hoặc nhóm khối.']]);
        }

        return $sections;
    }

    /** @return array<string, array<string, mixed>> */
    private function availableBlockCatalog(array $availableTypes, array $newTypes, array $copyTypes): array
    {
        $catalog = [];

        foreach ($availableTypes as $type) {
            $fields = match ($type) {
                'HeroSection', 'PromoBanner', 'SplitHeroSection' => 'title, description, buttonLabel, allowed media and known category slug; links unchanged for reused blocks',
                'RichTextSection' => 'title = heading up to 255 characters (optional on create), subtitle = body/content up to '.self::MAX_RICH_TEXT_BODY.' characters (required on create); plain text paragraphs; no CTA, media or arbitrary styling; copy changes only non-empty fields while retaining existing ID, parent, slot and typography',
                'ProductGrid' => 'title and known category slug; manual source and item limit',
                'CategoryGrid' => 'title and manual item limit',
                'CategoryShowcase' => 'known category item title, slug, optional allowed media',
                'ImageGallery' => 'allowed image media IDs',
                'GridSection' => '1-4 equal columns for AI-created grids; preserve slots and existing grid settings on reorder',
                'ProductHeading' => 'live product name; manual heading level, size, weight, alignment; not editable as catalog data',
                'ProductDescription', 'ProductSpecs', 'ProductReviews', 'ProductRelated', 'CollectionListing' => 'display title only; underlying catalog data is not edited',
                default => 'existing block can be reordered intact; use editor for other fields',
            };
            $catalog[$type] = [
                'purpose' => self::BLOCK_TYPE_HINTS[$type] ?? $type,
                'ai_create' => in_array($type, $newTypes, true),
                'ai_copy' => in_array($type, $copyTypes, true),
                'fields' => $fields,
            ];
        }

        return $catalog;
    }

    /**
     * @param  array<int, array{id: string, type: string, title: string|null}>  $blocks
     * @param  array<int, array<string, mixed>>  $nodes
     * @return array<string, string>
     */
    private function blockTypeHints(array $blocks, array $nodes, array $availableTypes): array
    {
        $types = array_merge($availableTypes, array_column($blocks, 'type'));

        foreach ($nodes as $node) {
            if (isset($node['type']) && is_string($node['type'])) {
                $types[] = $node['type'];
            }
        }

        $hints = [];

        foreach (array_values(array_unique($types)) as $type) {
            if (isset(self::BLOCK_TYPE_HINTS[$type])) {
                $hints[$type] = self::BLOCK_TYPE_HINTS[$type];
            }
        }

        return $hints;
    }

    /**
     * @param  array<int, mixed>  $rows
     * @param  array<int, array{id: string, type: string, title: string|null}>  $blocks
     * @param  array<string, mixed>  $catalog
     * @return array{sections: array<int, array<string, mixed>>, referenced_media_ids: array<int, int>}
     */
    private function validateAutoCreate(array $rows, array $blocks, string $page, array $catalog, int $existingTreeCount): array
    {
        $count = count($rows);

        if ($count < 1 || $count > SitePageService::MAX_BLOCKS) {
            $this->fail();
        }

        $byId = [];

        foreach ($blocks as $block) {
            $byId[$block['id']] = $block;
        }

        $seen = [];
        $sections = [];
        $referenced = [];
        $totalBlocks = 0;

        foreach ($rows as $row) {
            if (! is_array($row) || array_diff(array_keys($row), self::AUTO_SECTION_KEYS) !== []) {
                $this->fail();
            }

            $id = $this->optionalRowString($row, 'id');
            $rawType = $row['type'] ?? null;

            if ($rawType !== null && ! is_string($rawType)) {
                $this->fail();
            }

            $type = $rawType;

            if ($id !== '') {
                if (! isset($byId[$id]) || isset($seen[$id]) || ($type !== null && $byId[$id]['type'] !== $type)) {
                    $this->fail();
                }

                $seen[$id] = true;
                $block = $byId[$id];
                $sections[] = [
                    'id' => $block['id'],
                    'type' => $block['type'],
                    'title' => $block['title'],
                    'subtitle' => null,
                    'cta' => null,
                    'media_id' => null,
                ];
                $totalBlocks++;

                if ($totalBlocks > SitePageService::MAX_BLOCKS) {
                    $this->fail();
                }

                continue;
            }

            if ($type === null || ! in_array($type, self::EXTENDED_TYPES, true) || ! in_array($type, self::availableTypesForPage($page), true)) {
                $this->fail();
            }

            $built = $this->buildAutoSection($row, $type, $catalog);
            $sections[] = $built['section'];
            $referenced = array_merge($referenced, $built['media_ids']);
            $totalBlocks += $built['block_count'];

            if ($totalBlocks > SitePageService::MAX_BLOCKS) {
                $this->fail();
            }
        }

        $sections = $this->preserveTextAdditions($sections, $blocks, $existingTreeCount);
        if (in_array($page, ['product', 'collection'], true)) {
            $retained = array_column($sections, 'id');
            foreach ($blocks as $block) {
                if (! in_array($block['id'], $retained, true)) {
                    $this->fail();
                }
            }
        }

        return [
            'sections' => $sections,
            'referenced_media_ids' => array_values(array_unique($referenced)),
        ];
    }

    /**
     * A text-only creation is additive, even on home/custom pages. If the
     * model omits or rearranges existing references, append the verified new
     * text blocks instead of deleting or reordering any of the draft.
     *
     * @param  array<int, array<string, mixed>>  $sections
     * @param  array<int, array{id: string, type: string, title: string|null}>  $blocks
     * @return array<int, array<string, mixed>>
     */
    private function preserveTextAdditions(array $sections, array $blocks, int $existingTreeCount): array
    {
        $new = array_values(array_filter($sections, static fn (array $section): bool => $section['id'] === null));
        if ($new === [] || array_filter($new, static fn (array $section): bool => $section['type'] !== 'RichTextSection') !== []) {
            return $sections;
        }
        if ($existingTreeCount + count($new) > SitePageService::MAX_BLOCKS) {
            $this->fail();
        }

        $existing = array_values(array_filter($sections, static fn (array $section): bool => $section['id'] !== null));
        if (array_column($existing, 'id') === array_column($blocks, 'id')) {
            return $sections;
        }

        return array_merge(array_map(static fn (array $block): array => [
            'id' => $block['id'],
            'type' => $block['type'],
            'title' => $block['title'],
            'subtitle' => null,
            'cta' => null,
            'media_id' => null,
        ], $blocks), $new);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $catalog
     * @return array{section: array<string, mixed>, block_count: int, media_ids: array<int, int>}
     */
    private function buildAutoSection(array $row, string $type, array $catalog): array
    {
        $isGrid = $type === 'GridSection';
        $isOldType = in_array($type, self::ALLOWED_TYPES, true);
        $titleRaw = $this->optionalRowString($row, 'title');
        $subtitleRaw = $this->optionalRowString($row, 'subtitle');
        $ctaRaw = $this->optionalRowString($row, 'cta');

        if ($isGrid) {
            if (trim($titleRaw) !== '' || trim($subtitleRaw) !== '' || trim($ctaRaw) !== '') {
                $this->fail();
            }

            $title = null;
            $subtitle = null;
            $cta = null;
        } elseif ($type === 'RichTextSection') {
            $this->assertRichTextExtras($row);
            $title = $this->text($titleRaw, 1, 255, false);
            $subtitle = $this->text($subtitleRaw, 1, self::MAX_RICH_TEXT_BODY, true, preserveLineBreaks: true);
            $cta = null;
        } else {
            $titleMax = in_array($type, ['SplitHeroSection', 'CategoryShowcase'], true) ? 180 : 255;
            $title = $this->text($titleRaw, 1, $titleMax, $isOldType);
            $subtitle = $this->text($subtitleRaw, 1, self::MAX_SECTION_TEXT, false);
            $cta = $this->text($ctaRaw, 1, self::MAX_CTA_TEXT, false);
        }

        $mediaId = $this->autoMediaId($row['media_id'] ?? null, $catalog, false);

        if (! in_array($type, self::MEDIA_TYPES, true)) {
            $mediaId = null;
        }

        $categorySlug = $this->autoCategorySlug($row['category_slug'] ?? null, $catalog, $type);
        $referenced = $mediaId !== null ? [$mediaId] : [];

        if ($isGrid) {
            if (array_key_exists('items', $row) && $row['items'] !== null && (! is_array($row['items']) || $row['items'] !== [])) {
                $this->fail();
            }

            $rawColumns = $row['columns'] ?? null;

            if (! is_array($rawColumns) || ! array_is_list($rawColumns)) {
                $this->fail();
            }

            $columnCount = count($rawColumns);

            if ($columnCount < 1 || $columnCount > 4) {
                $this->fail();
            }

            $columns = [];
            $nestedCount = 0;

            foreach ($rawColumns as $column) {
                if (! is_array($column) || ! array_is_list($column)) {
                    $this->fail();
                }

                $leafSections = [];

                foreach ($column as $leafRow) {
                    if (! is_array($leafRow) || array_diff(array_keys($leafRow), self::AUTO_SECTION_KEYS) !== []) {
                        $this->fail();
                    }

                    if ($this->optionalRowString($leafRow, 'id') !== '') {
                        $this->fail();
                    }

                    $leafType = $leafRow['type'] ?? null;

                    if (! is_string($leafType) || ! in_array($leafType, self::EXTENDED_TYPES, true) || $leafType === 'GridSection') {
                        $this->fail();
                    }

                    if (
                        array_key_exists('columns', $leafRow)
                        && $leafRow['columns'] !== null
                        && $leafRow['columns'] !== []
                    ) {
                        $this->fail();
                    }

                    $leaf = $this->buildAutoSection($leafRow, $leafType, $catalog);
                    $leafSections[] = $leaf['section'];
                    $nestedCount += $leaf['block_count'];
                    $referenced = array_merge($referenced, $leaf['media_ids']);
                }

                $columns[] = $leafSections;
            }

            $section = [
                'id' => null,
                'type' => 'GridSection',
                'title' => null,
                'subtitle' => null,
                'cta' => null,
                'media_id' => null,
                'columns' => $columns,
            ];

            return [
                'section' => $section,
                'block_count' => 1 + $nestedCount,
                'media_ids' => $referenced,
            ];
        }

        if (
            array_key_exists('columns', $row)
            && $row['columns'] !== null
            && (! is_array($row['columns']) || $row['columns'] !== [])
        ) {
            $this->fail();
        }

        $rawItems = $row['items'] ?? null;
        $items = null;

        if ($type === 'CategoryShowcase') {
            if (
                ! is_array($rawItems)
                || ! array_is_list($rawItems)
                || count($rawItems) < 1
                || count($rawItems) > self::MAX_SECTION_ITEMS
            ) {
                $this->fail();
            }

            $items = [];

            foreach ($rawItems as $item) {
                if (
                    ! is_array($item)
                    || array_diff(array_keys($item), ['title', 'category_slug', 'media_id']) !== []
                    || ! array_key_exists('title', $item)
                    || ! array_key_exists('category_slug', $item)
                ) {
                    $this->fail();
                }

                $itemTitle = $this->text($item['title'], 1, 180, true);
                $itemSlug = $item['category_slug'];

                if (! is_string($itemSlug) || ! isset($catalog['category_slugs'][trim($itemSlug)])) {
                    $this->fail();
                }

                $itemMedia = $this->autoMediaId($item['media_id'] ?? null, $catalog, false);

                if ($itemMedia !== null) {
                    $referenced[] = $itemMedia;
                }

                $items[] = [
                    'title' => $itemTitle,
                    'category_slug' => trim($itemSlug),
                    'media_id' => $itemMedia,
                ];
            }
        } elseif ($type === 'ImageGallery') {
            if (
                ! is_array($rawItems)
                || ! array_is_list($rawItems)
                || count($rawItems) < 1
                || count($rawItems) > self::MAX_SECTION_ITEMS
            ) {
                $this->fail();
            }

            $items = [];

            foreach ($rawItems as $item) {
                if (
                    ! is_array($item)
                    || array_diff(array_keys($item), ['media_id']) !== []
                    || ! array_key_exists('media_id', $item)
                ) {
                    $this->fail();
                }

                $itemMedia = $this->autoMediaId($item['media_id'], $catalog, true);

                if ($itemMedia === null) {
                    $this->fail();
                }

                $referenced[] = $itemMedia;
                $items[] = ['media_id' => $itemMedia];
            }
        } elseif ($rawItems !== null && (! is_array($rawItems) || $rawItems !== [])) {
            $this->fail();
        }

        $section = [
            'id' => null,
            'type' => $type,
            'title' => $title,
            'subtitle' => $subtitle,
            'cta' => $cta,
            'media_id' => $mediaId,
        ];

        if ($categorySlug !== null) {
            $section['category_slug'] = $categorySlug;
        }

        if ($items !== null) {
            $section['items'] = $items;
        }

        return [
            'section' => $section,
            'block_count' => 1,
            'media_ids' => $referenced,
        ];
    }

    /**
     * @param  array<string, mixed>  $catalog
     */
    private function autoMediaId(mixed $raw, array $catalog, bool $required): ?int
    {
        if ($raw === null || $raw === 0) {
            if ($required) {
                $this->fail();
            }

            return null;
        }

        if (! is_int($raw) || $raw < 1 || ! isset($catalog['media_ids'][$raw])) {
            $this->fail();
        }

        return $raw;
    }

    /**
     * @param  array<string, mixed>  $catalog
     */
    private function autoCategorySlug(mixed $raw, array $catalog, string $type): ?string
    {
        if ($raw === null) {
            return null;
        }

        if (! is_string($raw)) {
            $this->fail();
        }

        $slug = trim($raw);

        if ($slug === '') {
            return null;
        }

        if (! in_array($type, self::CATEGORY_SLUG_TYPES, true) || ! isset($catalog['category_slugs'][$slug])) {
            $this->fail();
        }

        return $slug;
    }

    /**
     * @param  array<int, int>  $ids
     * @param  array<string, mixed>  $catalog
     * @return array<int, array{id: int, url: string, alt_text: string|null, mime_type: string, width: int|null, height: int|null}>
     */
    private function trustedMediaList(array $ids, array $catalog): array
    {
        $metadata = [];

        foreach ($catalog['media'] as $row) {
            $metadata[(int) $row['id']] = $row;
        }

        $list = [];

        foreach ($ids as $id) {
            $media = $catalog['response_media'][$id] ?? null;

            if (! $media instanceof Media) {
                $this->fail();
            }

            $meta = $metadata[$id] ?? null;
            $width = is_array($meta) && isset($meta['width']) && is_int($meta['width']) ? $meta['width'] : null;
            $height = is_array($meta) && isset($meta['height']) && is_int($meta['height']) ? $meta['height'] : null;

            $list[] = [
                'id' => (int) $media->id,
                'url' => (string) $media->url,
                'alt_text' => is_string($media->alt_text) ? $media->alt_text : null,
                'mime_type' => (string) $media->mime_type,
                'width' => $width,
                'height' => $height,
            ];
        }

        return $list;
    }

    /**
     * @param  array<int, array{id: string, type: string, title: string|null}>  $blocks
     * @param  array<int, array{id: int, alt_text: string|null}>  $availableMedia
     * @return array<int, array<string, mixed>>
     */
    private function validateCreate(array $rows, array $blocks, array $availableMedia, string $page, bool $expectMedia): array
    {
        $count = count($rows);

        if ($count < 1 || $count > SitePageService::MAX_BLOCKS) {
            $this->fail();
        }

        $byId = [];

        foreach ($blocks as $block) {
            $byId[$block['id']] = $block;
        }

        $allowedMediaIds = array_column($availableMedia, 'id');
        $rowKeys = ['id', 'type', 'title', 'subtitle', 'cta', 'media_id'];
        $seen = [];
        $sections = [];

        foreach ($rows as $row) {
            if (! is_array($row) || array_diff(array_keys($row), $rowKeys) !== []) {
                $this->fail();
            }

            $id = $this->optionalRowString($row, 'id');
            $rawType = $row['type'] ?? null;

            if ($rawType !== null && ! is_string($rawType)) {
                $this->fail();
            }

            $type = $rawType;
            $title = $this->optionalRowString($row, 'title');
            $subtitle = $this->optionalRowString($row, 'subtitle');
            $cta = $this->optionalRowString($row, 'cta');

            if ($id !== '') {
                if (! isset($byId[$id]) || isset($seen[$id]) || ($type !== null && $byId[$id]['type'] !== $type)) {
                    $this->fail();
                }

                $seen[$id] = true;
                $block = $byId[$id];
                $sections[] = [
                    'id' => $block['id'],
                    'type' => $block['type'],
                    'title' => $block['title'],
                    'subtitle' => null,
                    'cta' => null,
                    'media_id' => null,
                ];

                continue;
            }

            if ($type === null || ! in_array($type, self::ALLOWED_TYPES, true) || ! in_array($type, self::availableTypesForPage($page), true)) {
                $this->fail();
            }

            $mediaId = null;
            $rawMedia = $row['media_id'] ?? 0;

            if (! is_int($rawMedia) || $rawMedia < 0) {
                $this->fail();
            }

            if ($expectMedia) {
                if ($rawMedia > 0 && ! in_array($rawMedia, $allowedMediaIds, true)) {
                    $this->fail();
                }

                $supportsMedia = in_array($type, ['HeroSection', 'PromoBanner'], true);
                $mediaId = $supportsMedia && $rawMedia > 0 ? $rawMedia : null;
            }

            if ($type === 'RichTextSection') {
                $this->assertRichTextExtras($row);
            }

            $sections[] = [
                'id' => null,
                'type' => $type,
                'title' => $this->text($title, 1, 255, $type !== 'RichTextSection'),
                'subtitle' => $this->text($subtitle, 1, $type === 'RichTextSection' ? self::MAX_RICH_TEXT_BODY : self::MAX_SECTION_TEXT, $type === 'RichTextSection', preserveLineBreaks: $type === 'RichTextSection'),
                'cta' => $this->text($cta, 1, self::MAX_CTA_TEXT, false),
                'media_id' => $mediaId,
            ];
        }

        $sections = $this->preserveTextAdditions($sections, $blocks, count($blocks));
        if (in_array($page, ['product', 'collection'], true)) {
            $retained = array_column($sections, 'id');
            foreach ($blocks as $block) {
                if (! in_array($block['id'], $retained, true)) {
                    $this->fail();
                }
            }
        }

        return $sections;
    }

    /**
     * @param  array<int, mixed>  $rows
     * @param  array<int, array{id: string, type: string, title: string|null}>  $blocks
     * @return array<int, array<string, mixed>>
     */
    private function validateReorder(array $rows, array $blocks): array
    {
        $count = count($blocks);

        if ($count < 1 || count($rows) !== $count) {
            $this->fail();
        }

        $byId = [];

        foreach ($blocks as $block) {
            $byId[$block['id']] = $block;
        }

        $seen = [];
        $sections = [];
        $rowKeys = ['id', 'type', 'title', 'subtitle', 'cta', 'media_id'];

        foreach ($rows as $row) {
            if (! is_array($row) || array_diff(array_keys($row), $rowKeys) !== [] || ! array_key_exists('id', $row) || ! is_string($row['id'])) {
                $this->fail();
            }

            if (array_key_exists('type', $row) && $row['type'] !== null && ! is_string($row['type'])) {
                $this->fail();
            }

            foreach (['title', 'subtitle', 'cta'] as $key) {
                if (array_key_exists($key, $row) && $row[$key] !== null && ! is_string($row[$key])) {
                    $this->fail();
                }
            }

            $id = $row['id'];
            $type = $row['type'] ?? null;

            if (! isset($byId[$id]) || isset($seen[$id]) || ($type !== null && $byId[$id]['type'] !== $type)) {
                $this->fail();
            }

            $seen[$id] = true;
            $block = $byId[$id];
            $sections[] = [
                'id' => $block['id'],
                'type' => $block['type'],
                'title' => $block['title'],
                'subtitle' => null,
                'cta' => null,
                'media_id' => null,
            ];
        }

        if (count($seen) !== $count) {
            $this->fail();
        }

        return $sections;
    }

    /**
     * @param  array<int, mixed>  $rows
     * @param  array<int, array{id: string, type: string, title: string|null}>  $blocks
     * @return array<int, array<string, mixed>>
     */
    private function validateCopy(array $rows, array $blocks): array
    {
        if ($rows === []) {
            $this->fail();
        }

        $byId = [];

        foreach ($blocks as $block) {
            $byId[$block['id']] = $block;
        }

        $seen = [];
        $generated = [];
        $rowKeys = ['id', 'type', 'title', 'subtitle', 'cta', 'media_id'];

        foreach ($rows as $row) {
            if (! is_array($row) || array_diff(array_keys($row), $rowKeys) !== [] || ! array_key_exists('id', $row) || ! is_string($row['id']) || ! array_key_exists('title', $row)) {
                $this->fail();
            }

            if (array_key_exists('type', $row) && $row['type'] !== null && ! is_string($row['type'])) {
                $this->fail();
            }

            $subtitleRaw = $this->optionalRowString($row, 'subtitle');
            $ctaRaw = $this->optionalRowString($row, 'cta');
            $id = $row['id'];
            $type = $row['type'] ?? null;

            if (! isset($byId[$id]) || isset($seen[$id])) {
                $this->fail();
            }

            $block = $byId[$id];

            if (($type !== null && $block['type'] !== $type) || ! in_array($block['type'], self::COPY_TYPES, true)) {
                $this->fail();
            }

            $type = $block['type'];

            $seen[$id] = true;
            $title = $this->text($row['title'], 1, 255, $type !== 'RichTextSection');

            if (in_array($type, ['HeroSection', 'PromoBanner'], true)) {
                $subtitle = $this->text($subtitleRaw, 1, self::MAX_SECTION_TEXT, false);
                $cta = $this->text($ctaRaw, 1, self::MAX_CTA_TEXT, false);
            } elseif ($type === 'RichTextSection') {
                $this->assertRichTextExtras($row);
                $subtitle = $this->text($subtitleRaw, 1, self::MAX_RICH_TEXT_BODY, false, preserveLineBreaks: true);
                if ($title === null && $subtitle === null) {
                    $this->fail();
                }
                $cta = null;
            } else {
                if (trim($subtitleRaw) !== '' || trim($ctaRaw) !== '') {
                    $this->fail();
                }

                $subtitle = null;
                $cta = null;
            }

            $generated[$id] = [
                'id' => $block['id'],
                'type' => $block['type'],
                'title' => $title,
                'subtitle' => $subtitle,
                'cta' => $cta,
                'media_id' => null,
            ];
        }

        $sections = [];

        foreach ($blocks as $block) {
            if (isset($generated[$block['id']])) {
                $sections[] = $generated[$block['id']];
            }
        }

        return $sections;
    }

    /**
     * @return array{primary: string, background: string, foreground: string}
     */
    private function validatedPalette(mixed $colors): array
    {
        if (! is_array($colors) || ! $this->hasExactKeys($colors, ['primary', 'background', 'foreground'])) {
            $this->fail();
        }

        $palette = [];

        foreach (['primary', 'background', 'foreground'] as $key) {
            $value = $colors[$key];

            if (! is_string($value) || preg_match('/^#[0-9A-Fa-f]{6}$/', $value) !== 1) {
                $this->fail();
            }

            $palette[$key] = $value;
        }

        return $palette;
    }

    private function assertNonColorPalette(mixed $colors): void
    {
        if ($colors === null || $colors === []) {
            return;
        }

        if (! is_array($colors) || ! $this->hasExactKeys($colors, ['primary', 'background', 'foreground'])) {
            $this->fail();
        }

        foreach (['primary', 'background', 'foreground'] as $key) {
            $value = $colors[$key];

            if (! is_string($value)) {
                $this->fail();
            }

            if ($value !== '' && preg_match('/^#[0-9A-Fa-f]{6}$/', $value) !== 1) {
                $this->fail();
            }
        }
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function optionalRowString(array $row, string $key): string
    {
        if (! array_key_exists($key, $row) || $row[$key] === null) {
            return '';
        }

        if (! is_string($row[$key])) {
            $this->fail();
        }

        return $row[$key];
    }

    /**
     * @param  array<int, int>  $mediaIds
     * @return array<int, array{id: int, alt_text: string|null}>
     */
    private function validatedMedia(array $mediaIds): array
    {
        $ids = array_values(array_unique($mediaIds));

        if ($ids === []) {
            return [];
        }

        $rows = Media::query()->whereIn('id', $ids)->get(['id', 'alt_text', 'mime_type']);

        if ($rows->count() !== count($ids)) {
            throw ValidationException::withMessages(['media_ids' => ['Ảnh không tồn tại trong thư viện của cửa hàng.']]);
        }

        foreach ($rows as $row) {
            if (! str_starts_with(strtolower((string) $row->mime_type), 'image/')) {
                throw ValidationException::withMessages(['media_ids' => ['Chỉ được chọn tệp hình ảnh trong thư viện.']]);
            }
        }

        return $rows
            ->sortBy('id')
            ->map(fn (Media $media): array => [
                'id' => (int) $media->id,
                'alt_text' => $this->guard->sanitizeUntrusted($media->alt_text, 120),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array{id: string, type: string, title: string|null}>  $blocks
     */
    private function assertUniqueBlockIds(array $blocks): void
    {
        $ids = array_column($blocks, 'id');

        if (count(array_unique($ids)) !== count($ids)) {
            throw ValidationException::withMessages(['blocks' => ['Mã khối bị trùng.']]);
        }
    }

    /**
     * @param  array<int, array{id: string, type: string, title: string|null}>  $blocks
     */
    private function assertHasBlocks(array $blocks): void
    {
        if ($blocks === []) {
            throw ValidationException::withMessages(['blocks' => ['Cần ít nhất một khối hiện có.']]);
        }
    }

    /**
     * @param  array<int, array{id: string, type: string, title: string|null}>  $blocks
     * @return array<int, array{id: string, type: string, title: string|null}>
     */
    private function eligibleCopyBlocks(array $blocks): array
    {
        return array_values(array_filter(
            $blocks,
            static fn (array $block): bool => in_array($block['type'], self::COPY_TYPES, true),
        ));
    }

    /** @param  array<string, mixed>  $row */
    private function assertRichTextExtras(array $row): void
    {
        if (trim($this->optionalRowString($row, 'cta')) !== ''
            || ! in_array($row['media_id'] ?? null, [null, 0], true)
            || ! in_array($row['category_slug'] ?? null, [null, ''], true)
            || ! in_array($row['items'] ?? null, [null, []], true)
            || ! in_array($row['columns'] ?? null, [null, []], true)) {
            $this->fail();
        }
    }

    private function text(mixed $value, int $min, int $max, bool $required, bool $preserveLineBreaks = false): ?string
    {
        if (! is_string($value)) {
            $this->fail();
        }

        if (trim($value) === '') {
            if ($required) {
                $this->fail();
            }

            return null;
        }

        $clean = $this->guard->cleanGeneratedText($value, $min, $max, $preserveLineBreaks);

        if ($clean === null) {
            throw ValidationException::withMessages(['layout' => ['Nội dung AI tạo chưa đáp ứng yêu cầu an toàn, định dạng hoặc độ dài. Vui lòng thử lại.']]);
        }

        return $clean;
    }

    private function fail(): never
    {
        throw ValidationException::withMessages(['layout' => ['AI chưa tạo được đề xuất bố cục hợp lệ. Vui lòng thử lại với yêu cầu cụ thể hơn.']]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $expected
     */
    private function hasExactKeys(array $data, array $expected): bool
    {
        $actual = array_keys($data);
        sort($actual);
        sort($expected);

        return $actual === $expected;
    }
}
