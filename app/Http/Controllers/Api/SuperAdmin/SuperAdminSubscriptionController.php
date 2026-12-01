<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Subscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SuperAdminSubscriptionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'filter' => ['sometimes', 'nullable', 'string', 'in:active,expiring,expired'],
            'plan_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $filter = $validated['filter'] ?? null;
        $planId = $validated['plan_id'] ?? null;
        $perPage = (int) ($validated['per_page'] ?? 15);

        $now = now();
        $nowString = $now->toDateTimeString();
        $expiringUntil = $now->copy()->addDays(7)->toDateTimeString();

        $expirySql = 'CASE WHEN status = ? THEN COALESCE(trial_ends_at, ends_at) ELSE ends_at END';

        $query = Subscription::query()
            ->select(['id', 'tenant_id', 'plan_id', 'status', 'starts_at', 'ends_at', 'trial_ends_at'])
            ->where(function ($scope) {
                $scope->whereNull('tenant_id')
                    ->orWhereHas('tenant', fn ($tenant) => $tenant->assigned());
            })
            ->with(['tenant:id,data', 'plan:id,name']);

        if ($planId !== null) {
            $query->where('plan_id', $planId);
        }

        if ($filter === 'active') {
            $query->where('status', 'active')->whereRaw(
                "(($expirySql) IS NULL OR ($expirySql) > ?)",
                ['trialing', 'trialing', $nowString]
            );
        } elseif ($filter === 'expiring') {
            $query->whereIn('status', ['active', 'trialing'])->whereRaw(
                "(($expirySql) > ? AND ($expirySql) <= ?)",
                ['trialing', $nowString, 'trialing', $expiringUntil]
            );
        } elseif ($filter === 'expired') {
            $query->where(function ($expired) use ($expirySql, $nowString) {
                $expired->where('status', 'expired')
                    ->orWhere(function ($inner) use ($expirySql, $nowString) {
                        $inner->whereIn('status', ['active', 'trialing'])
                            ->whereRaw(
                                "(($expirySql) IS NOT NULL AND ($expirySql) <= ?)",
                                ['trialing', 'trialing', $nowString]
                            );
                    });
            });
        }

        if ($filter === 'expiring') {
            $query->orderByRaw("($expirySql) ASC", ['trialing'])->orderBy('id');
        } else {
            $query->orderByDesc('id');
        }

        $subscriptions = $query->paginate($perPage, ['*'], 'page', $validated['page'] ?? 1)
            ->withQueryString()
            ->through(function (Subscription $subscription) use ($now) {
                $expiresAt = $subscription->status === 'trialing'
                    ? ($subscription->trial_ends_at ?? $subscription->ends_at)
                    : $subscription->ends_at;

                $isExpiredOnDate = $expiresAt !== null && $expiresAt->lessThanOrEqualTo($now);
                $displayStatus = $subscription->status === 'expired'
                    || (in_array($subscription->status, ['active', 'trialing'], true) && $isExpiredOnDate)
                    ? 'expired'
                    : $subscription->status;

                $storeName = trim((string) ($subscription->tenant?->store_name ?? ''));

                return [
                    'id' => $subscription->id,
                    'status' => $displayStatus,
                    'starts_at' => $subscription->starts_at?->toIso8601String(),
                    'expires_at' => $expiresAt?->toIso8601String(),
                    'tenant' => $subscription->tenant === null ? null : [
                        'id' => $subscription->tenant->id,
                        'name' => $storeName !== '' ? $storeName : (string) $subscription->tenant->id,
                    ],
                    'plan' => $subscription->plan === null ? null : [
                        'id' => $subscription->plan->id,
                        'name' => $subscription->plan->name,
                    ],
                ];
            });

        return ApiResponse::paginated($subscriptions);
    }
}
