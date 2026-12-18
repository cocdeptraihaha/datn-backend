<?php

namespace App\Services\Platform;

use App\Models\Plan;
use App\Models\Tenant;
use App\Models\TenantStatusHistory;
use App\Models\User;
use App\Services\Subscription\SubscriptionManager;
use App\Services\Subscription\SubscriptionService;
use App\Services\Tenant\TenantPoolService;
use App\Support\TenantDomains;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class TenantLifecycleService
{
    public function __construct(
        private readonly TenantPoolService $pool,
        private readonly SubscriptionManager $subscriptions,
        private readonly SubscriptionService $accountSubscriptions,
        private readonly DomainService $domains,
        private readonly TemplateService $templates,
        private readonly AuditLogger $audit,
    ) {}

    public function create(array $data, User $actor): Tenant
    {
        $owner = $this->resolveOwner($data ?? []);

        if ($owner->isLocked()) {
            throw ValidationException::withMessages(['owner_user_id' => ['Tài khoản chủ shop đang bị khóa.']]);
        }

        $slug = Str::lower(trim((string) ($data['slug'] ?? $data['domain'] ?? '')));

        if (! preg_match('/^[a-z0-9](?:[a-z0-9-]{1,61}[a-z0-9])?$/', $slug)) {
            throw ValidationException::withMessages(['slug' => ['Slug không hợp lệ (chỉ chữ thường, số, dấu gạch).']]);
        }

        if (in_array($slug, (array) config('tenancy.central_domains', []), true)
            || TenantDomains::isReserved($this->pool->fullDomain($slug))) {
            throw ValidationException::withMessages(['slug' => ['Slug không được trùng miền quản trị.']]);
        }

        $storeName = trim((string) ($data['store_name'] ?? ''));

        if ($storeName === '') {
            throw ValidationException::withMessages(['store_name' => ['Tên cửa hàng là bắt buộc.']]);
        }

        $plan = null;

        if (($data['plan_id'] ?? null) !== null) {
            $plan = Plan::query()->find($data['plan_id']);

            if ($plan === null) {
                throw ValidationException::withMessages(['plan_id' => ['Gói dịch vụ không tồn tại.']]);
            }

            if (! $plan->is_active) {
                throw ValidationException::withMessages(['plan_id' => ['Gói dịch vụ đang bị tắt.']]);
            }
        }

        $claimedFromPool = false;
        $tenant = $this->pool->claim($owner, $slug, $storeName);

        if ($tenant !== null) {
            $claimedFromPool = true;
        } else {
            $tenant = $this->pool->createFresh($owner, $slug, $storeName);
        }

        try {
            $tenant->forceFill([
                'status' => 'active',
                'store_name' => $storeName,
                'suspended_at' => null,
                'suspension_reason' => null,
                'suspension_until' => null,
                'suspended_by' => null,
            ])->save();

            $this->domains->syncSubdomains($tenant);

            if ($plan !== null) {
                $this->subscriptions->assign(
                    $tenant,
                    $plan,
                    'active',
                    null,
                    null,
                    null,
                    $data['idempotency_key'] ?? null,
                    $actor,
                    'Tạo shop thủ công',
                );
            } else {
                $current = $this->accountSubscriptions->current($owner);

                if ($current !== null && $current->tenant_id === null) {
                    $this->accountSubscriptions->attachTenant($owner, $tenant);
                }
            }

            try {
                // Shop mới nhận đúng mẫu mặc định đang xuất bản (ghi đè bản seed tạm của pool).
                $applied = $this->templates->applyDefaultTemplate($tenant, $claimedFromPool);

                if (! $applied) {
                    // Mẫu không đủ điều kiện gói/component -> giữ hoặc seed bộ trang an toàn.
                    $this->templates->seedFallbackIfEmpty($tenant);
                }
            } catch (Throwable) {
                try {
                    $this->templates->seedFallbackIfEmpty($tenant);
                } catch (Throwable) {
                    // Tenant schema chưa sẵn sàng: seed job sẽ xử lý.
                }
            }

            TenantStatusHistory::create([
                'tenant_id' => $tenant->id,
                'from_status' => $claimedFromPool ? 'pool' : 'provisioning',
                'to_status' => 'active',
                'reason' => 'Tạo shop thủ công',
                'actor_id' => $actor->id,
                'created_at' => now(),
            ]);

            $this->audit->record($actor, 'tenant.created', 'tenant', $tenant->id, 'success', null, [
                'store_name' => $storeName,
                'slug' => $slug,
                'owner_user_id' => $owner->id,
                'plan_id' => $plan?->id,
                'from_pool' => $claimedFromPool,
            ]);
        } catch (Throwable $exception) {
            try {
                $tenant->delete();
            } catch (Throwable) {
                // Best-effort cleanup; original error is rethrown.
            }

            throw $exception;
        }

        return $tenant->fresh(['domains', 'users', 'activeSubscription.plan']);
    }

    public function updateStatus(Tenant $tenant, string $status, ?string $reason, ?User $actor, ?Carbon $suspensionUntil = null): Tenant
    {
        if (! in_array($status, ['active', 'suspended'], true)) {
            throw ValidationException::withMessages(['status' => ['Trạng thái không hợp lệ.']]);
        }

        if (! in_array((string) $tenant->status, ['active', 'suspended'], true)) {
            throw ValidationException::withMessages(['status' => ['Cửa hàng chưa được gán cho chủ.']]);
        }

        return DB::connection($this->centralConnection())->transaction(function () use ($tenant, $status, $reason, $actor, $suspensionUntil) {
            $locked = Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $from = (string) $locked->status;

            if ($from === $status && $reason === null && $suspensionUntil === null) {
                return $locked->load(['domains', 'activeSubscription.plan']);
            }

            if ($status === 'suspended') {
                $locked->forceFill([
                    'status' => 'suspended',
                    'suspended_at' => now(),
                    'suspension_reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : 'Tạm dừng bởi quản trị viên.',
                    'suspension_until' => $suspensionUntil,
                    'suspended_by' => $actor?->id,
                ])->save();
            } else {
                $locked->forceFill([
                    'status' => 'active',
                    'suspended_at' => null,
                    'suspension_reason' => null,
                    'suspension_until' => null,
                    'suspended_by' => null,
                ])->save();
            }

            if ($from !== $status) {
                TenantStatusHistory::create([
                    'tenant_id' => $locked->id,
                    'from_status' => $from,
                    'to_status' => $status,
                    'reason' => $reason,
                    'actor_id' => $actor?->id,
                    'created_at' => now(),
                ]);
            }

            $this->audit->record($actor, 'tenant.status_updated', 'tenant', $locked->id, 'success', $reason, [
                'before' => ['status' => $from],
                'after' => ['status' => $status, 'suspension_until' => $locked->suspension_until?->toIso8601String()],
            ]);

            return $locked->fresh(['domains', 'activeSubscription.plan']);
        });
    }

    public function liftExpiredSuspensions(): int
    {
        $count = 0;

        Tenant::query()
            ->where('status', 'suspended')
            ->whereNotNull('suspension_until')
            ->where('suspension_until', '<=', now())
            ->orderBy('id')
            ->get()
            ->each(function (Tenant $tenant) use (&$count): void {
                $this->updateStatus($tenant, 'active', 'Hết thời hạn tạm dừng.', null, null);
                $count++;
            });

        return $count;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function statusHistory(Tenant $tenant): array
    {
        return TenantStatusHistory::query()
            ->where('tenant_id', $tenant->id)
            ->orderByDesc('id')
            ->get()
            ->map(function (TenantStatusHistory $history) {
                $actor = $history->actor_id ? User::query()->find($history->actor_id) : null;

                return [
                    'id' => $history->id,
                    'from_status' => $history->from_status,
                    'to_status' => $history->to_status,
                    'reason' => $history->reason,
                    'actor' => $actor ? ['id' => $actor->id, 'email' => $actor->email, 'name' => $actor->name] : null,
                    'created_at' => $history->created_at?->toIso8601String(),
                ];
            })
            ->all();
    }

    private function resolveOwner(array $data): User
    {
        if (($data['owner_user_id'] ?? null) !== null) {
            $owner = User::query()->find($data['owner_user_id']);
        } elseif (is_string($data['owner_email'] ?? null) && trim($data['owner_email']) !== '') {
            $owner = User::query()->whereRaw('LOWER(email) = ?', [Str::lower(trim($data['owner_email']))])->first();
        } else {
            $owner = null;
        }

        if ($owner === null) {
            throw ValidationException::withMessages(['owner_user_id' => ['Cần chọn chủ sở hữu hợp lệ.']]);
        }

        return $owner;
    }

    private function centralConnection(): string
    {
        return (string) config('tenancy.database.central_connection', config('database.default'));
    }
}
