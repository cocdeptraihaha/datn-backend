<?php

namespace App\Services\Orders;

use App\Models\PaymentEvent;
use App\Support\LocalDateBounds;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class PaymentReportService
{
    /**
     * @param  array{from?: string|null, to?: string|null, method?: string|null, status?: string|null}  $filters
     * @return array{
     *     filters: array{from: string|null, to: string|null, method: string|null, status: string|null},
     *     summary: array<string, mixed>,
     *     rows: array<int, array<string, mixed>>
     * }
     */
    public function report(array $filters): array
    {
        $resolved = [
            'from' => $this->stringOrNull($filters['from'] ?? null),
            'to' => $this->stringOrNull($filters['to'] ?? null),
            'method' => $this->stringOrNull($filters['method'] ?? null),
            'status' => $this->stringOrNull($filters['status'] ?? null),
        ];

        $from = $this->lowerBound($resolved['from']);
        $to = $this->upperBoundExclusive($resolved['to']);

        $rows = array_merge(
            $this->codRemittedRows($resolved, $from, $to),
            $this->codAwaitingRows($resolved, $from, $to),
            $this->bankEventRows($resolved, $from, $to),
            $this->refundRows($resolved, $from, $to),
        );

        usort($rows, fn (array $a, array $b): int => strcmp((string) $b['occurred_at'], (string) $a['occurred_at'])
            ?: $b['order_id'] <=> $a['order_id']
            ?: strcmp((string) $b['source'], (string) $a['source']));

        return [
            'filters' => $resolved,
            'summary' => $this->summary($rows),
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<int, string>
     */
    public function csvCells(array $row): array
    {
        return [
            (string) ($row['category'] ?? ''),
            (string) ($row['source'] ?? ''),
            (string) ($row['occurred_at'] ?? ''),
            (string) ($row['order_number'] ?? ''),
            (string) ($row['payment_method'] ?? ''),
            (string) ($row['financial_status'] ?? ''),
            (string) ($row['amount_dong'] ?? 0),
            (string) ($row['reference'] ?? ''),
        ];
    }

    private function codRemittedRows(array $filters, ?string $from, ?string $to): array
    {
        $query = DB::table('orders')
            ->select(['id', 'order_number', 'payment_method', 'financial_status', 'cod_remitted_at', 'cod_remitted_dong', 'cod_remittance_reference'])
            ->whereNotNull('cod_remitted_at');

        $this->applyOrderFilters($query, $filters, 'cod_remitted_at', $from, $to);

        return $query->get()->map(fn ($order): array => [
            'category' => 'real_receipt',
            'source' => 'cod_remittance',
            'occurred_at' => $this->iso($order->cod_remitted_at),
            'order_id' => (int) $order->id,
            'order_number' => (string) $order->order_number,
            'payment_method' => (string) $order->payment_method,
            'financial_status' => (string) $order->financial_status,
            'amount_dong' => (int) $order->cod_remitted_dong,
            'reference' => $order->cod_remittance_reference,
            'is_sandbox' => false,
        ])->all();
    }

    private function codAwaitingRows(array $filters, ?string $from, ?string $to): array
    {
        $query = DB::table('orders')
            ->select(['id', 'order_number', 'payment_method', 'financial_status', 'cod_collected_at', 'cod_collected_dong', 'cod_collection_reference'])
            ->where('payment_method', 'cod')
            ->whereNotNull('cod_collected_at')
            ->whereNull('cod_remitted_at');

        $this->applyOrderFilters($query, $filters, 'cod_collected_at', $from, $to);

        return $query->get()->map(fn ($order): array => [
            'category' => 'awaiting_cod',
            'source' => 'cod_collection',
            'occurred_at' => $this->iso($order->cod_collected_at),
            'order_id' => (int) $order->id,
            'order_number' => (string) $order->order_number,
            'payment_method' => (string) $order->payment_method,
            'financial_status' => (string) $order->financial_status,
            'amount_dong' => (int) $order->cod_collected_dong,
            'reference' => $order->cod_collection_reference,
            'is_sandbox' => false,
        ])->all();
    }

    private function bankEventRows(array $filters, ?string $from, ?string $to): array
    {
        $query = DB::table('payment_events')
            ->join('orders', 'orders.id', '=', 'payment_events.order_id')
            ->select([
                'payment_events.order_id',
                'payment_events.amount_dong',
                'payment_events.is_sandbox',
                'payment_events.evidence_reference',
                'payment_events.occurred_at',
                'orders.order_number',
                'orders.payment_method',
                'orders.financial_status',
            ])
            ->where('payment_events.event_type', PaymentEvent::BANK_IPN_MATCHED);

        $this->applyOrderFilters($query, $filters, 'payment_events.occurred_at', $from, $to);

        return $query->get()->map(function ($event): array {
            $isSandbox = (bool) $event->is_sandbox;

            return [
                'category' => $isSandbox ? 'sandbox' : 'real_receipt',
                'source' => $isSandbox ? 'sandbox_ipn' : 'bank_ipn',
                'occurred_at' => $this->iso($event->occurred_at),
                'order_id' => (int) $event->order_id,
                'order_number' => (string) $event->order_number,
                'payment_method' => (string) $event->payment_method,
                'financial_status' => (string) $event->financial_status,
                'amount_dong' => (int) $event->amount_dong,
                'reference' => $event->evidence_reference,
                'is_sandbox' => $isSandbox,
            ];
        })->all();
    }

    private function refundRows(array $filters, ?string $from, ?string $to): array
    {
        if (! DB::getSchemaBuilder()->hasTable('order_refunds')) {
            return [];
        }

        // A confirmed refund is its own money event: it must remain visible
        // under status=refunded/partially_refunded even when the order itself is still paid.
        if ($filters['status'] !== null && ! in_array($filters['status'], ['refunded', 'partially_refunded'], true)) {
            return [];
        }

        $query = DB::table('order_refunds')
            ->join('orders', 'orders.id', '=', 'order_refunds.order_id')
            ->select([
                'order_refunds.order_id',
                'order_refunds.amount_dong',
                'order_refunds.is_sandbox',
                'order_refunds.reference',
                'order_refunds.confirmed_at',
                'orders.order_number',
                'orders.payment_method',
                'orders.financial_status',
            ])
            ->where('order_refunds.status', 'confirmed');

        $refundFilters = $filters;
        $refundFilters['status'] = null;
        $this->applyOrderFilters($query, $refundFilters, 'order_refunds.confirmed_at', $from, $to);

        return $query->get()->map(function ($refund): array {
            $isSandbox = (bool) $refund->is_sandbox;

            return [
                'category' => $isSandbox ? 'sandbox' : 'refunded',
                'source' => $isSandbox ? 'sandbox_refund' : 'order_refund',
                'occurred_at' => $this->iso($refund->confirmed_at),
                'order_id' => (int) $refund->order_id,
                'order_number' => (string) $refund->order_number,
                'payment_method' => (string) $refund->payment_method,
                'financial_status' => (string) $refund->financial_status,
                'amount_dong' => (int) $refund->amount_dong,
                'reference' => $refund->reference,
                'is_sandbox' => $isSandbox,
            ];
        })->all();
    }

    private function applyOrderFilters(
        $query,
        array $filters,
        string $timeColumn,
        ?string $from,
        ?string $to,
    ): void {
        if ($from !== null) {
            $query->where($timeColumn, '>=', $from);
        }

        if ($to !== null) {
            $query->where($timeColumn, '<', $to);
        }

        if ($filters['method'] !== null) {
            $query->where('orders.payment_method', $filters['method']);
        }

        if ($filters['status'] !== null) {
            $query->where('orders.financial_status', $filters['status']);
        }
    }

    private function lowerBound(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (LocalDateBounds::isDateOnly($value)) {
            return LocalDateBounds::startOfDayUtc($value);
        }

        return Carbon::parse($value)->startOfDay()->utc()->format('Y-m-d H:i:s');
    }

    private function upperBoundExclusive(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (LocalDateBounds::isDateOnly($value)) {
            return LocalDateBounds::nextDayStartUtc($value);
        }

        return Carbon::parse($value)->endOfDay()->addSecond()->utc()->format('Y-m-d H:i:s');
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function summary(array $rows): array
    {
        $summary = [
            'real_receipt_dong' => 0,
            'cod_remitted_dong' => 0,
            'bank_received_dong' => 0,
            'refunded_dong' => 0,
            'awaiting_cod_dong' => 0,
            'sandbox_received_dong' => 0,
            'sandbox_refunded_dong' => 0,
            'sandbox_excluded_from_real' => true,
            'counts' => [
                'real_receipt' => 0,
                'refunded' => 0,
                'awaiting_cod' => 0,
                'sandbox_received' => 0,
                'sandbox_refunded' => 0,
            ],
        ];

        foreach ($rows as $row) {
            $amount = (int) $row['amount_dong'];

            if ($row['category'] === 'real_receipt') {
                $summary['real_receipt_dong'] += $amount;
                $summary['counts']['real_receipt']++;

                if ($row['source'] === 'cod_remittance') {
                    $summary['cod_remitted_dong'] += $amount;
                } else {
                    $summary['bank_received_dong'] += $amount;
                }
            } elseif ($row['category'] === 'refunded') {
                $summary['refunded_dong'] += $amount;
                $summary['counts']['refunded']++;
            } elseif ($row['category'] === 'awaiting_cod') {
                $summary['awaiting_cod_dong'] += $amount;
                $summary['counts']['awaiting_cod']++;
            } elseif ($row['source'] === 'sandbox_refund') {
                $summary['sandbox_refunded_dong'] += $amount;
                $summary['counts']['sandbox_refunded']++;
            } else {
                $summary['sandbox_received_dong'] += $amount;
                $summary['counts']['sandbox_received']++;
            }
        }

        return $summary;
    }

    private function iso(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::parse($value)->toIso8601String();
    }

    private function stringOrNull(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (string) $value;
    }
}
