<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\PuckComponent;
use App\Services\Platform\TemplateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ComponentController extends Controller
{
    public function __construct(private readonly TemplateService $templates) {}

    public function index(): JsonResponse
    {
        return ApiResponse::collection($this->templates->listComponents());
    }

    public function update(Request $request, PuckComponent $component): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'category' => 'nullable|string|max:120',
            'description' => 'nullable|string|max:1000',
            'is_enabled' => 'sometimes|boolean',
            'is_premium' => 'sometimes|boolean',
            'required_plan_id' => 'nullable|integer|exists:plans,id',
        ]);

        $component = $this->templates->updateComponent($component, $validated, $request->user());

        return ApiResponse::entity($this->templates->componentRow($component), 'Component updated.');
    }
}
