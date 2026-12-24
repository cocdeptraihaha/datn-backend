<?php

namespace App\Console\Commands;

use App\Models\BankHubPayment;
use App\Models\Order;
use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class CheckBankHubDelivery extends Command
{
    private const BASE_URL = 'https://bankhub-api-sandbox.sepay.vn/v1';

    protected $signature = 'payments:check-bankhub
        {tenant : Tenant ID, slug or domain}
        {order : Order number within the tenant}';

    protected $description = 'Read-only check of Bank Hub sandbox delivery for one order';

    private ?string $accessToken = null;

    public function handle(): int
    {
        $tenant = $this->resolveTenant(trim((string) $this->argument('tenant')));
        if ($tenant === null) {
            $this->error('Tenant not found.');

            return self::FAILURE;
        }

        $orderNumber = trim((string) $this->argument('order'));
        if ($orderNumber === '') {
            $this->error('Order number is required.');

            return self::FAILURE;
        }

        $clientId = (string) config('services.sepay_bank_hub.client_id');
        $clientSecret = (string) config('services.sepay_bank_hub.client_secret');
        if ($clientId === '' || $clientSecret === '') {
            $this->error('Bank Hub credentials are not configured.');

            return self::FAILURE;
        }

        $initializedHere = false;

        try {
            if (! tenancy()->initialized || (string) tenant('id') !== (string) $tenant->id) {
                if (tenancy()->initialized) {
                    tenancy()->end();
                }

                tenancy()->initialize($tenant);
                $initializedHere = true;
            }

            $order = Order::query()->where('order_number', $orderNumber)->first();
            if ($order === null) {
                $this->error('Order not found.');

                return self::FAILURE;
            }

            $payment = BankHubPayment::query()->where('order_id', $order->id)->first();
            if ($payment === null) {
                $this->error('Bank Hub payment not found for this order.');

                return self::FAILURE;
            }

            $this->accessToken = null;

            try {
                $rows = $this->fetchTransactions($payment, $clientId, $clientSecret);
            } catch (ConnectionException) {
                $this->error('Could not reach Bank Hub sandbox.');

                return self::FAILURE;
            } catch (RuntimeException $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            } catch (Throwable) {
                $this->error('Bank Hub sandbox request failed.');

                return self::FAILURE;
            }

            $result = $this->analyze($rows, $payment, $order);

            $this->line('local_paid='.($result['local_paid'] ? 'yes' : 'no'));
            $this->line('match_count='.$result['match_count']);
            $this->line('exact_match_count='.$result['exact_match_count']);
            $this->line('duplicate_deposits='.($result['duplicate_deposits'] ? 'yes' : 'no'));
            $this->line('account_mismatch='.($result['account_mismatch'] ? 'yes' : 'no'));
            $this->line('amount_mismatch='.($result['amount_mismatch'] ? 'yes' : 'no'));
            $this->line('webhook_success='.($result['webhook_success'] ? 'yes' : 'no'));
            $this->line('potential_missed_ipn='.($result['potential_missed_ipn'] ? 'yes' : 'no'));

            $needsAttention = $result['potential_missed_ipn']
                || $result['duplicate_deposits']
                || $result['account_mismatch']
                || $result['amount_mismatch']
                || ($result['local_paid'] && $result['exact_match_count'] === 0);

            return $needsAttention ? self::FAILURE : self::SUCCESS;
        } finally {
            if ($initializedHere && tenancy()->initialized) {
                tenancy()->end();
            }
        }
    }

    private function resolveTenant(string $identifier): ?Tenant
    {
        if ($identifier === '') {
            return null;
        }

        $tenant = Tenant::query()->find($identifier);
        if ($tenant !== null) {
            return $tenant;
        }

        $domain = strtolower($identifier);
        $tenant = Tenant::query()
            ->whereHas('domains', fn ($query) => $query->whereRaw('LOWER(domain) = ?', [$domain]))
            ->first();
        if ($tenant !== null) {
            return $tenant;
        }

        $candidateDomains = array_values(array_unique(array_filter([
            $domain.'.'.strtolower((string) config('tenancy.root_domain', 'localhost')),
            $domain.'.'.strtolower((string) (config('tenancy.central_domains')[0] ?? '')),
        ])));

        return Tenant::query()
            ->whereHas('domains', fn ($query) => $query->whereIn('domain', $candidateDomains))
            ->first();
    }

    /**
     * @return array<int, mixed>
     */
    private function fetchTransactions(BankHubPayment $payment, string $clientId, string $clientSecret): array
    {
        $query = [
            'bank_account_xid' => (string) $payment->account_xid,
            'transfer_type' => 'credit',
            'q' => (string) $payment->transfer_code,
        ];

        $response = $this->http()->withToken($this->token($clientId, $clientSecret))->get('/transaction', $query);
        if ($response->unauthorized()) {
            $this->accessToken = null;
            $response = $this->http()->withToken($this->token($clientId, $clientSecret))->get('/transaction', $query);
        }

        if (! $response->successful()) {
            throw new RuntimeException('Bank Hub sandbox did not return a successful response.');
        }

        $payload = $response->json();
        if (! is_array($payload) || ! isset($payload['data']) || ! is_array($payload['data'])) {
            throw new RuntimeException('Bank Hub sandbox returned an invalid response.');
        }

        return array_values($payload['data']);
    }

    private function token(string $clientId, string $clientSecret): string
    {
        if ($this->accessToken !== null) {
            return $this->accessToken;
        }

        $response = $this->http()->asForm()->withBasicAuth($clientId, $clientSecret)->post('/token');
        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new RuntimeException('Could not authenticate with Bank Hub sandbox.');
        }

        $this->accessToken = $token;

        return $token;
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(self::BASE_URL)
            ->acceptJson()
            ->withoutRedirecting()
            ->connectTimeout(3)
            ->timeout(5);
    }

    /**
     * @param  array<int, mixed>  $rows
     * @return array{local_paid: bool, match_count: int, exact_match_count: int, duplicate_deposits: bool, account_mismatch: bool, amount_mismatch: bool, webhook_success: bool, potential_missed_ipn: bool}
     */
    private function analyze(array $rows, BankHubPayment $payment, Order $order): array
    {
        $expected = (int) $payment->amount_vnd;
        $localPaid = $order->financial_status === 'paid'
            && $payment->transaction_id !== null
            && $payment->paid_at !== null;

        $matchCount = 0;
        $exactMatchCount = 0;
        $accountMismatch = false;
        $amountMismatch = false;
        $webhookSuccess = false;
        $transactions = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            if (strtolower((string) ($row['transfer_type'] ?? '')) !== 'credit') {
                continue;
            }

            if (! $this->matchesTransferCode($row, (string) $payment->transfer_code)) {
                continue;
            }

            $accountMatches = hash_equals(
                strtolower((string) $payment->account_xid),
                strtolower((string) ($row['bank_account_xid'] ?? '')),
            ) && hash_equals(
                (string) $payment->account_number,
                (string) ($row['account_number'] ?? ''),
            );

            if (! $accountMatches) {
                $accountMismatch = true;

                continue;
            }

            $amount = $this->integerAmount($row['amount'] ?? null);
            if ($amount === null) {
                $amountMismatch = true;

                continue;
            }

            $matchCount++;

            if ($amount !== $expected) {
                $amountMismatch = true;
            } else {
                $exactMatchCount++;
            }

            if (($row['webhook_success'] ?? null) === 1 || ($row['webhook_success'] ?? null) === '1') {
                $webhookSuccess = true;
            }

            $transactionId = trim((string) ($row['transaction_id'] ?? ''));
            if ($transactionId !== '') {
                $transactions[$transactionId] = ($transactions[$transactionId] ?? 0) + 1;
            }
        }

        $duplicateDeposits = $matchCount > 1 || count(array_filter($transactions, fn (int $count): bool => $count > 1)) > 0;
        $potentialMissedIpn = ! $localPaid && $exactMatchCount > 0;

        return [
            'local_paid' => $localPaid,
            'match_count' => $matchCount,
            'exact_match_count' => $exactMatchCount,
            'duplicate_deposits' => $duplicateDeposits,
            'account_mismatch' => $accountMismatch,
            'amount_mismatch' => $amountMismatch,
            'webhook_success' => $webhookSuccess,
            'potential_missed_ipn' => $potentialMissedIpn,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function matchesTransferCode(array $row, string $transferCode): bool
    {
        $code = strtoupper(trim($transferCode));
        if ($code === '') {
            return false;
        }

        $text = strtoupper(trim((string) ($row['payment_code'] ?? '')))
            .' '
            .strtoupper(trim((string) ($row['transaction_content'] ?? '')));

        return preg_match('/(?<![A-Z0-9])'.preg_quote($code, '/').'(?![A-Z0-9])/', $text) === 1;
    }

    private function integerAmount(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }

        if (is_float($value) && is_finite($value) && floor($value) === $value && $value >= 0) {
            return (int) $value;
        }

        if (is_string($value) && preg_match('/\A([0-9]{1,18})(?:\.0+)?\z/', $value, $matches) === 1) {
            return (int) $matches[1];
        }

        return null;
    }
}
