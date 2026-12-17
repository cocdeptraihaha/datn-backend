<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Services\Platform\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CouponController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(): JsonResponse
    {
        return ApiResponse::collection(
            Coupon::query()->orderByDesc('id')->get()
                ->map(fn (Coupon $coupon) => $this->row($coupon))
                ->all(),
        );
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validatePayload($request);
        $validated['code'] = Str::upper(trim($validated['code']));

        if (Coupon::query()->where('code', $validated['code'])->exists()) {
            return response()->json([
                'message' => 'Mã giảm giá đã tồn tại.',
                'errors' => ['code' => ['Mã giảm giá đã tồn tại.']],
            ], 422);
        }

        $coupon = Coupon::create($validated + ['created_by' => $request->user()->id]);

        $this->audit->record($request->user(), 'coupon.created', 'coupon', $coupon->id, 'success', null, $this->row($coupon));

        return ApiResponse::entity($this->row($coupon), 'Coupon created.', [], 201);
    }

    public function show(Coupon $coupon): JsonResponse
    {
        return ApiResponse::item($this->row($coupon) + [
            'redemptions' => CouponRedemption::query()->where('coupon_id', $coupon->id)->orderByDesc('id')->get()
                ->map(fn (CouponRedemption $redemption) => [
                    'id' => $redemption->id,
                    'tenant_id' => $redemption->tenant_id,
                    'platform_invoice_id' => $redemption->platform_invoice_id,
                    'amount' => (string) $redemption->amount,
                    'created_at' => $redemption->created_at?->toIso8601String(),
                ])->all(),
        ]);
    }

    public function update(Request $request, Coupon $coupon): JsonResponse
    {
        $validated = $this->validatePayload($request, $coupon);

        if (isset($validated['code'])) {
            $validated['code'] = Str::upper(trim($validated['code']));
        }

        $before = $coupon->only(['code', 'discount_type', 'value', 'plan_id', 'billing_interval', 'max_redemptions', 'max_redemptions_per_tenant', 'starts_at', 'expires_at', 'is_active']);
        $coupon->fill($validated)->save();

        $this->audit->record($request->user(), 'coupon.updated', 'coupon', $coupon->id, 'success', null, [
            'before' => $before,
            'after' => $coupon->only(['code', 'discount_type', 'value', 'plan_id', 'billing_interval', 'max_redemptions', 'max_redemptions_per_tenant', 'starts_at', 'expires_at', 'is_active']),
        ]);

        return ApiResponse::entity($this->row($coupon->fresh()), 'Coupon updated.');
    }

    public function destroy(Request $request, Coupon $coupon): JsonResponse
    {
        if (CouponRedemption::query()->where('coupon_id', $coupon->id)->exists()) {
            return response()->json([
                'message' => 'Mã giảm giá đã được sử dụng, hãy tắt thay vì xóa.',
            ], 422);
        }

        $coupon->delete();
        $this->audit->record($request->user(), 'coupon.deleted', 'coupon', $coupon->id, 'success', null, ['code' => $coupon->code]);

        return response()->json(['message' => 'Coupon deleted.']);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePayload(Request $request, ?Coupon $coupon = null): array
    {
        $isUpdate = $coupon !== null;

        $rules = [
            'code' => [
                $isUpdate ? 'sometimes' : 'required',
                'string',
                'max:80',
                Rule::unique('coupons', 'code')->ignore($coupon?->id),
            ],
            'discount_type' => [$isUpdate ? 'sometimes' : 'required', 'string', Rule::in(['percent', 'fixed'])],
            'value' => [$isUpdate ? 'sometimes' : 'required', 'numeric', 'min:0'],
            'max_redemptions' => 'nullable|integer|min:1',
            'max_redemptions_per_tenant' => 'nullable|integer|min:1',
            'plan_id' => 'nullable|integer|exists:plans,id',
            'billing_interval' => 'nullable|string|in:month,year',
            'starts_at' => 'nullable|date',
            'expires_at' => 'nullable|date|after:starts_at',
            'is_active' => 'nullable|boolean',
        ];

        $validated = $request->validate($rules);

        $type = $validated['discount_type'] ?? $coupon?->discount_type;
        $value = isset($validated['value']) ? (float) $validated['value'] : (float) $coupon?->value;

        if ($type === 'percent' && $value > 100) {
            throw self::validationError('value', 'Phần trăm giảm không được vượt 100.');
        }

        return $validated;
    }

    private function validationError(string $key, string $message): ValidationException
    {
        return ValidationException::withMessages([$key => [$message]]);
    }

    private function row(Coupon $coupon): array
    {
        return [
            'id' => $coupon->id,
            'code' => $coupon->code,
            'discount_type' => $coupon->discount_type,
            'value' => (string) $coupon->value,
            'max_redemptions' => $coupon->max_redemptions,
            'max_redemptions_per_tenant' => $coupon->max_redemptions_per_tenant,
            'plan_id' => $coupon->plan_id,
            'billing_interval' => $coupon->billing_interval,
            'redeemed_count' => (int) $coupon->redeemed_count,
            'starts_at' => $coupon->starts_at?->toIso8601String(),
            'expires_at' => $coupon->expires_at?->toIso8601String(),
            'is_active' => (bool) $coupon->is_active,
            'created_at' => $coupon->created_at?->toIso8601String(),
            'updated_at' => $coupon->updated_at?->toIso8601String(),
        ];
    }
}
