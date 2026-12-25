<?php

namespace App\Services\Platform;

use App\Models\BankHubConnection;
use App\Models\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class PaymentMonitoringService
{
    private const SCHEMA_CACHE_SECONDS = 300;

    private const TRACKED_TABLES = [
        'bank_hub_payments',
        'payment_events',
        'payment_reconciliations',
        'webhook_deliveries',
    ];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @return array<string, mixed>
     */
    public function overview(): array
    {
        $tenants = Tenant::query()->assigned()->orderBy('id')->get();
        $connections = $tenants->isEmpty()
            ? collect()
            : BankHubConnection::query()
                ->whereIn('tenant_id', $tenants->pluck('id')->all())
                ->get()
                ->keyBy('tenant_id');

        $batchedStats = $tenants->isEmpty() ? [] : $this->batchedStats($tenants);

        $rows = [];
        $partial = false;

        foreach ($tenants as $tenant) {
            try {
                $stats = $batchedStats !== null
                    ? $batchedStats[$tenant->id]
                    : $this->tenantStats($tenant);
                $rows[] = $this->buildRow($tenant, $connections->get($tenant->id), $stats);
            } catch (Throwable) {
                $partial = true;
                $rows[] = [
                    'tenant' => [
                        'id' => $tenant->id,
                        'name' => $tenant->store_name ?? $tenant->id,
                        'status' => $tenant->status,
                    ],
                    'available' => false,
                    'error' => 'Không đọc được dữ liệu thanh toán của cửa hàng.',
                ];
            }
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'partial' => $partial,
            'tenants' => $rows,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function forTenant(Tenant $tenant): array
    {
        $connection = BankHubConnection::query()->where('tenant_id', $tenant->id)->first();

        return $this->buildRow($tenant, $connection, $this->tenantStats($tenant));
    }

    /**
     * @param  array<string, mixed>  $stats
     * @return array<string, mixed>
     */
    private function buildRow(Tenant $tenant, ?BankHubConnection $connection, array $stats): array
    {
        $connectionRow = [
            'connected' => $connection !== null
                && $connection->account_xid !== null
                && $connection->account_number !== null,
            'bank_name' => $connection?->bank_name,
            'account_last_four' => $connection?->account_number
                ? substr((string) $connection->account_number, -4)
                : null,
            'balances_checked_at' => $connection?->accounts_checked_at?->toIso8601String(),
            'environment' => 'sandbox',
        ];

        return [
            'tenant' => [
                'id' => $tenant->id,
                'name' => $tenant->store_name ?? $tenant->id,
                'status' => $tenant->status,
            ],
            'available' => true,
            'connection' => $connectionRow,
            'stats' => $stats,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function defaultStats(): array
    {
        return [
            'bank_payments_total' => 0,
            'bank_payments_paid' => 0,
            'bank_payments_amount_dong' => 0,
            'sandbox_payment_events' => 0,
            'real_payment_events' => 0,
            'reconciliations_open' => 0,
            'reconciliations_resolved' => 0,
            'reconciliation_issues' => [],
            'webhook_failures' => 0,
            'webhook_failure_samples' => [],
        ];
    }

    /**
     * Aggregate every tenant's stats in a handful of queries. Only valid for
     * PostgreSQL schema tenancy, where all tenant schemas share one database.
     *
     * @param  Collection<int, Tenant>  $tenants
     * @return array<string, array<string, mixed>>|null
     */
    private function batchedStats(Collection $tenants): ?array
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return null;
        }

        $schemas = [];
        foreach ($tenants as $tenant) {
            $schema = $tenant->database()->getName();
            if (! is_string($schema) || $schema === '') {
                return null;
            }
            $schemas[$tenant->id] = $schema;
        }

        try {
            return $this->queryBatchedStats($tenants, $schemas);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  Collection<int, Tenant>  $tenants
     * @param  array<string, string>  $schemas
     * @return array<string, array<string, mixed>>
     */
    private function queryBatchedStats(Collection $tenants, array $schemas): array
    {
        $schemaNames = array_values(array_unique($schemas));
        $schemaPlaceholders = implode(', ', array_fill(0, count($schemaNames), '?'));
        $tablePlaceholders = implode(', ', array_fill(0, count(self::TRACKED_TABLES), '?'));

        $tableRows = DB::select(
            'select table_schema, table_name from information_schema.tables '
            ."where table_schema in ({$schemaPlaceholders}) and table_name in ({$tablePlaceholders})",
            array_merge($schemaNames, self::TRACKED_TABLES),
        );

        $tablesBySchema = [];
        foreach ($tableRows as $row) {
            $tablesBySchema[$row->table_schema][$row->table_name] = true;
        }

        $sandboxSchemas = [];
        $eventSchemas = [];
        foreach ($tablesBySchema as $schemaName => $tables) {
            if (isset($tables['payment_events'])) {
                $eventSchemas[] = $schemaName;
            }
        }
        if ($eventSchemas !== []) {
            $eventPlaceholders = implode(', ', array_fill(0, count($eventSchemas), '?'));
            $columnRows = DB::select(
                'select table_schema from information_schema.columns '
                ."where table_schema in ({$eventPlaceholders}) and table_name = ? and column_name = ?",
                array_merge($eventSchemas, ['payment_events', 'is_sandbox']),
            );
            foreach ($columnRows as $row) {
                $sandboxSchemas[$row->table_schema] = true;
            }
        }

        $result = [];
        foreach ($tenants as $tenant) {
            $result[$tenant->id] = $this->defaultStats();
        }

        $this->fillBankAndEventStats($tenants, $schemas, $tablesBySchema, $sandboxSchemas, $result);
        $this->fillReconciliationStats($tenants, $schemas, $tablesBySchema, $result);
        $this->fillWebhookStats($tenants, $schemas, $tablesBySchema, $result);

        return $result;
    }

    /**
     * @param  Collection<int, Tenant>  $tenants
     * @param  array<string, string>  $schemas
     * @param  array<string, array<string, bool>>  $tablesBySchema
     * @param  array<string, bool>  $sandboxSchemas
     * @param  array<string, array<string, mixed>>  $result
     */
    private function fillBankAndEventStats(
        Collection $tenants,
        array $schemas,
        array $tablesBySchema,
        array $sandboxSchemas,
        array &$result,
    ): void {
        $selects = [];
        $bindings = [];

        foreach ($tenants as $tenant) {
            $schema = $schemas[$tenant->id];
            $tables = $tablesBySchema[$schema] ?? [];
            $quotedSchema = $this->quoteIdentifier($schema);

            $bankPart = isset($tables['bank_hub_payments'])
                ? '(select count(*) as bank_payments_total, '
                    .'count(paid_at) as bank_payments_paid, '
                    .'coalesce(sum(case when paid_at is not null then amount_vnd else 0 end), 0) as bank_payments_amount_dong '
                    .'from '.$quotedSchema.'.bank_hub_payments) as bp'
                : '(select 0::bigint as bank_payments_total, 0::bigint as bank_payments_paid, 0::bigint as bank_payments_amount_dong) as bp';

            if (isset($tables['payment_events'])) {
                $eventsPart = isset($sandboxSchemas[$schema])
                    ? '(select coalesce(sum(case when is_sandbox then 1 else 0 end), 0) as sandbox_payment_events, '
                        .'coalesce(sum(case when is_sandbox then 0 else 1 end), 0) as real_payment_events '
                        .'from '.$quotedSchema.'.payment_events) as pe'
                    : '(select count(*) as sandbox_payment_events, 0::bigint as real_payment_events '
                        .'from '.$quotedSchema.'.payment_events) as pe';
            } else {
                $eventsPart = '(select 0::bigint as sandbox_payment_events, 0::bigint as real_payment_events) as pe';
            }

            $selects[] = 'select cast(? as text) as tenant_id, bp.*, pe.* from '.$bankPart.' cross join '.$eventsPart;
            $bindings[] = $tenant->id;
        }

        $rows = DB::select(implode(' union all ', $selects), $bindings);

        $keys = [
            'bank_payments_total',
            'bank_payments_paid',
            'bank_payments_amount_dong',
            'sandbox_payment_events',
            'real_payment_events',
        ];

        foreach ($rows as $row) {
            $tenantId = (string) $row->tenant_id;
            if (! isset($result[$tenantId])) {
                continue;
            }
            foreach ($keys as $key) {
                $result[$tenantId][$key] = (int) $row->{$key};
            }
        }
    }

    /**
     * @param  Collection<int, Tenant>  $tenants
     * @param  array<string, string>  $schemas
     * @param  array<string, array<string, bool>>  $tablesBySchema
     * @param  array<string, array<string, mixed>>  $result
     */
    private function fillReconciliationStats(
        Collection $tenants,
        array $schemas,
        array $tablesBySchema,
        array &$result,
    ): void {
        $selects = [];
        $bindings = [];

        foreach ($tenants as $tenant) {
            $schema = $schemas[$tenant->id];
            if (! isset($tablesBySchema[$schema]['payment_reconciliations'])) {
                continue;
            }
            $quotedSchema = $this->quoteIdentifier($schema);
            $selects[] = '(select cast(? as text) as tenant_id, id, issue, source, status, expected_dong, '
                .'received_dong, created_at, '
                ."sum(case when status = 'open' then 1 else 0 end) over () as open_total, "
                ."sum(case when status = 'resolved' then 1 else 0 end) over () as resolved_total "
                .'from '.$quotedSchema.'.payment_reconciliations order by id desc limit 20)';
            $bindings[] = $tenant->id;
        }

        if ($selects === []) {
            return;
        }

        $rows = DB::select(
            'select * from ('.implode(' union all ', $selects).') as reconciliation_union '
            .'order by tenant_id, id desc',
            $bindings,
        );

        foreach ($rows as $row) {
            $tenantId = (string) $row->tenant_id;
            if (! isset($result[$tenantId])) {
                continue;
            }
            $result[$tenantId]['reconciliations_open'] = (int) $row->open_total;
            $result[$tenantId]['reconciliations_resolved'] = (int) $row->resolved_total;
            $result[$tenantId]['reconciliation_issues'][] = [
                'issue' => $row->issue,
                'source' => $row->source,
                'status' => $row->status,
                'expected_dong' => $row->expected_dong === null ? null : (int) $row->expected_dong,
                'received_dong' => $row->received_dong === null ? null : (int) $row->received_dong,
                'created_at' => $row->created_at,
            ];
        }
    }

    /**
     * @param  Collection<int, Tenant>  $tenants
     * @param  array<string, string>  $schemas
     * @param  array<string, array<string, bool>>  $tablesBySchema
     * @param  array<string, array<string, mixed>>  $result
     */
    private function fillWebhookStats(
        Collection $tenants,
        array $schemas,
        array $tablesBySchema,
        array &$result,
    ): void {
        $selects = [];
        $bindings = [];

        foreach ($tenants as $tenant) {
            $schema = $schemas[$tenant->id];
            if (! isset($tablesBySchema[$schema]['webhook_deliveries'])) {
                continue;
            }
            $quotedSchema = $this->quoteIdentifier($schema);
            $selects[] = '(select cast(? as text) as tenant_id, id, status, response_code, created_at, '
                .'count(*) over () as total_failures '
                .'from '.$quotedSchema.'.webhook_deliveries '
                ."where status in ('failed', 'error') or response_code >= 400 "
                .'order by id desc limit 10)';
            $bindings[] = $tenant->id;
        }

        if ($selects === []) {
            return;
        }

        $rows = DB::select(
            'select * from ('.implode(' union all ', $selects).') as webhook_union '
            .'order by tenant_id, id desc',
            $bindings,
        );

        foreach ($rows as $row) {
            $tenantId = (string) $row->tenant_id;
            if (! isset($result[$tenantId])) {
                continue;
            }
            $result[$tenantId]['webhook_failures'] = (int) $row->total_failures;
            $result[$tenantId]['webhook_failure_samples'][] = [
                'id' => $row->id,
                'status' => $row->status,
                'response_code' => $row->response_code === null ? null : (int) $row->response_code,
                'created_at' => $row->created_at,
            ];
        }
    }

    private function quoteIdentifier(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }

    /**
     * Per-tenant fallback for drivers without shared schema access (SQLite tests).
     *
     * @return array<string, mixed>
     */
    private function tenantStats(Tenant $tenant): array
    {
        $computed = $tenant->run(function () use ($tenant): array {
            $stats = [];
            $schema = $this->schemaMetadata($tenant);
            $tables = $schema['tables'];

            $parts = [];
            if (in_array('bank_hub_payments', $tables, true)) {
                $parts[] = '(select count(*) as bank_payments_total, '
                    .'count(paid_at) as bank_payments_paid, '
                    .'coalesce(sum(case when paid_at is not null then amount_vnd else 0 end), 0) as bank_payments_amount_dong '
                    .'from bank_hub_payments) as bank_payments';
            }

            if (in_array('payment_events', $tables, true)) {
                if ($schema['payment_events_has_is_sandbox']) {
                    $parts[] = '(select coalesce(sum(case when is_sandbox then 1 else 0 end), 0) as sandbox_payment_events, '
                        .'coalesce(sum(case when is_sandbox then 0 else 1 end), 0) as real_payment_events '
                        .'from payment_events) as payment_events';
                } else {
                    $parts[] = '(select count(*) as sandbox_payment_events from payment_events) as payment_events';
                }
            }

            if ($parts !== []) {
                $row = DB::selectOne('select * from '.implode(' cross join ', $parts));
                foreach (['bank_payments_total', 'bank_payments_paid', 'bank_payments_amount_dong', 'sandbox_payment_events', 'real_payment_events'] as $key) {
                    if (property_exists($row, $key)) {
                        $stats[$key] = (int) $row->{$key};
                    }
                }
            }

            if (in_array('payment_reconciliations', $tables, true)) {
                $issues = DB::select(
                    'select issue, source, status, expected_dong, received_dong, created_at, '
                    ."sum(case when status = 'open' then 1 else 0 end) over () as open_total, "
                    ."sum(case when status = 'resolved' then 1 else 0 end) over () as resolved_total "
                    .'from payment_reconciliations order by id desc limit 20'
                );

                if ($issues !== []) {
                    $stats['reconciliations_open'] = (int) $issues[0]->open_total;
                    $stats['reconciliations_resolved'] = (int) $issues[0]->resolved_total;
                }

                $stats['reconciliation_issues'] = array_map(fn ($row) => [
                    'issue' => $row->issue,
                    'source' => $row->source,
                    'status' => $row->status,
                    'expected_dong' => $row->expected_dong === null ? null : (int) $row->expected_dong,
                    'received_dong' => $row->received_dong === null ? null : (int) $row->received_dong,
                    'created_at' => $row->created_at,
                ], $issues);
            }

            if (in_array('webhook_deliveries', $tables, true)) {
                $failures = DB::select(
                    'select id, status, response_code, created_at, count(*) over () as total_failures '
                    .'from webhook_deliveries '
                    ."where status in ('failed', 'error') or response_code >= 400 "
                    .'order by id desc limit 10'
                );

                if ($failures !== []) {
                    $stats['webhook_failures'] = (int) $failures[0]->total_failures;
                }

                $stats['webhook_failure_samples'] = array_map(fn ($row) => [
                    'id' => $row->id,
                    'status' => $row->status,
                    'response_code' => $row->response_code === null ? null : (int) $row->response_code,
                    'created_at' => $row->created_at,
                ], $failures);
            }

            return $stats;
        });

        return array_replace($this->defaultStats(), $computed);
    }

    /**
     * @return array{tables: list<string>, payment_events_has_is_sandbox: bool}
     */
    private function schemaMetadata(Tenant $tenant): array
    {
        return Cache::remember(
            'platform:payment-monitoring:schema:'.$tenant->id,
            self::SCHEMA_CACHE_SECONDS,
            function (): array {
                $tables = array_column(
                    Schema::getTables(Schema::getCurrentSchemaName()),
                    'name',
                );

                $paymentEventsHasIsSandbox = in_array('payment_events', $tables, true)
                    && in_array(
                        'is_sandbox',
                        array_column(Schema::getColumns('payment_events'), 'name'),
                        true,
                    );

                return [
                    'tables' => $tables,
                    'payment_events_has_is_sandbox' => $paymentEventsHasIsSandbox,
                ];
            },
        );
    }
}
