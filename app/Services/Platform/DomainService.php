<?php

namespace App\Services\Platform;

use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Models\User;
use App\Services\Platform\Contracts\DnsLookup;
use App\Services\Platform\Contracts\SslProbe;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DomainService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly DnsLookup $dns,
        private readonly SslProbe $ssl,
    ) {}

    public function listForTenant(Tenant $tenant): array
    {
        $this->syncSubdomains($tenant);

        return TenantDomain::query()
            ->where('tenant_id', $tenant->id)
            ->orderBy('id')
            ->get()
            ->map(fn (TenantDomain $domain) => $this->row($domain))
            ->all();
    }

    public function listAll(): array
    {
        return TenantDomain::query()
            ->orderBy('id')
            ->get()
            ->map(function (TenantDomain $domain) {
                $tenant = Tenant::query()->find($domain->tenant_id);

                return $this->row($domain) + [
                    'tenant' => $tenant ? [
                        'id' => $tenant->id,
                        'name' => $tenant->store_name ?? $tenant->id,
                        'status' => $tenant->status,
                    ] : null,
                ];
            })
            ->all();
    }

    public function verify(TenantDomain $record, ?User $actor = null): array
    {
        if ($record->kind !== 'custom') {
            return ['verified' => true, 'record' => $this->row($record)];
        }

        $prefix = (string) config('platform.domains.txt_prefix', '_tenantify-verify');
        $name = $prefix.'.'.$record->domain;
        $token = (string) $record->verification_token;

        $records = $this->dns->txtRecords($name);
        $verified = $token !== '' && in_array($token, $records, true);

        $checks = [
            'verified' => $verified,
            'checked_at' => now()->toIso8601String(),
            'expected_name' => $name,
            'expected_value' => $token,
            'found_records' => $records,
        ];

        if (! $verified) {
            $record->forceFill(['status' => 'pending', 'dns_checks' => $checks])->save();

            if ($actor !== null) {
                $this->audit->record($actor, 'tenant.domain_verify_failed', 'tenant_domain', $record->id, 'failed', 'TXT record chưa khớp', [
                    'domain' => $record->domain,
                ]);
            }

            return ['verified' => false, 'record' => $this->row($record->fresh())];
        }

        DB::connection($this->centralConnection())->transaction(function () use ($record, $checks, $actor) {
            $locked = TenantDomain::query()->whereKey($record->id)->lockForUpdate()->firstOrFail();

            $otherOwner = DB::table('domains')
                ->where('domain', $locked->domain)
                ->where('tenant_id', '!=', $locked->tenant_id)
                ->first();

            if ($otherOwner !== null) {
                throw ValidationException::withMessages(['domain' => ['Tên miền đã được gắn cho cửa hàng khác.']]);
            }

            if (! DB::table('domains')->where('domain', $locked->domain)->exists()) {
                DB::table('domains')->insert([
                    'domain' => $locked->domain,
                    'tenant_id' => $locked->tenant_id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $locked->forceFill([
                'status' => 'verified',
                'verified_at' => now(),
                'dns_checks' => $checks,
            ])->save();

            if ($actor !== null) {
                $this->audit->record($actor, 'tenant.domain_verified', 'tenant_domain', $locked->id, 'success', null, [
                    'tenant_id' => $locked->tenant_id,
                    'domain' => $locked->domain,
                ]);
            }
        });

        return ['verified' => true, 'record' => $this->row($record->fresh())];
    }

    public function checkSsl(TenantDomain $record, User $actor): TenantDomain
    {
        $result = $this->ssl->check($record->domain);

        $record->forceFill([
            'ssl_status' => $result['valid'] ? 'valid' : 'invalid',
            'ssl_error' => $result['valid'] ? null : $result['error'],
        ])->save();

        $this->audit->record($actor, 'tenant.domain_ssl_checked', 'tenant_domain', $record->id, 'success', null, [
            'domain' => $record->domain,
            'ssl_status' => $record->ssl_status,
            'ssl_error' => $record->ssl_error,
        ]);

        return $record->fresh();
    }

    public function delete(TenantDomain $record, User $actor): void
    {
        if ($record->kind === 'subdomain') {
            throw ValidationException::withMessages(['domain' => ['Không thể xóa subdomain mặc định của cửa hàng.']]);
        }

        DB::connection($this->centralConnection())->transaction(function () use ($record, $actor) {
            DB::table('domains')
                ->where('domain', $record->domain)
                ->where('tenant_id', $record->tenant_id)
                ->delete();

            $record->delete();

            $this->audit->record($actor, 'tenant.domain_removed', 'tenant_domain', $record->id, 'success', null, [
                'tenant_id' => $record->tenant_id,
                'domain' => $record->domain,
            ]);
        });
    }

    public function syncSubdomains(Tenant $tenant): void
    {
        $domains = $tenant->domains()->orderBy('id')->get();

        foreach ($domains as $domain) {
            if (! preg_match('/^[a-z0-9.-]+$/', (string) $domain->domain)) {
                continue;
            }

            $existing = TenantDomain::query()->where('domain', $domain->domain)->first();

            if ($existing === null) {
                TenantDomain::create([
                    'tenant_id' => $tenant->id,
                    'domain' => $domain->domain,
                    'kind' => 'subdomain',
                    'status' => 'verified',
                    'verified_at' => $domain->created_at ?? now(),
                    'ssl_status' => 'valid',
                ]);
            }
        }
    }

    public function row(TenantDomain $domain): array
    {
        return [
            'id' => $domain->id,
            'tenant_id' => $domain->tenant_id,
            'domain' => $domain->domain,
            'kind' => $domain->kind,
            'status' => $domain->status,
            'verification_token' => $domain->kind === 'custom' ? $domain->verification_token : null,
            'dns_checks' => $domain->dns_checks,
            'ssl_status' => $domain->ssl_status,
            'ssl_error' => $domain->ssl_error,
            'verified_at' => $domain->verified_at?->toIso8601String(),
            'created_at' => $domain->created_at?->toIso8601String(),
        ];
    }

    private function centralConnection(): string
    {
        return (string) config('tenancy.database.central_connection', config('database.default'));
    }
}
