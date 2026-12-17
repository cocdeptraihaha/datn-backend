<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\FeatureFlag;
use App\Services\Platform\FeatureFlagService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FeatureFlagController extends Controller
{
    public function __construct(private readonly FeatureFlagService $flags) {}

    public function index(): JsonResponse
    {
        return ApiResponse::collection(FeatureFlag::query()->orderBy('key')->get()->map(fn (FeatureFlag $flag) => $this->row($flag))->all());
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'key' => ['required', 'string', 'max:100', 'alpha_dash', Rule::unique('feature_flags', 'key')],
            'name' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:1000',
            'default_enabled' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
        ]);

        $flag = $this->flags->createFlag($validated, $request->user());

        return ApiResponse::entity($this->row($flag), 'Feature flag created.', [], 201);
    }

    public function show(FeatureFlag $featureFlag): JsonResponse
    {
        return ApiResponse::item($this->row($featureFlag));
    }

    public function update(Request $request, FeatureFlag $featureFlag): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'description' => 'nullable|string|max:1000',
            'default_enabled' => 'sometimes|boolean',
            'is_active' => 'sometimes|boolean',
        ]);

        $flag = $this->flags->updateFlag($featureFlag, $validated, $request->user());

        return ApiResponse::entity($this->row($flag), 'Feature flag updated.');
    }

    public function destroy(Request $request, FeatureFlag $featureFlag): JsonResponse
    {
        $this->flags->deleteFlag($featureFlag, $request->user());

        return response()->json(['message' => 'Feature flag deleted.']);
    }

    private function row(FeatureFlag $flag): array
    {
        return [
            'id' => $flag->id,
            'key' => $flag->key,
            'name' => $flag->name,
            'description' => $flag->description,
            'default_enabled' => (bool) $flag->default_enabled,
            'is_active' => (bool) $flag->is_active,
            'created_at' => $flag->created_at?->toIso8601String(),
            'updated_at' => $flag->updated_at?->toIso8601String(),
        ];
    }
}
