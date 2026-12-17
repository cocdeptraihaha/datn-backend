<?php

namespace App\Services\Platform;

use App\Models\PersonalAccessToken;
use App\Models\PlatformLoginAttempt;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AccountSecurityService
{
    public function __construct(private readonly PlatformPermissionService $permissions) {}

    public function recordAttempt(
        string $email,
        string $outcome,
        ?User $user = null,
        ?string $failureReason = null,
        ?string $ip = null,
        ?string $userAgent = null,
    ): PlatformLoginAttempt {
        return PlatformLoginAttempt::create([
            'user_id' => $user?->id,
            'email' => mb_strtolower($email),
            'ip' => $ip,
            'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 500),
            'outcome' => $outcome,
            'failure_reason' => $failureReason,
            'created_at' => now(),
        ]);
    }

    public function recordLoginSuccess(User $user, ?string $ip, ?string $userAgent): void
    {
        $user->forceFill([
            'last_login_at' => now(),
            'last_login_ip' => $ip,
            'failed_login_attempts' => 0,
        ])->save();

        $this->recordAttempt($user->email, 'success', $user, null, $ip, $userAgent);
    }

    public function recordLoginFailure(?User $user, string $email, string $reason, ?string $ip, ?string $userAgent): void
    {
        if ($user !== null) {
            $user->forceFill(['failed_login_attempts' => (int) $user->failed_login_attempts + 1])->save();
        }

        $this->recordAttempt($email, 'failed', $user, $reason, $ip, $userAgent);
    }

    public function lock(User $target, User $actor, string $reason): User
    {
        if ($target->id === $actor->id) {
            throw ValidationException::withMessages([
                'user' => ['Không thể tự khóa tài khoản đang dùng.'],
            ]);
        }

        if ($this->permissions->isSuperAdmin($target) && ! $this->permissions->isSuperAdmin($actor)) {
            throw ValidationException::withMessages([
                'user' => ['Chỉ super admin mới được khóa tài khoản super admin.'],
            ]);
        }

        if ($this->permissions->isSuperAdmin($target) && ! $this->permissions->hasAnotherSuperAdmin($target->id)) {
            throw ValidationException::withMessages([
                'user' => ['Không thể khóa quản trị viên super admin cuối cùng.'],
            ]);
        }

        DB::connection($this->centralConnection())->transaction(function () use ($target, $actor, $reason) {
            $before = ['locked_at' => $target->locked_at?->toIso8601String(), 'locked_reason' => $target->locked_reason];

            $target->forceFill([
                'locked_at' => now(),
                'locked_reason' => $reason,
            ])->save();

            // Mọi phiên hiện hữu mất hiệu lực ngay lập tức.
            $target->tokens()->delete();

            app(AuditLogger::class)->record(
                $actor,
                'user.locked',
                'user',
                $target->id,
                'success',
                $reason,
                ['before' => $before, 'after' => ['locked_at' => $target->locked_at?->toIso8601String(), 'locked_reason' => $reason]],
            );
        });

        return $target->fresh();
    }

    public function unlock(User $target, User $actor, ?string $reason = null): User
    {
        $before = ['locked_at' => $target->locked_at?->toIso8601String(), 'locked_reason' => $target->locked_reason];

        $target->forceFill([
            'locked_at' => null,
            'locked_reason' => null,
            'failed_login_attempts' => 0,
        ])->save();

        app(AuditLogger::class)->record(
            $actor,
            'user.unlocked',
            'user',
            $target->id,
            'success',
            $reason,
            ['before' => $before, 'after' => ['locked_at' => null, 'locked_reason' => null]],
        );

        return $target->fresh();
    }

    public function verifyEmail(User $target, User $actor): User
    {
        $before = $target->email_verified_at?->toIso8601String();
        $target->forceFill(['email_verified_at' => now()])->save();

        app(AuditLogger::class)->record(
            $actor,
            'user.email_verified',
            'user',
            $target->id,
            'success',
            null,
            ['before' => ['email_verified_at' => $before], 'after' => ['email_verified_at' => $target->email_verified_at?->toIso8601String()]],
        );

        return $target->fresh();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function sessions(User $target): array
    {
        return PersonalAccessToken::query()
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $target->id)
            ->orderByDesc('id')
            ->get()
            ->map(fn (PersonalAccessToken $token) => [
                'id' => $token->id,
                'name' => $token->name,
                'abilities' => $token->abilities,
                'last_used_at' => $token->last_used_at?->toIso8601String(),
                'created_at' => $token->created_at?->toIso8601String(),
            ])
            ->all();
    }

    public function revokeSession(User $target, int $tokenId, User $actor): void
    {
        $token = PersonalAccessToken::query()
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $target->id)
            ->whereKey($tokenId)
            ->firstOrFail();

        $token->delete();

        app(AuditLogger::class)->record(
            $actor,
            'user.session_revoked',
            'user',
            $target->id,
            'success',
            null,
            ['session' => ['id' => $tokenId, 'name' => $token->name]],
        );
    }

    public function revokeAllSessions(User $target, User $actor): int
    {
        $count = $target->tokens()->delete();

        app(AuditLogger::class)->record(
            $actor,
            'user.sessions_revoked',
            'user',
            $target->id,
            'success',
            null,
            ['sessions_revoked' => $count],
        );

        return $count;
    }

    private function centralConnection(): string
    {
        return (string) config('tenancy.database.central_connection', config('database.default'));
    }
}
