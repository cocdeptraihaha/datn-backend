<?php

namespace App\Services\Tenant;

use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use App\Support\TenantDomains;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Stancl\Tenancy\Database\Models\Domain;
use Throwable;

class TenantPoolService
{
    public function availableCount(): int
    {
        return Tenant::query()->where('status', 'pool')->count();
    }

    public function targetCount(): int
    {
        $max = max(1, (int) config('tenant_pool.max', 10));
        $min = min($max, max(0, (int) config('tenant_pool.min', 3)));
        $available = $this->availableCount();

        if ($available >= $max) {
            return $available;
        }

        if ($this->isOffPeak()) {
            return $max;
        }

        return $available < $min ? $min : $available;
    }

    public function isOffPeak(): bool
    {
        $hour = now(config('tenant_pool.timezone', 'Asia/Ho_Chi_Minh'))->hour;
        $start = (int) config('tenant_pool.offpeak_start', 1);
        $end = (int) config('tenant_pool.offpeak_end', 5);

        if ($start === $end) {
            return false;
        }

        return $start < $end
            ? $hour >= $start && $hour < $end
            : $hour >= $start || $hour < $end;
    }

    public function provisionOne(): Tenant
    {
        $tenant = null;

        try {
            $tenant = Tenant::create([
                'id' => 'pool'.Str::lower(Str::random(12)),
                'status' => 'provisioning',
                'store_name' => config('tenant_pool.default_store_name', 'Cửa hàng mẫu'),
            ]);

            $tenant->status = 'pool';
            $tenant->save();

            return $tenant;
        } catch (Throwable $exception) {
            Log::error('Tenant pool provisioning failed: '.$exception->getMessage());

            if ($tenant) {
                try {
                    $tenant->delete();
                } catch (Throwable $cleanupException) {
                    Log::warning('Could not remove failed pool tenant '.$tenant->id.': '.$cleanupException->getMessage());
                }
            }

            throw $exception;
        }
    }

    public function claim(User $user, string $slug, string $storeName, bool $awaitingPayment = false): ?Tenant
    {
        $fullDomain = $this->fullDomain($slug);

        try {
            return DB::connection($this->centralConnection())->transaction(function () use ($user, $slug, $fullDomain, $storeName, $awaitingPayment) {
                $tenant = Tenant::query()
                    ->where('status', 'pool')
                    ->orderBy('created_at')
                    ->lockForUpdate()
                    ->first();

                if (! $tenant) {
                    return null;
                }

                $this->assertDomainAvailable($fullDomain);

                $tenant->status = 'active';
                $tenant->setAttribute('store_name', $this->storeName($slug, $storeName));
                $tenant->setAttribute('awaiting_initial_subscription', $awaitingPayment);
                $tenant->save();

                $tenant->domains()->create(['domain' => $fullDomain]);

                UserTenant::create([
                    'user_id' => $user->id,
                    'tenant_id' => $tenant->id,
                    'role' => 'owner',
                ]);

                return $tenant;
            });
        } catch (QueryException $exception) {
            throw $this->domainConflict($exception, $fullDomain);
        }
    }

    public function createFresh(User $user, string $slug, string $storeName, bool $awaitingPayment = false): Tenant
    {
        $fullDomain = $this->fullDomain($slug);
        $this->assertDomainAvailable($fullDomain);

        try {
            $tenant = Tenant::create([
                'id' => $slug,
                'status' => 'provisioning',
                'awaiting_initial_subscription' => $awaitingPayment,
                'store_name' => $this->storeName($slug, $storeName),
            ]);
        } catch (QueryException $exception) {
            if ($this->isUniqueViolation($exception)) {
                throw ValidationException::withMessages([
                    'store_id' => ['Cửa hàng này đã tồn tại. Vui lòng chọn tên khác.'],
                ]);
            }

            throw $exception;
        }

        try {
            DB::connection($this->centralConnection())->transaction(function () use ($tenant, $user, $fullDomain) {
                $tenant->status = 'active';
                $tenant->save();

                $tenant->domains()->create(['domain' => $fullDomain]);

                UserTenant::create([
                    'user_id' => $user->id,
                    'tenant_id' => $tenant->id,
                    'role' => 'owner',
                ]);
            });
        } catch (Throwable $exception) {
            try {
                $tenant->delete();
            } catch (Throwable $cleanupException) {
                Log::warning('Could not remove failed tenant '.$tenant->id.': '.$cleanupException->getMessage());
            }

            if ($exception instanceof QueryException) {
                throw $this->domainConflict($exception, $fullDomain);
            }

            throw $exception;
        }

        return $tenant;
    }

    public function removeStaleProvisioning(): int
    {
        $minutes = max(1, (int) config('tenant_pool.stale_minutes', 60));

        return Tenant::query()
            ->where('status', 'provisioning')
            ->where('updated_at', '<', now()->subMinutes($minutes))
            ->get()
            ->reduce(function (int $removed, Model $tenant): int {
                try {
                    $tenant->delete();

                    return $removed + 1;
                } catch (Throwable $exception) {
                    Log::warning('Could not remove stale provisioning tenant '.$tenant->getKey().': '.$exception->getMessage());

                    return $removed;
                }
            }, 0);
    }

    public function fullDomain(string $slug): string
    {
        $centralDomain = config('tenancy.central_domains')[0];

        return $slug.'.'.$centralDomain;
    }

    private function assertDomainAvailable(string $domain): void
    {
        if (TenantDomains::isReserved($domain)) {
            throw ValidationException::withMessages([
                'domain' => ['Tên miền này là miền quản trị, không thể dùng cho cửa hàng.'],
            ]);
        }

        if (Domain::query()->where('domain', $domain)->exists()) {
            throw ValidationException::withMessages([
                'domain' => ['Tên miền này đã có người sử dụng. Vui lòng chọn tên khác.'],
            ]);
        }
    }

    private function domainConflict(QueryException $exception, string $domain): Throwable
    {
        if (! $this->isUniqueViolation($exception)) {
            return $exception;
        }

        return ValidationException::withMessages([
            'domain' => ['Tên miền này đã có người sử dụng. Vui lòng chọn tên khác.'],
        ]);
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        $sqlState = $exception->errorInfo[0] ?? $exception->getCode();

        return in_array($sqlState, ['23000', '23505'], true);
    }

    private function storeName(string $slug, string $storeName): string
    {
        return trim($storeName) !== '' ? trim($storeName) : $slug;
    }

    private function centralConnection(): string
    {
        return config('tenancy.database.central_connection', config('database.default'));
    }
}
