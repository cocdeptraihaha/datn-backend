<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Exceptions\SitePageVersionConflict;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\CreateSitePageRequest;
use App\Http\Requests\Tenant\PublishSitePageRequest;
use App\Http\Requests\Tenant\RestoreSitePageVersionRequest;
use App\Http\Requests\Tenant\SaveSitePageDraftRequest;
use App\Http\Responses\ApiResponse;
use App\Models\SitePage;
use App\Models\SitePageVersion;
use App\Services\Tenant\SitePageDiff;
use App\Services\Tenant\SitePageService;
use Illuminate\Http\JsonResponse;

class SitePageAdminController extends Controller
{
    public function index(SitePageService $service): JsonResponse
    {
        return ApiResponse::collection(
            $service->listPages()->map(fn (SitePage $page) => $this->metadata($page))->values()->all(),
        );
    }

    public function show(string $slug, SitePageService $service): JsonResponse
    {
        $page = $service->find($slug);

        return ApiResponse::item($this->detail($page, $service));
    }

    public function store(CreateSitePageRequest $request, SitePageService $service): JsonResponse
    {
        $page = $service->createPage(
            $request->validated('slug'),
            $request->validated('title'),
            $request->validated('page_type'),
        );

        return ApiResponse::item($this->detail($page, $service), 201);
    }

    public function versions(string $slug, SitePageService $service): JsonResponse
    {
        $page = $service->find($slug);

        $versions = $service->versions($page)
            ->map(fn (SitePageVersion $version): array => [
                'version' => $version->version,
                'published_at' => $version->published_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return ApiResponse::collection($versions);
    }

    public function restoreVersion(
        RestoreSitePageVersionRequest $request,
        string $slug,
        int $version,
        SitePageService $service,
    ): JsonResponse {
        $page = $service->find($slug);

        try {
            $page = $service->restoreVersion(
                $page,
                $version,
                $request->validated('expected_version'),
            );
        } catch (SitePageVersionConflict $exception) {
            return $this->conflict($exception);
        }

        return ApiResponse::item($this->detail($page, $service));
    }

    public function updateDraft(
        SaveSitePageDraftRequest $request,
        string $slug,
        SitePageService $service,
    ): JsonResponse {
        $page = $service->find($slug);

        try {
            $page = $service->saveDraft(
                $page,
                $request->validated('data'),
                $request->validated('expected_version'),
                $request->validated('title'),
            );
        } catch (SitePageVersionConflict $exception) {
            return $this->conflict($exception);
        }

        return ApiResponse::item($this->detail($page, $service));
    }

    public function publish(
        PublishSitePageRequest $request,
        string $slug,
        SitePageService $service,
    ): JsonResponse {
        $page = $service->find($slug);

        try {
            $page = $service->publish($page, $request->validated('expected_version'));
        } catch (SitePageVersionConflict $exception) {
            return $this->conflict($exception);
        }

        return ApiResponse::item($this->metadata($page));
    }

    private function metadata(SitePage $page): array
    {
        return [
            'slug' => $page->slug,
            'title' => $page->title,
            'page_type' => $page->page_type,
            'draft_version' => $page->draft_version,
            'published_version' => $page->published_version,
            'published_at' => $page->published_at?->toIso8601String(),
            'updated_at' => $page->updated_at?->toIso8601String(),
            'has_unpublished_changes' => $this->hasUnpublishedChanges($page),
        ];
    }

    private function detail(SitePage $page, SitePageService $service): array
    {
        return $this->metadata($page) + [
            'draft_data' => $service->hydrateMedia($page->draft_data ?? []),
            'published_at' => $page->published_at?->toIso8601String(),
            'unpublished_changes' => $this->unpublishedChanges($page),
        ];
    }

    private function hasUnpublishedChanges(SitePage $page): bool
    {
        return SitePageDiff::hasChanges(
            $page->draft_data,
            $page->published_data,
            $page->title,
            $page->published_title,
        );
    }

    /**
     * @return array<int, array{kind: string, block_id: string|null, block_type: string|null, path: array<int, string>, fields: array<int, string>}>
     */
    private function unpublishedChanges(SitePage $page): array
    {
        return SitePageDiff::changes(
            $page->draft_data,
            $page->published_data,
            $page->title,
            $page->published_title,
        );
    }

    private function conflict(SitePageVersionConflict $exception): JsonResponse
    {
        // Dạng D — payload xung đột phiên bản, giữ PHẲNG (frontend đọc thẳng
        // `current_version` ở root để so sánh và tải lại).
        return response()->json([
            'message' => 'Bản nháp đã thay đổi ở phiên khác. Hãy tải lại trước khi lưu.',
            'current_version' => $exception->currentVersion,
        ], 409);
    }
}
