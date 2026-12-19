<?php

namespace App\Console\Commands;

use App\Support\TenantDomains;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class RebaseTenantDomains extends Command
{
    protected $signature = 'tenancy:rebase-domains
        {--from=localhost : Existing subdomain suffix to rewrite (without leading dot)}
        {--to= : New root domain suffix; defaults to tenancy.root_domain}
        {--dry-run : Report planned domains without writing}';

    protected $description = 'Add <subdomain>.<to> domain records for tenants currently using <subdomain>.<from>';

    public function handle(): int
    {
        $from = TenantDomains::normalize((string) $this->option('from'));
        $to = TenantDomains::normalize((string) ($this->option('to') ?: config('tenancy.root_domain', '')));
        $dryRun = (bool) $this->option('dry-run');

        if ($from === '' || $to === '') {
            $this->error('Both --from and --to (or tenancy.root_domain) must be non-empty.');

            return self::FAILURE;
        }

        if ($from === $to) {
            $this->error('Source and target domain suffixes are identical.');

            return self::FAILURE;
        }

        if (! preg_match('/^[a-z0-9.-]+$/', $from) || ! preg_match('/^[a-z0-9.-]+$/', $to)) {
            $this->error('Domain suffixes may only contain lowercase letters, digits, dots and hyphens.');

            return self::FAILURE;
        }

        $central = $this->centralConnection();
        $suffix = '.'.$from;

        $sourceRows = DB::connection($central)
            ->table('domains')
            ->where('domain', 'like', '%'.$suffix)
            ->orderBy('id')
            ->get();

        $entries = [];
        $targets = [];
        $seenTargets = [];
        $conflicts = [];
        $skipped = 0;

        foreach ($sourceRows as $row) {
            $domain = TenantDomains::normalize($row->domain);

            if (! str_ends_with($domain, $suffix)) {
                $skipped++;

                continue;
            }

            $label = substr($domain, 0, -strlen($suffix));
            if ($label === '' || str_contains($label, '.')) {
                $this->warn("skip {$domain}: not a single-label subdomain");
                $skipped++;

                continue;
            }

            $target = $label.'.'.$to;

            if (in_array($label, TenantDomains::RESERVED_LABELS, true) || TenantDomains::isReserved($target)) {
                $conflicts[] = "conflict {$target}: reserved central hostname from {$domain}";

                continue;
            }

            if (isset($seenTargets[$target])) {
                $conflicts[] = "conflict {$target}: duplicate target from {$domain}";

                continue;
            }
            $seenTargets[$target] = true;

            $entries[] = [
                'source' => $domain,
                'tenant_id' => (string) $row->tenant_id,
                'target' => $target,
            ];
            $targets[] = $target;
        }

        $existingDomains = [];
        $existingMirrors = [];
        $existingTenantIds = [];

        if ($targets !== []) {
            $existingDomains = DB::connection($central)
                ->table('domains')
                ->whereIn('domain', $targets)
                ->get()
                ->keyBy('domain')
                ->all();

            $existingMirrors = DB::connection($central)
                ->table('tenant_domains')
                ->whereIn('domain', $targets)
                ->get()
                ->keyBy('domain')
                ->all();

            $tenantIds = array_values(array_unique(array_column($entries, 'tenant_id')));
            $existingTenantIds = array_flip(
                DB::connection($central)
                    ->table('tenants')
                    ->whereIn('id', $tenantIds)
                    ->pluck('id')
                    ->map(static fn ($id): string => (string) $id)
                    ->all(),
            );
        }

        $plan = [];

        foreach ($entries as $entry) {
            $target = $entry['target'];
            $tenantId = $entry['tenant_id'];
            $domainRow = $existingDomains[$target] ?? null;
            $mirrorRow = $existingMirrors[$target] ?? null;

            if ($domainRow !== null && (string) $domainRow->tenant_id !== $tenantId) {
                $conflicts[] = "conflict {$target}: already owned by another tenant in domains";

                continue;
            }

            if ($mirrorRow !== null && (string) $mirrorRow->tenant_id !== $tenantId) {
                $conflicts[] = "conflict {$target}: already owned by another tenant in tenant_domains";

                continue;
            }

            if (! isset($existingTenantIds[$tenantId])) {
                $this->warn("skip {$entry['source']}: tenant {$tenantId} not found");
                $skipped++;

                continue;
            }

            $plan[] = [
                'source' => $entry['source'],
                'target' => $target,
                'tenant_id' => $tenantId,
                'create_domain' => $domainRow === null,
                'create_mirror' => $mirrorRow === null,
            ];
        }

        if ($conflicts !== []) {
            foreach ($conflicts as $conflict) {
                $this->error($conflict);
            }

            $this->info(sprintf(
                '%screated=0 existing=0 repaired=0 skipped=%d conflicts=%d',
                $dryRun ? '[dry-run] ' : '',
                $skipped,
                count($conflicts),
            ));

            return self::FAILURE;
        }

        $existing = 0;
        $pending = [];

        foreach ($plan as $item) {
            if (! $item['create_domain'] && ! $item['create_mirror']) {
                $existing++;

                continue;
            }

            $pending[] = $item;
        }

        if ($dryRun) {
            $created = 0;
            $repaired = 0;

            foreach ($pending as $item) {
                if ($item['create_domain'] && $item['create_mirror']) {
                    $this->line("would create {$item['target']} for tenant {$item['tenant_id']}");
                    $created++;
                } elseif (! $item['create_domain']) {
                    $this->line("would repair mirror {$item['target']} for tenant {$item['tenant_id']}");
                    $repaired++;
                } else {
                    $this->line("would repair domain {$item['target']} for tenant {$item['tenant_id']}");
                    $repaired++;
                }
            }

            $this->info(sprintf(
                '[dry-run] created=%d existing=%d repaired=%d skipped=%d conflicts=0',
                $created,
                $existing,
                $repaired,
                $skipped,
            ));

            return self::SUCCESS;
        }

        $created = 0;
        $repaired = 0;
        $lines = [];

        try {
            DB::connection($central)->transaction(function () use ($central, $pending, &$created, &$repaired, &$lines): void {
                $now = now();

                foreach ($pending as $item) {
                    $target = $item['target'];
                    $tenantId = $item['tenant_id'];

                    $domainOwner = DB::connection($central)
                        ->table('domains')
                        ->where('domain', $target)
                        ->lockForUpdate()
                        ->first();

                    if ($domainOwner !== null && (string) $domainOwner->tenant_id !== $tenantId) {
                        throw new RuntimeException("conflict {$target}: already owned by another tenant in domains");
                    }

                    $mirrorOwner = DB::connection($central)
                        ->table('tenant_domains')
                        ->where('domain', $target)
                        ->lockForUpdate()
                        ->first();

                    if ($mirrorOwner !== null && (string) $mirrorOwner->tenant_id !== $tenantId) {
                        throw new RuntimeException("conflict {$target}: already owned by another tenant in tenant_domains");
                    }

                    if (! DB::connection($central)->table('tenants')->where('id', $tenantId)->exists()) {
                        throw new RuntimeException("tenant {$tenantId} not found");
                    }

                    if ($domainOwner === null) {
                        DB::connection($central)->table('domains')->insert([
                            'domain' => $target,
                            'tenant_id' => $tenantId,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }

                    if ($mirrorOwner === null) {
                        DB::connection($central)->table('tenant_domains')->insert([
                            'tenant_id' => $tenantId,
                            'domain' => $target,
                            'kind' => 'subdomain',
                            'status' => 'verified',
                            'verified_at' => $now,
                            'ssl_status' => 'valid',
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }

                    if ($domainOwner === null && $mirrorOwner === null) {
                        $created++;
                        $lines[] = "created {$target} for tenant {$tenantId}";
                    } else {
                        $repaired++;
                        $lines[] = ($domainOwner === null ? 'repaired domain ' : 'repaired mirror ')."{$target} for tenant {$tenantId}";
                    }
                }
            });
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());
            $this->info(sprintf(
                'created=0 existing=0 repaired=0 skipped=%d conflicts=1',
                $skipped,
            ));

            return self::FAILURE;
        }

        foreach ($lines as $line) {
            $this->line($line);
        }

        $this->info(sprintf(
            'created=%d existing=%d repaired=%d skipped=%d conflicts=0',
            $created,
            $existing,
            $repaired,
            $skipped,
        ));

        return self::SUCCESS;
    }

    private function centralConnection(): string
    {
        return (string) config('tenancy.database.central_connection', config('database.default'));
    }
}
