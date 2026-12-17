<?php

namespace App\Services\Platform;

use App\Models\SupportAccessSession;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

class SupportAccessService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PlatformPermissionService $permissions,
    ) {}

    public function start(
        User $actor,
        Tenant $tenant,
        string $reason,
        ?int $durationMinutes = null,
        bool $readOnly = true,
    ): SupportAccessSession {
        if (! in_array((string) $tenant->status, ['active', 'suspended'], true)) {
            throw ValidationException::withMessages(['tenant_id' => ['Chỉ truy cập hỗ trợ shop đã được gán.']]);
        }

        if (! $readOnly && ! $this->permissions->allows($actor, 'support.write')) {
            throw new AuthorizationException('Tài khoản không có quyền ghi trong phiên hỗ trợ.');
        }

        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => ['Lý do hỗ trợ là bắt buộc.']]);
        }

        $durationMinutes ??= (int) config('platform.support_access.default_minutes', 30);
        $max = (int) config('platform.support_access.max_minutes', 240);

        if ($durationMinutes < 1 || $durationMinutes > $max) {
            throw ValidationException::withMessages(['duration_minutes' => ["Thời hạn phải từ 1 đến {$max} phút."]]);
        }

        $request = app()->bound('request') ? request() : null;

        $session = SupportAccessSession::create([
            'platform_user_id' => $actor->id,
            'tenant_id' => $tenant->id,
            'reason' => $reason,
            'read_only' => $readOnly,
            'expires_at' => now()->addMinutes($durationMinutes),
            'ip' => $request?->ip(),
            'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 500) : null,
        ]);

        $this->audit->record($actor, 'support_access.started', 'tenant', $tenant->id, 'success', $reason, [
            'session_id' => $session->id,
            'read_only' => $readOnly,
            'expires_at' => $session->expires_at->toIso8601String(),
        ]);

        return $session;
    }

    public function end(SupportAccessSession $session, User $actor): SupportAccessSession
    {
        if ($session->ended_at === null && $session->revoked_at === null) {
            $session->forceFill(['ended_at' => now()])->save();
        }

        $this->audit->record($actor, 'support_access.ended', 'tenant', $session->tenant_id, 'success', $session->reason, [
            'session_id' => $session->id,
            'actions_count' => $session->actions_count,
        ]);

        return $session->fresh();
    }

    public function resolveActive(User $actor, int $sessionId, ?string $requestedTenantId = null): ?SupportAccessSession
    {
        $session = SupportAccessSession::query()
            ->whereKey($sessionId)
            ->where('platform_user_id', $actor->id)
            ->first();

        if ($session === null || ! $session->isActive()) {
            return null;
        }

        if ($requestedTenantId !== null && $requestedTenantId !== '' && (string) $session->tenant_id !== $requestedTenantId) {
            return null;
        }

        return $session;
    }

    public function row(SupportAccessSession $session): array
    {
        return [
            'id' => $session->id,
            'platform_user_id' => $session->platform_user_id,
            'tenant_id' => $session->tenant_id,
            'reason' => $session->reason,
            'read_only' => (bool) $session->read_only,
            'expires_at' => $session->expires_at?->toIso8601String(),
            'ended_at' => $session->ended_at?->toIso8601String(),
            'revoked_at' => $session->revoked_at?->toIso8601String(),
            'actions_count' => (int) $session->actions_count,
            'active' => $session->isActive(),
            'created_at' => $session->created_at?->toIso8601String(),
        ];
    }
}
