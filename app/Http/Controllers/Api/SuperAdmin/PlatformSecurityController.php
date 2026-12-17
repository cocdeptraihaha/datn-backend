<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\PlatformLoginAttempt;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use App\Services\Platform\AccountSecurityService;
use App\Services\Platform\AuditLogger;
use App\Services\Platform\PlatformPermissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PlatformSecurityController extends Controller
{
    public function __construct(
        private readonly AccountSecurityService $security,
        private readonly PlatformPermissionService $permissions,
        private readonly AuditLogger $audit,
    ) {}

    public function show(User $user): JsonResponse
    {
        return ApiResponse::item($this->detail($user));
    }

    public function verifyEmail(Request $request, User $user): JsonResponse
    {
        $user = $this->security->verifyEmail($user, $request->user());

        return ApiResponse::entity($this->detail($user), 'User email verified.');
    }

    public function lock(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'reason' => 'required|string|max:500',
        ]);

        $user = $this->security->lock($user, $request->user(), $validated['reason']);

        return ApiResponse::entity($this->detail($user), 'User locked and all sessions revoked.');
    }

    public function unlock(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate(['reason' => 'nullable|string|max:500']);
        $user = $this->security->unlock($user, $request->user(), $validated['reason'] ?? null);

        return ApiResponse::entity($this->detail($user), 'User unlocked. They must sign in again.');
    }

    public function sessions(User $user): JsonResponse
    {
        $sessions = $this->security->sessions($user);

        return ApiResponse::collection($sessions, [
            'user_id' => $user->id,
            'count' => count($sessions),
        ]);
    }

    public function revokeSession(Request $request, User $user, int $tokenId): JsonResponse
    {
        $this->security->revokeSession($user, $tokenId, $request->user());

        return ApiResponse::entity($this->security->sessions($user), 'Session revoked.');
    }

    public function revokeAllSessions(Request $request, User $user): JsonResponse
    {
        $count = $this->security->revokeAllSessions($user, $request->user());

        return ApiResponse::entity(['revoked' => $count, 'sessions' => $this->security->sessions($user)], 'All sessions revoked.');
    }

    public function updateRole(Request $request, User $user): JsonResponse
    {
        $roles = array_keys($this->permissions->roles());
        $validated = $request->validate([
            'platform_role' => ['present', 'nullable', 'string', Rule::in($roles)],
            'reason' => 'nullable|string|max:500',
        ]);

        $actor = $request->user();
        $newRole = $validated['platform_role'];

        if ($actor->id === $user->id) {
            throw ValidationException::withMessages([
                'platform_role' => ['Không thể tự thay đổi vai trò nền tảng của mình.'],
            ]);
        }

        if ($newRole === null) {
            if (! $this->permissions->isSuperAdmin($actor)) {
                return response()->json([
                    'message' => 'Forbidden: Cannot remove platform access.',
                ], 403);
            }
        } elseif (! $this->permissions->canGrantRole($actor, $newRole)) {
            return response()->json([
                'message' => 'Forbidden: Cannot grant a role with permissions you do not hold.',
            ], 403);
        }

        $wasSuper = $this->permissions->isSuperAdmin($user);

        if ($wasSuper && $newRole !== 'super_admin' && ! $this->permissions->hasAnotherSuperAdmin($user->id)) {
            throw ValidationException::withMessages([
                'platform_role' => ['Không thể hạ vai trò super admin cuối cùng.'],
            ]);
        }

        $before = ['platform_role' => $user->platform_role, 'is_super_admin' => (bool) $user->is_super_admin];

        // platform_role = null gỡ sạch quyền nền tảng (cả is_super_admin).
        $user->forceFill([
            'platform_role' => $newRole,
            'is_super_admin' => $newRole === 'super_admin',
        ])->save();

        $this->audit->record($actor, $newRole === null ? 'user.platform_access_removed' : 'user.role_assigned', 'user', $user->id, 'success', $validated['reason'] ?? null, [
            'before' => $before,
            'after' => ['platform_role' => $user->platform_role, 'is_super_admin' => (bool) $user->is_super_admin],
        ]);

        return ApiResponse::entity($this->detail($user->fresh()), 'Platform role updated.');
    }

    public function loginAttempts(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'nullable|string|max:255',
            'outcome' => 'nullable|string|in:success,failed,locked',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $query = PlatformLoginAttempt::query()->orderByDesc('id');

        if (($validated['email'] ?? null) !== null) {
            $query->whereRaw('LOWER(email) = ?', [mb_strtolower($validated['email'])]);
        }
        if (($validated['outcome'] ?? null) !== null) {
            $query->where('outcome', $validated['outcome']);
        }
        if (($validated['from'] ?? null) !== null) {
            $query->where('created_at', '>=', $validated['from']);
        }
        if (($validated['to'] ?? null) !== null) {
            $query->where('created_at', '<=', $validated['to'].' 23:59:59');
        }

        $attempts = $query->paginate((int) ($validated['per_page'] ?? 15), ['*'], 'page', $validated['page'] ?? 1)
            ->withQueryString()
            ->through(fn (PlatformLoginAttempt $attempt) => [
                'id' => $attempt->id,
                'user_id' => $attempt->user_id,
                'email' => $attempt->email,
                'ip' => $attempt->ip,
                'user_agent' => $attempt->user_agent,
                'outcome' => $attempt->outcome,
                'failure_reason' => $attempt->failure_reason,
                'created_at' => $attempt->created_at?->toIso8601String(),
            ]);

        return ApiResponse::paginated($attempts);
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(User $user): array
    {
        $memberships = UserTenant::query()
            ->where('user_id', $user->id)
            ->get()
            ->map(function (UserTenant $membership) {
                $tenant = Tenant::query()->find($membership->tenant_id);

                return [
                    'tenant_id' => $membership->tenant_id,
                    'tenant_name' => $tenant ? ($tenant->store_name ?? $tenant->id) : null,
                    'tenant_status' => $tenant?->status,
                    'role' => $membership->role,
                    'permissions' => $membership->permissions,
                    'created_at' => $membership->created_at?->toIso8601String(),
                ];
            })
            ->values()
            ->all();

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'email_verified_at' => $user->email_verified_at?->toIso8601String(),
            'is_super_admin' => $this->permissions->isSuperAdmin($user),
            'is_platform_user' => $this->permissions->isPlatformUser($user),
            'platform_role' => $user->platform_role,
            'effective_platform_role' => $this->permissions->effectiveRole($user),
            'locked_at' => $user->locked_at?->toIso8601String(),
            'locked_reason' => $user->locked_reason,
            'is_locked' => $user->isLocked(),
            'failed_login_attempts' => (int) $user->failed_login_attempts,
            'last_login_at' => $user->last_login_at?->toIso8601String(),
            'last_login_ip' => $user->last_login_ip,
            'created_at' => $user->created_at?->toIso8601String(),
            'updated_at' => $user->updated_at?->toIso8601String(),
            'memberships' => $memberships,
            'sessions' => $this->security->sessions($user),
        ];
    }
}
