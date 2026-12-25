<?php

namespace App\Services\Platform;

use App\Models\OwnershipTransfer;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OwnershipTransferService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @return array<string, mixed>
     */
    public function preview(Tenant $tenant, ?int $targetUserId): array
    {
        // Serialize the preview's owner and revision with transfer execution.
        // Otherwise a concurrent transfer could produce a mixed snapshot.
        return DB::connection($this->centralConnection())->transaction(function () use ($tenant, $targetUserId) {
            $lockedTenant = Tenant::assigned()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();

            return $this->previewLocked($lockedTenant, $targetUserId);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function previewLocked(Tenant $tenant, ?int $targetUserId): array
    {
        $owners = UserTenant::query()
            ->with('user:id,name,email')
            ->where('tenant_id', $tenant->id)
            ->where('role', 'owner')
            ->get();

        if ($owners->count() !== 1) {
            throw ValidationException::withMessages(['tenant' => ['Shop phải có đúng một chủ sở hữu trước khi chuyển.']]);
        }

        $current = $owners->first();
        $target = $targetUserId ? User::query()->find($targetUserId) : null;

        if ($target === null) {
            throw ValidationException::withMessages(['target_user_id' => ['Cần chọn tài khoản chủ mới.']]);
        }

        if ($target->id === $current->user_id) {
            throw ValidationException::withMessages(['target_user_id' => ['Tài khoản mới trùng chủ hiện tại.']]);
        }

        if ($target->isLocked()) {
            throw ValidationException::withMessages(['target_user_id' => ['Tài khoản chủ mới đang bị khóa.']]);
        }

        $targetMembership = UserTenant::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $target->id)
            ->first();

        $subscriptionIds = Subscription::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $current->user_id)
            ->pluck('id')
            ->all();

        $oldOwnerOtherShops = UserTenant::query()
            ->where('user_id', $current->user_id)
            ->where('tenant_id', '!=', $tenant->id)
            ->where('role', 'owner')
            ->pluck('tenant_id')
            ->all();

        return [
            'tenant' => ['id' => $tenant->id, 'name' => $tenant->store_name ?? $tenant->id],
            'current_owner' => $current->user ? [
                'id' => $current->user->id,
                'name' => $current->user->name,
                'email' => $current->user->email,
                'role_after' => 'admin',
            ] : null,
            'new_owner' => [
                'id' => $target->id,
                'name' => $target->name,
                'email' => $target->email,
                'role_before' => $targetMembership?->role,
                'role_after' => 'owner',
            ],
            'impact' => [
                'memberships' => [
                    ['user_id' => $current->user_id, 'change' => 'owner -> admin'],
                    ['user_id' => $target->id, 'change' => ($targetMembership?->role ?? 'none').' -> owner'],
                ],
                'subscriptions_moved' => $subscriptionIds,
                'existing_sessions' => 'Quyền của phiên cũ được kiểm lại theo membership mới ở request kế tiếp.',
                'other_shops_unchanged' => $oldOwnerOtherShops,
            ],
            'confirmation' => [
                'target_email' => $target->email,
                'ownership_revision' => $this->ownershipRevision($tenant),
                'requires' => ['target_user_id', 'target_email', 'expected_owner_id', 'expected_ownership_revision', 'confirm=true', 'reason'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(Tenant $tenant, int $targetUserId, string $targetEmail, bool $confirm, string $reason, int $expectedOwnerId, string $expectedOwnershipRevision, User $actor): array
    {
        if (! $confirm) {
            throw ValidationException::withMessages(['confirm' => ['Cần xác nhận chuyển chủ sở hữu.']]);
        }

        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => ['Lý do chuyển chủ là bắt buộc.']]);
        }

        $target = User::query()->find($targetUserId);

        if ($target === null) {
            throw ValidationException::withMessages(['target_user_id' => ['Tài khoản chủ mới không tồn tại.']]);
        }

        if (mb_strtolower($target->email) !== mb_strtolower(trim($targetEmail))) {
            throw ValidationException::withMessages(['target_email' => ['Email xác nhận không khớp tài khoản chủ mới.']]);
        }

        $preview = $this->preview($tenant, $target->id);
        $currentOwnerId = (int) $preview['current_owner']['id'];

        $transfer = DB::connection($this->centralConnection())->transaction(function () use ($tenant, $target, $actor, $reason, $currentOwnerId, $expectedOwnerId, $expectedOwnershipRevision, $preview) {
            $lockedTenant = Tenant::assigned()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();

            $owners = UserTenant::query()
                ->where('tenant_id', $lockedTenant->id)
                ->where('role', 'owner')
                ->lockForUpdate()
                ->get();

            if ($owners->count() !== 1 || (int) $owners->first()->user_id !== $currentOwnerId) {
                throw ValidationException::withMessages(['tenant' => ['Chủ sở hữu đã thay đổi trong lúc chuyển; tải lại trước khi xác nhận.']]);
            }

            if ((int) $owners->first()->user_id !== $expectedOwnerId) {
                throw ValidationException::withMessages(['expected_owner_id' => ['Chủ sở hữu đã thay đổi kể từ lần xem trước; hãy tải lại xem trước rồi xác nhận lại.']]);
            }

            // Owner ID alone cannot detect A -> B -> A. The last append-only
            // transfer ID is a monotonic revision for this tenant. Check it while
            // holding the tenant lock, before touching roles, subscriptions or audit.
            $currentRevision = $this->ownershipRevision($lockedTenant);
            if ($currentRevision !== $expectedOwnershipRevision
                || $currentRevision !== $preview['confirmation']['ownership_revision']) {
                throw ValidationException::withMessages(['expected_ownership_revision' => ['Lịch sử chuyển chủ sở hữu đã thay đổi kể từ lần xem trước; hãy tải lại xem trước rồi xác nhận lại.']]);
            }

            $oldMembership = UserTenant::query()
                ->where('tenant_id', $lockedTenant->id)
                ->where('user_id', $currentOwnerId)
                ->lockForUpdate()
                ->firstOrFail();

            $oldMembership->forceFill(['role' => 'admin'])->save();

            $newMembership = UserTenant::query()->firstOrNew([
                'tenant_id' => $lockedTenant->id,
                'user_id' => $target->id,
            ]);
            $newMembership->role = 'owner';
            $newMembership->permissions = null;
            $newMembership->save();

            $subscriptions = Subscription::query()
                ->where('tenant_id', $lockedTenant->id)
                ->where('user_id', $currentOwnerId)
                ->get();

            foreach ($subscriptions as $subscription) {
                $subscription->forceFill(['user_id' => $target->id])->save();
            }

            $impact = $preview['impact'] + [
                'evidence' => [
                    'old_owner' => ['id' => $currentOwnerId, 'membership' => $oldMembership->fresh()->only(['role', 'permissions'])],
                    'new_owner' => ['id' => $target->id, 'membership' => $newMembership->fresh()->only(['role', 'permissions'])],
                ],
            ];

            $transfer = OwnershipTransfer::create([
                'tenant_id' => $lockedTenant->id,
                'from_user_id' => $currentOwnerId,
                'to_user_id' => $target->id,
                'actor_id' => $actor->id,
                'reason' => $reason,
                'impact' => $impact,
                'executed_at' => now(),
            ]);

            $this->audit->record($actor, 'tenant.owner_transferred', 'tenant', $lockedTenant->id, 'success', $reason, [
                'from_user_id' => $currentOwnerId,
                'to_user_id' => $target->id,
                'subscriptions_moved' => $subscriptions->pluck('id')->all(),
                'transfer_id' => $transfer->id,
                'evidence' => $impact['evidence'],
            ]);

            return $transfer;
        });

        return [
            'transfer' => [
                'id' => $transfer->id,
                'tenant_id' => $transfer->tenant_id,
                'from_user_id' => $transfer->from_user_id,
                'to_user_id' => $transfer->to_user_id,
                'actor_id' => $transfer->actor_id,
                'reason' => $transfer->reason,
                'impact' => $transfer->impact,
                'executed_at' => $transfer->executed_at?->toIso8601String(),
            ],
            'tenant' => $tenant->fresh(['users', 'activeSubscription.plan']),
        ];
    }

    private function ownershipRevision(Tenant $tenant): string
    {
        // IDs are returned as decimal strings so JavaScript cannot lose precision.
        return (string) (OwnershipTransfer::query()->where('tenant_id', $tenant->id)->max('id') ?? 0);
    }

    private function centralConnection(): string
    {
        return (string) config('tenancy.database.central_connection', config('database.default'));
    }
}
