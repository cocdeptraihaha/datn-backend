<?php

namespace App\Services\Platform;

use App\Models\AuditLog;
use App\Models\User;

class AuditLogger
{
    private const REDACTED = '********';

    private const SENSITIVE_KEY_PATTERN = '/password|token|secret|api[_-]?key|authorization|account[_-]?number|remember_token|client[_-]?secret|webhook[_-]?secret/i';

    /**
     * @param  array<string, mixed>  $changes
     * @param  array<string, mixed>  $metadata
     */
    public function record(
        ?User $actor,
        string $action,
        ?string $targetType = null,
        string|int|null $targetId = null,
        string $status = 'success',
        ?string $reason = null,
        array $changes = [],
        array $metadata = [],
    ): AuditLog {
        $request = app()->bound('request') ? request() : null;

        return AuditLog::create([
            'actor_id' => $actor?->id,
            'actor_email' => $actor?->email,
            'actor_role' => $actor ? app(PlatformPermissionService::class)->effectiveRole($actor) : null,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId === null ? null : (string) $targetId,
            'reason' => $reason,
            'status' => $status,
            'ip' => $request?->ip(),
            'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 500) : null,
            'changes' => $this->redact($changes),
            'metadata' => $this->redact($metadata),
        ]);
    }

    public function denied(?User $actor, string $action, ?string $reason = null, array $metadata = []): AuditLog
    {
        return $this->record($actor, $action, null, null, 'denied', $reason, [], $metadata);
    }

    /**
     * @return array<string, mixed>
     */
    public function redact(array $payload): array
    {
        $clean = [];

        foreach ($payload as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_KEY_PATTERN, $key)) {
                $clean[$key] = self::REDACTED;

                continue;
            }

            if (is_array($value)) {
                $clean[$key] = $this->redact($value);

                continue;
            }

            if (is_string($value) && str_starts_with($value, 'Bearer ')) {
                $clean[$key] = self::REDACTED;

                continue;
            }

            $clean[$key] = $value;
        }

        return $clean;
    }

    public function mask(string $value): string
    {
        return self::REDACTED;
    }

    public function redacted(): string
    {
        return self::REDACTED;
    }
}
