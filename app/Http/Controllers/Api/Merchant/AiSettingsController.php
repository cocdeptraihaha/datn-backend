<?php

namespace App\Http\Controllers\Api\Merchant;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\UserTenant;
use App\Services\Ai\AiCapabilityMap;
use App\Services\Ai\AiSettingsService;
use App\Services\Ai\GeminiClient;
use App\Services\Platform\TenantEntitlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AiSettingsController extends Controller
{
    public function __construct(
        private readonly AiSettingsService $settings,
        private readonly TenantEntitlementService $entitlements,
        private readonly GeminiClient $client,
    ) {}

    public function show(Request $request): JsonResponse
    {
        return ApiResponse::item($this->payload($request, $this->settings->get()));
    }

    public function update(Request $request): JsonResponse
    {
        $input = $request->all();

        if (! is_array($input) || array_diff(array_keys($input), AiCapabilityMap::SETTING_KEYS) !== []) {
            throw ValidationException::withMessages([
                'settings' => ['Chỉ chấp nhận đúng các khóa cài đặt AI.'],
            ]);
        }

        $rules = [];

        foreach (AiCapabilityMap::SETTING_KEYS as $key) {
            $rules[$key] = ['required', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! is_bool($value)) {
                    $fail('Giá trị cài đặt phải là boolean.');
                }
            }];
        }

        $validated = $request->validate($rules);

        return ApiResponse::item($this->payload($request, $this->settings->save($validated)));
    }

    /**
     * @param  array<string, bool>  $stored
     * @return array<string, mixed>
     */
    private function payload(Request $request, array $stored): array
    {
        $membership = $request->attributes->get('tenant_membership');

        if (! $membership instanceof UserTenant) {
            abort(403, 'Forbidden: You do not belong to this store.');
        }

        $isOwner = (string) $membership->role === 'owner';
        $permissions = $membership->effectivePermissions();
        $planFeatures = $this->entitlements->currentFeatures();
        $effective = $this->settings->effective($stored, $permissions, $planFeatures);

        return [
            'owner' => $isOwner,
            'configured' => $this->client->configured(),
            'settings' => $isOwner ? $stored : $effective,
            'capabilities' => $this->settings->capabilities($effective),
            'plan_features' => $planFeatures,
        ];
    }
}
