<?php

namespace App\Http\Controllers\Api\Merchant;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\UserTenant;
use App\Services\Ai\AiMerchantService;
use App\Services\Ai\AiReportPeriod;
use App\Services\Ai\AiSettingsService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AiAssistantController extends Controller
{
    public function __construct(
        private readonly AiSettingsService $settings,
        private readonly AiMerchantService $chat,
    ) {}

    public function chat(Request $request): JsonResponse
    {
        $unknownKeys = array_diff(array_keys($request->all()), ['message', 'report_context']);

        if ($unknownKeys !== []) {
            throw ValidationException::withMessages([
                'payload' => ['Chỉ chấp nhận message và report_context.'],
            ]);
        }

        $validated = $request->validate([
            'message' => ['required', 'string', 'max:500'],
            'report_context' => ['sometimes', 'required', 'array:topic,period,as_of'],
            'report_context.topic' => ['required_with:report_context', 'string', Rule::in(['orders', 'revenue'])],
            'report_context.period' => [
                'required_with:report_context',
                'string',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || ! AiReportPeriod::isValidPeriodToken($value)) {
                        $fail('Trường report_context.period không hợp lệ.');
                    }
                },
            ],
            'report_context.as_of' => [
                'required_with:report_context',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_int($value) || $value < 1 || $value > 4102444800) {
                        $fail('Trường report_context.as_of phải là số nguyên Unix seconds hợp lệ.');
                    }
                },
            ],
        ]);

        $membership = $request->attributes->get('tenant_membership');

        if (! $membership instanceof UserTenant) {
            abort(403, 'Forbidden: You do not belong to this store.');
        }

        $stored = $this->settings->get();
        $effective = $this->settings->effective($stored, $membership->effectivePermissions());

        if (! $effective['merchant']) {
            abort(403, 'Trợ lý cửa hàng đang tắt.');
        }

        $capabilities = $this->settings->capabilities($effective);

        if ($capabilities === []) {
            abort(403, 'Chưa có chức năng trợ lý nào được bật cho tài khoản này.');
        }

        return ApiResponse::item($this->chat->chat(
            $validated['message'],
            $effective,
            $capabilities,
            $validated['report_context'] ?? null,
        ));
    }
}
