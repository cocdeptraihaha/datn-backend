<?php

namespace App\Services\Platform;

use App\Models\BankHubConnection;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class PaymentMonitoringService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @return array<string, mixed>
     */
    public function overview(): array
    {
        $rows = [];
        $partial = false;

        foreach (Tenant::query()->assigned()->orderBy('id')->get() as $tenant) {
            try {
                $rows[] = $this->forTenant($tenant);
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

        $stats = [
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

        $tenant->run(function () use (&$stats) {
            if (Schema::hasTable('bank_hub_payments')) {
                $stats['bank_payments_total'] = (int) DB::table('bank_hub_payments')->count();
                $stats['bank_payments_paid'] = (int) DB::table('bank_hub_payments')->whereNotNull('paid_at')->count();
                $stats['bank_payments_amount_dong'] = (int) DB::table('bank_hub_payments')->whereNotNull('paid_at')->sum('amount_vnd');
            }

            if (Schema::hasTable('payment_events')) {
                $hasSandbox = Schema::hasColumn('payment_events', 'is_sandbox');
                $query = DB::table('payment_events');

                if ($hasSandbox) {
                    $stats['sandbox_payment_events'] = (int) (clone $query)->where('is_sandbox', true)->count();
                    $stats['real_payment_events'] = (int) (clone $query)->where('is_sandbox', false)->count();
                } else {
                    $stats['sandbox_payment_events'] = (int) (clone $query)->count();
                }
            }

            if (Schema::hasTable('payment_reconciliations')) {
                $stats['reconciliations_open'] = (int) DB::table('payment_reconciliations')->where('status', 'open')->count();
                $stats['reconciliations_resolved'] = (int) DB::table('payment_reconciliations')->where('status', 'resolved')->count();

                // Payload is never returned raw; only the sanitized cause and amounts.
                $stats['reconciliation_issues'] = DB::table('payment_reconciliations')
                    ->orderByDesc('id')
                    ->limit(20)
                    ->get(['issue', 'source', 'status', 'expected_dong', 'received_dong', 'created_at'])
                    ->map(fn ($row) => [
                        'issue' => $row->issue,
                        'source' => $row->source,
                        'status' => $row->status,
                        'expected_dong' => $row->expected_dong === null ? null : (int) $row->expected_dong,
                        'received_dong' => $row->received_dong === null ? null : (int) $row->received_dong,
                        'created_at' => $row->created_at,
                    ])
                    ->all();
            }

            if (Schema::hasTable('webhook_deliveries')) {
                $failures = DB::table('webhook_deliveries')
                    ->where(function ($query) {
                        $query->where('status', 'failed')
                            ->orWhere('status', 'error')
                            ->orWhere('response_code', '>=', 400);
                    })
                    ->orderByDesc('id')
                    ->limit(10)
                    ->get(['id', 'status', 'response_code', 'created_at']);

                $stats['webhook_failures'] = (int) DB::table('webhook_deliveries')
                    ->where(function ($query) {
                        $query->where('status', 'failed')
                            ->orWhere('status', 'error')
                            ->orWhere('response_code', '>=', 400);
                    })
                    ->count();

                $stats['webhook_failure_samples'] = $failures->map(fn ($row) => [
                    'id' => $row->id,
                    'status' => $row->status,
                    'response_code' => $row->response_code === null ? null : (int) $row->response_code,
                    'created_at' => $row->created_at,
                ])->all();
            }
        });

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
}
