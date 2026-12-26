<?php

namespace App\Http\Controllers\Api\Merchant;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\UserTenant;
use App\Services\Ai\AiDescriptionService;
use App\Services\Ai\AiSettingsService;
use App\Services\Platform\TenantEntitlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AiDescriptionController extends Controller
{
    public function __construct(
        private readonly AiSettingsService $settings,
        private readonly TenantEntitlementService $entitlements,
        private readonly AiDescriptionService $description,
    ) {}

    public function store(Request $request): JsonResponse
    {
        if (array_diff(array_keys($request->all()), [
            'mode', 'name', 'brand', 'category', 'specs', 'variants', 'description',
            'style', 'length', 'instructions',
        ]) !== []) {
            throw ValidationException::withMessages([
                'description' => ['Chỉ chấp nhận các trường mô tả sản phẩm được hỗ trợ.'],
            ]);
        }

        $validated = $request->validate([
            'mode' => ['required', 'string', Rule::in(['create', 'update'])],
            'name' => ['required', 'string', 'max:255'],
            'brand' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'category' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'specs' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'variants' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'style' => ['required', 'string', Rule::in(['professional', 'friendly', 'concise'])],
            'length' => ['required', 'string', Rule::in(['short', 'medium', 'long'])],
            'instructions' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        $membership = $request->attributes->get('tenant_membership');

        if (! $membership instanceof UserTenant) {
            abort(403, 'Forbidden: You do not belong to this store.');
        }

        $this->entitlements->requireFeature('ai_admin');
        $stored = $this->settings->get();
        $effective = $this->settings->effective($stored, $membership->effectivePermissions(), $this->entitlements->currentFeatures());
        $permission = $validated['mode'] === 'create' ? 'products.create' : 'products.update';

        if (! $effective['merchant'] || ! $effective['descriptions'] || ! $this->can($membership, $permission)) {
            abort(403, 'Chức năng này chưa được bật hoặc bạn không có quyền sử dụng.');
        }

        return ApiResponse::item([
            'description' => $this->description->generate($validated),
        ]);
    }

    private function can(UserTenant $membership, string $permission): bool
    {
        $permissions = $membership->effectivePermissions();

        return in_array('*', $permissions, true) || in_array($permission, $permissions, true);
    }
}
