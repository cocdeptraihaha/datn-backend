<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\PuckTemplate;
use App\Models\PuckTemplateVersion;
use App\Services\Platform\TemplateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TemplateController extends Controller
{
    public function __construct(private readonly TemplateService $templates) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'industry' => 'nullable|string|max:120',
            'status' => 'nullable|string|in:draft,published,hidden',
        ]);

        return ApiResponse::collection(
            $this->templates->listTemplates($validated['industry'] ?? null, $validated['status'] ?? null),
        );
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'slug' => 'nullable|string|max:120|alpha_dash|unique:puck_templates,slug',
            'industry' => 'nullable|string|max:120',
            'description' => 'nullable|string|max:2000',
            'data' => 'required|array',
            'required_plan_id' => 'nullable|integer|exists:plans,id',
        ]);

        $template = $this->templates->createTemplate($validated, $request->user());

        return ApiResponse::entity($this->templates->templateRow($template), 'Template created.', [], 201);
    }

    public function show(PuckTemplate $template): JsonResponse
    {
        $row = $this->templates->templateRow($template) + [
            'versions' => PuckTemplateVersion::query()
                ->where('template_id', $template->id)
                ->orderByDesc('version')
                ->get()
                ->map(fn (PuckTemplateVersion $version) => [
                    'version' => $version->version,
                    'note' => $version->note,
                    'created_by' => $version->created_by,
                    'created_at' => $version->created_at?->toIso8601String(),
                ])
                ->all(),
        ];

        return ApiResponse::item($row);
    }

    public function update(Request $request, PuckTemplate $template): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'industry' => 'nullable|string|max:120',
            'description' => 'nullable|string|max:2000',
            'data' => 'sometimes|array',
            'note' => 'nullable|string|max:500',
            'required_plan_id' => 'nullable|integer|exists:plans,id',
        ]);

        $template = $this->templates->updateTemplate($template, $validated, $request->user());

        return ApiResponse::entity($this->templates->templateRow($template), 'Template updated.');
    }

    public function destroy(Request $request, PuckTemplate $template): JsonResponse
    {
        $this->templates->deleteTemplate($template, $request->user());

        return response()->json(['message' => 'Template deleted.']);
    }

    public function publish(Request $request, PuckTemplate $template): JsonResponse
    {
        $template = $this->templates->publish($template, $request->user());

        return ApiResponse::entity($this->templates->templateRow($template), 'Template published.');
    }

    public function hide(Request $request, PuckTemplate $template): JsonResponse
    {
        $template = $this->templates->hide($template, $request->user());

        return ApiResponse::entity($this->templates->templateRow($template), 'Template hidden. Existing shop pages are kept.');
    }

    public function setDefault(Request $request, PuckTemplate $template): JsonResponse
    {
        $template = $this->templates->setDefault($template, $request->user());

        return ApiResponse::entity($this->templates->templateRow($template), 'Default template updated.');
    }

    public function restoreVersion(Request $request, PuckTemplate $template, int $version): JsonResponse
    {
        $template = $this->templates->restoreVersion($template, $version, $request->user());

        return ApiResponse::entity($this->templates->templateRow($template), 'Template version restored.');
    }
}
