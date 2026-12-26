<?php

namespace App\Http\Controllers\Api\Merchant;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\UserTenant;
use App\Services\Ai\AiCapabilityMap;
use App\Services\Ai\AiGuard;
use App\Services\Ai\AiLayoutService;
use App\Services\Ai\AiSettingsService;
use App\Services\Platform\TenantEntitlementService;
use App\Services\SitePage\SitePageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AiLayoutController extends Controller
{
    private const MAX_PROMPT_LENGTH = AiLayoutService::MAX_PROMPT_LENGTH;

    private const NODE_TEXT_LIMITS = [
        'slot' => 50,
        'title' => 255,
        'description' => 1000,
        'buttonLabel' => 255,
        'preset' => 50,
        'align' => 50,
        'headingLevel' => 4,
        'headingSize' => 10,
        'headingWeight' => 12,
        'bodySize' => 10,
        'bodyWeight' => 12,
    ];

    public function __construct(
        private readonly AiSettingsService $settings,
        private readonly TenantEntitlementService $entitlements,
        private readonly AiLayoutService $layout,
        private readonly AiGuard $guard,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $payload = $request->all();

        if (array_diff(array_keys($payload), ['action', 'prompt', 'page', 'blocks', 'context', 'media_ids']) !== []) {
            throw ValidationException::withMessages(['layout' => ['Chỉ chấp nhận các trường action, prompt, page, blocks, context, media_ids.']]);
        }

        if (strlen($request->getContent()) > SitePageService::MAX_PAYLOAD_BYTES) {
            throw ValidationException::withMessages(['layout' => ['Dữ liệu gửi lên vượt quá giới hạn cho phép.']]);
        }

        $validated = $request->validate([
            'action' => ['required', 'string', Rule::in(array_merge(['auto'], array_keys(AiCapabilityMap::LAYOUT_ACTIONS)))],
            'prompt' => ['required', 'string', 'max:'.self::MAX_PROMPT_LENGTH],
            'page' => ['required', 'string', Rule::in(AiLayoutService::ALLOWED_PAGES)],
            'blocks' => ['present', 'array', 'max:'.SitePageService::MAX_BLOCKS],
            'blocks.*.id' => ['required', 'string', 'max:150'],
            'blocks.*.type' => ['required', 'string', 'max:100'],
            'blocks.*.title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'media_ids' => ['sometimes', 'nullable', 'array', 'max:20'],
            'media_ids.*' => ['integer', 'min:1', 'distinct'],
        ]);

        if ($validated['action'] === 'auto' && array_key_exists('media_ids', $payload)) {
            throw ValidationException::withMessages(['media_ids' => ['Chế độ tự chọn thao tác không nhận media_ids.']]);
        }

        if (! array_is_list($validated['blocks'])) {
            throw ValidationException::withMessages(['blocks' => ['Danh sách khối không hợp lệ.']]);
        }

        $blocks = [];

        foreach ($validated['blocks'] as $index => $block) {
            $rawBlock = $request->input("blocks.{$index}");

            if (! is_array($rawBlock) || array_diff(array_keys($rawBlock), ['id', 'type', 'title']) !== []) {
                throw ValidationException::withMessages(["blocks.{$index}" => ['Khối chỉ gồm id, type và title.']]);
            }

            $blocks[] = [
                'id' => (string) $block['id'],
                'type' => (string) $block['type'],
                'title' => array_key_exists('title', $block) && $block['title'] !== null ? (string) $block['title'] : null,
            ];
        }

        $context = ['nodes' => [], 'colors' => []];

        if (array_key_exists('context', $payload)) {
            $context = $this->validatedContext($payload['context']);
        } elseif ($validated['action'] === 'auto') {
            throw ValidationException::withMessages(['context' => ['Thiếu ngữ cảnh bố cục.']]);
        }

        $mediaIds = [];

        if (array_key_exists('media_ids', $validated) && $validated['media_ids'] !== null) {
            if (! array_is_list($validated['media_ids'])) {
                throw ValidationException::withMessages(['media_ids' => ['Danh sách ảnh không hợp lệ.']]);
            }

            $mediaIds = array_map('intval', $validated['media_ids']);
        }

        $membership = $request->attributes->get('tenant_membership');

        if (! $membership instanceof UserTenant) {
            abort(403, 'Forbidden: You do not belong to this store.');
        }

        $this->entitlements->requireFeature('ai_puck');
        $stored = $this->settings->get();
        $effective = $this->settings->effective($stored, $membership->effectivePermissions(), $this->entitlements->currentFeatures());

        if (! ($effective['merchant'] ?? false)) {
            abort(403, 'Chức năng này chưa được bật hoặc bạn không có quyền sử dụng.');
        }

        if ($validated['action'] === 'auto') {
            $allowedActions = [];

            foreach (AiCapabilityMap::LAYOUT_ACTIONS as $candidate => $topic) {
                if (($effective[$topic] ?? false) && ($candidate !== 'colors' || $validated['page'] === 'home')) {
                    $allowedActions[] = $candidate;
                }
            }

            if ($allowedActions === []) {
                if ($validated['page'] !== 'home' && ($effective['layout_colors'] ?? false)) {
                    throw ValidationException::withMessages(['action' => ['Màu sắc dùng chung toàn cửa hàng. Hãy mở mục Màu sắc để chỉnh tại trang chủ.']]);
                }
                abort(403, 'Chức năng này chưa được bật hoặc bạn không có quyền sử dụng.');
            }
        } else {
            $topic = AiCapabilityMap::LAYOUT_ACTIONS[$validated['action']];

            if (! ($effective[$topic] ?? false)) {
                abort(403, 'Chức năng này chưa được bật hoặc bạn không có quyền sử dụng.');
            }

            if ($validated['action'] === 'colors' && $validated['page'] !== 'home') {
                throw ValidationException::withMessages(['action' => ['Màu sắc dùng chung toàn cửa hàng. Hãy mở mục Màu sắc để chỉnh tại trang chủ.']]);
            }

            $allowedActions = [$validated['action']];
        }

        $result = $this->layout->generate(
            $validated['action'],
            $validated['prompt'],
            $blocks,
            $mediaIds,
            $validated['page'],
            $context,
            $allowedActions,
            $membership->effectivePermissions(),
        );

        return ApiResponse::item($result);
    }

    /**
     * @return array{nodes: array<int, array<string, mixed>>, colors: array<string, string>}
     */
    private function validatedContext(mixed $raw): array
    {
        if (! is_array($raw) || ! $this->hasExactKeys($raw, ['nodes', 'colors'])) {
            throw ValidationException::withMessages(['context' => ['Ngữ cảnh chỉ gồm nodes và colors.']]);
        }

        if (! is_array($raw['nodes']) || ! array_is_list($raw['nodes'])) {
            throw ValidationException::withMessages(['context.nodes' => ['Danh sách nút không hợp lệ.']]);
        }

        if (count($raw['nodes']) > SitePageService::MAX_BLOCKS) {
            throw ValidationException::withMessages(['context.nodes' => ['Danh sách nút vượt quá giới hạn cho phép.']]);
        }

        if (! is_array($raw['colors'])) {
            throw ValidationException::withMessages(['context.colors' => ['Bảng màu không hợp lệ.']]);
        }

        if ($raw['colors'] !== [] && array_is_list($raw['colors'])) {
            throw ValidationException::withMessages(['context.colors' => ['Bảng màu không hợp lệ.']]);
        }

        if (array_diff(array_keys($raw['colors']), ['primary', 'background', 'foreground']) !== []) {
            throw ValidationException::withMessages(['context.colors' => ['Bảng màu chỉ gồm primary, background và foreground.']]);
        }

        $colors = [];

        foreach (['primary', 'background', 'foreground'] as $key) {
            if (! array_key_exists($key, $raw['colors'])) {
                continue;
            }

            $value = $raw['colors'][$key];

            if (! is_string($value) || preg_match('/^#[0-9A-Fa-f]{6}$/', $value) !== 1) {
                throw ValidationException::withMessages(["context.colors.{$key}" => ['Màu phải có dạng #RRGGBB.']]);
            }

            $colors[$key] = $value;
        }

        $nodes = [];
        $depths = [];

        foreach ($raw['nodes'] as $index => $node) {
            if (! is_array($node) || array_diff(array_keys($node), ['id', 'type', 'parent', 'slot', 'title', 'description', 'buttonLabel', 'preset', 'align', 'headingLevel', 'headingSize', 'headingWeight', 'bodySize', 'bodyWeight']) !== []) {
                throw ValidationException::withMessages(["context.nodes.{$index}" => ['Nút chỉ gồm các trường ngữ cảnh được phép.']]);
            }

            $type = $node['type'] ?? null;
            $parent = $node['parent'] ?? null;

            if (! array_key_exists('type', $node) || ! is_string($type) || ! in_array($type, SitePageService::COMPONENT_TYPES, true)) {
                throw ValidationException::withMessages(["context.nodes.{$index}.type" => ['Loại khối không được hỗ trợ.']]);
            }

            if (! array_key_exists('parent', $node)) {
                throw ValidationException::withMessages(["context.nodes.{$index}.parent" => ['Thiếu nút cha.']]);
            }

            if ($parent !== null) {
                if (! is_int($parent) || $parent < 0 || $parent >= $index) {
                    throw ValidationException::withMessages(["context.nodes.{$index}.parent" => ['Nút cha phải trỏ tới một nút đứng trước.']]);
                }
            }

            $depth = $parent === null ? 1 : $depths[$parent] + 1;

            if ($depth > SitePageService::MAX_DEPTH) {
                throw ValidationException::withMessages(["context.nodes.{$index}" => ['Độ sâu bố cục vượt quá giới hạn cho phép.']]);
            }

            $depths[$index] = $depth;
            $normalized = ['type' => $type, 'parent' => $parent];

            if (array_key_exists('id', $node)) {
                $id = $node['id'];

                if (! is_string($id) || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,149}\z/', $id) !== 1) {
                    throw ValidationException::withMessages(["context.nodes.{$index}.id" => ['Mã khối không hợp lệ.']]);
                }

                $normalized['id'] = $id;
            }

            foreach (self::NODE_TEXT_LIMITS as $field => $limit) {
                // Preserve the entire safe AI-generated RichText body for a
                // subsequent rewrite, without expanding any other block's context.
                if ($field === 'description' && $type === 'RichTextSection') {
                    $limit = AiLayoutService::MAX_RICH_TEXT_BODY;
                }
                if (! array_key_exists($field, $node) || $node[$field] === null) {
                    continue;
                }

                $value = $node[$field];

                if (! is_string($value)) {
                    throw ValidationException::withMessages(["context.nodes.{$index}.{$field}" => ['Giá trị phải là văn bản thuần.']]);
                }

                $value = trim($value);

                if ($value === '') {
                    continue;
                }

                if (mb_strlen($value) > $limit) {
                    throw ValidationException::withMessages(["context.nodes.{$index}.{$field}" => ['Văn bản vượt quá độ dài cho phép.']]);
                }

                $unsafePattern = '/(?:[a-z][a-z0-9+.-]*:\/\/|\bwww\.|\b[a-z0-9-]+\.(?:com|net|org|vn|io|edu|gov)\b|(?:javascript|vbscript|data|file)\s*:|[<>])/iu';

                if (! $this->guard->fieldIsSafe($value) || preg_match($unsafePattern, $value) === 1) {
                    throw ValidationException::withMessages(["context.nodes.{$index}.{$field}" => ['Ngữ cảnh chỉ nhận văn bản thuần ngắn, không chứa mã, liên kết hay dữ liệu nhạy cảm.']]);
                }

                $normalized[$field] = $value;
            }

            $nodes[] = $normalized;
        }

        return ['nodes' => $nodes, 'colors' => $colors];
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
