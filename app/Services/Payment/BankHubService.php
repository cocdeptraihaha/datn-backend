<?php

namespace App\Services\Payment;

use App\Models\BankHubConnection;
use App\Models\BankHubPayment;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class BankHubService
{
    private const BASE_URL = 'https://bankhub-api-sandbox.sepay.vn/v1';

    // Bank Hub's supported banks, using the BINs from https://vietqr.app/banks.json.
    // A linked account is not necessarily eligible for direct-account VietQR.
    // https://developer.sepay.vn/vi/bankhub/tong-quan
    private const BANKS = [
        '970422' => 'MBBank',
        '970416' => 'ACB',
        '970432' => 'VPBank',
        '970423' => 'TPBank',
        '970415' => 'VietinBank',
        '970418' => 'BIDV',
        '970448' => 'OCB',
        '970452' => 'KienLongBank',
        '970426' => 'MSB',
        '970403' => 'Sacombank',
    ];

    private const DIRECT_QR_BANKS = ['970422', '970416', '970432', '970423', '970415', '970403'];

    private ?string $accessToken = null;

    public function enabled(): bool
    {
        return config('services.sepay_bank_hub.enabled')
            && filled(config('services.sepay_bank_hub.client_id'))
            && filled(config('services.sepay_bank_hub.client_secret'))
            && filled(config('services.sepay_bank_hub.ipn_key'));
    }

    /** Simulation must never be enabled for a non-sandbox transport endpoint. */
    private function allowsSimulation(string $configKey, string $baseUrl): bool
    {
        return config($configKey) === true && $baseUrl === 'https://bankhub-api-sandbox.sepay.vn/v1';
    }

    public function simulationEnabled(): bool
    {
        return $this->allowsSimulation('services.sepay_bank_hub.simulation_enabled', self::BASE_URL)
            && $this->enabled();
    }

    public function saasAccountXid(): ?string
    {
        $xid = trim((string) (config('platform.billing.bank_account_xid')
            ?: config('platform.billing.vietqr.bank_account_xid')
            ?: config('services.sepay_saas.bank_account_xid')
            ?: ''));

        return Str::isUuid($xid) ? strtolower($xid) : null;
    }

    public function saasAccountNumber(): ?string
    {
        $number = trim((string) config('platform.billing.vietqr.account_number', ''));

        return $number !== '' ? $number : null;
    }

    public function saasQrConfigured(): bool
    {
        $qr = (array) config('platform.billing.vietqr', []);

        foreach (['bank_bin', 'account_number', 'account_holder'] as $field) {
            if (trim((string) ($qr[$field] ?? '')) === '') {
                return false;
            }
        }

        return true;
    }

    public function saasSandboxEnvironment(): bool
    {
        return (string) config('services.sepay_saas.environment', 'sandbox') === 'sandbox';
    }

    public function saasSimulationEnabled(): bool
    {
        return $this->allowsSimulation('services.sepay_saas.simulation_enabled', self::BASE_URL)
            && $this->saasSandboxEnvironment()
            && $this->saasAccountXid() !== null
            && $this->saasQrConfigured()
            && filled(config('services.sepay_bank_hub.client_id'))
            && filled(config('services.sepay_bank_hub.client_secret'));
    }

    public function saasIpnEnabled(): bool
    {
        return $this->saasSandboxEnvironment()
            && $this->saasAccountXid() !== null
            && filled(config('services.sepay_bank_hub.ipn_key'));
    }

    public function connection(): ?BankHubConnection
    {
        return BankHubConnection::query()->where('tenant_id', tenant('id'))->first();
    }

    public function available(): bool
    {
        return $this->enabled() && $this->eligible($this->connection());
    }

    public function eligibleConnection(): ?BankHubConnection
    {
        $connection = $this->connection();

        return $this->eligible($connection) ? $connection : null;
    }

    public function checkoutConnection(): ?BankHubConnection
    {
        if (! $this->enabled()) {
            return null;
        }

        $connection = $this->connection();
        if ($connection === null || $connection->company_xid === null) {
            return null;
        }

        if ($connection->accounts_checked_at === null
            || $connection->accounts_checked_at->lt(now()->subMinutes(5))) {
            $connection = $this->syncAccount($connection);
        }

        return $this->eligible($connection) ? $connection : null;
    }

    private function eligible(?BankHubConnection $connection): bool
    {
        return $connection !== null
            && $connection->company_xid !== null
            && $connection->account_xid !== null
            && $connection->bank_name !== null
            && $connection->qr_status === 'ready'
            && in_array($connection->bank_bin, self::DIRECT_QR_BANKS, true)
            && preg_match('/\A[0-9]{1,34}\z/', (string) $connection->account_number) === 1
            && $connection->account_holder !== null;
    }

    public function startLink(): string
    {
        $connection = BankHubConnection::query()->firstOrCreate(['tenant_id' => tenant('id')]);
        $companyId = $connection->getConnection()->transaction(function () use ($connection) {
            $connection = BankHubConnection::query()->lockForUpdate()->findOrFail($connection->id);

            if ($connection->company_xid === null) {
                $companyName = 'DATN Sandbox '.substr(hash('sha256', (string) $connection->tenant_id), 0, 24);
                $companies = $this->request('GET', '/company', ['q' => $companyName]);
                $company = collect($companies['data'] ?? [])->firstWhere('full_name', $companyName);
                $company ??= $this->request('POST', '/company/create', [
                    'full_name' => $companyName,
                    'status' => 'Active',
                ])['data'] ?? [];

                abort_unless(Str::isUuid($company['xid'] ?? ''), 502, 'SePay không trả về mã công ty hợp lệ.');
                $connection->update(['company_xid' => $company['xid']]);
            }

            return $connection->company_xid;
        });

        $this->request('POST', '/company/edit/'.$companyId, [
            'status' => 'Active',
            'transaction_amount' => 'Unlimited',
        ]);

        return $this->hostedLink([
            'company_xid' => $companyId,
            'purpose' => 'LINK_BANK_ACCOUNT',
            'is_mobile_app' => 0,
            'language' => 'vi',
        ]);
    }

    /**
     * A stable, tenant- and company-scoped opaque identity; never reveal provider
     * XIDs or rely on display names/last four digits to identify an account.
     */
    public function accountKey(BankHubConnection $connection, string $accountId): string
    {
        return hash_hmac('sha256', json_encode([
            'bankhub-account-v1',
            $connection->tenant_id,
            strtolower((string) $connection->company_xid),
            strtolower($accountId),
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    /** @return array{hosted_link_url: string, verification_key: string} */
    public function startUnlink(string $expectedAccountKey): array
    {
        $connection = $this->connection();
        abort_unless($connection !== null
            && Str::isUuid($connection->company_xid ?? '')
            && Str::isUuid($connection->account_xid ?? ''), 409, 'Cửa hàng chưa có tài khoản Bank Hub đang liên kết.');

        $targetKey = $this->accountKey($connection, $connection->account_xid);
        abort_unless(hash_equals($targetKey, $expectedAccountKey), 409, 'Liên kết đã thay đổi. Vui lòng tải lại.');

        $this->ensureNoPendingPayments($connection);

        // Never create a company or select a replacement account for an unlink.
        // Resolve the exact current tenant account against an authoritative list.
        $accounts = $this->providerAccounts($connection->company_xid);
        abort_unless($this->linkedProviderAccounts($accounts)->contains(
            fn (array $account): bool => $account['xid'] === $connection->account_xid
        ), 409, 'Tài khoản không còn hoạt động trên SePay. Vui lòng tải lại trạng thái liên kết.');

        $current = $this->connection();
        abort_unless($current?->id === $connection->id
            && $current->company_xid === $connection->company_xid
            && $current->account_xid === $connection->account_xid, 409, 'Liên kết đã thay đổi. Vui lòng tải lại.');
        $this->ensureNoPendingPayments($connection);

        // Creating a one-use token does not perform an unlink. The hosted flow
        // must complete, then a successful provider status sync decides eligibility.
        return [
            'hosted_link_url' => $this->hostedLink([
                'company_xid' => $connection->company_xid,
                'purpose' => 'UNLINK_BANK_ACCOUNT',
                'bank_account_xid' => $connection->account_xid,
                'is_mobile_app' => 0,
                'language' => 'vi',
            ]),
            'verification_key' => $targetKey,
        ];
    }

    private function ensureNoPendingPayments(BankHubConnection $connection): void
    {
        $pending = BankHubPayment::query()
            ->where('account_xid', $connection->account_xid)
            ->whereNull('transaction_id')
            ->whereNull('paid_at')
            ->where(function ($query) {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->whereHas('order', function ($query) {
                $query->where('payment_method', 'banking')
                    ->where('status', '!=', 'cancelled')
                    ->where('financial_status', 'pending');
            })
            ->exists();

        abort_if($pending, 409, 'Còn mã QR thanh toán chưa hết hạn. Vui lòng đợi thanh toán hoặc hết hạn trước khi hủy liên kết.');
    }

    private function hostedLink(array $parameters): string
    {
        $response = $this->request('POST', '/link-token/create', $parameters);
        $this->ensureProviderSuccess($response);
        $link = $response['hosted_link_url'] ?? null;
        $parts = is_string($link) && filter_var($link, FILTER_VALIDATE_URL) !== false ? parse_url($link) : false;
        $host = is_array($parts) ? strtolower($parts['host'] ?? '') : '';

        abort_unless(is_array($parts)
            && ($parts['scheme'] ?? null) === 'https'
            && str_ends_with($host, '.sepay.vn')
            && ! isset($parts['user'])
            && ! isset($parts['pass'])
            && ($parts['port'] ?? 443) === 443, 502, 'SePay không trả về đường dẫn liên kết hợp lệ.');

        return $link;
    }

    public function syncAccount(BankHubConnection $connection): BankHubConnection
    {
        return $this->syncAccountStatus($connection)['connection'];
    }

    /**
     * Provide the selected account together with the authoritative active
     * membership, including other accounts and those not QR-ready. An unlink of
     * one account is not an unlink of all accounts belonging to a company.
     *
     * @return array{connection: BankHubConnection, active_account_keys: list<string>|null}
     */
    public function syncAccountStatus(BankHubConnection $connection): array
    {
        if ($connection->company_xid === null) {
            return ['connection' => $connection, 'active_account_keys' => null];
        }

        $accounts = $this->providerAccounts($connection->company_xid);
        $linked = $this->linkedProviderAccounts($accounts);
        $activeKeys = collect($accounts)
            ->filter(fn (array $account): bool => $account['active'])
            ->map(fn (array $account): string => $this->accountKey($connection, $account['xid']))
            ->values()->all();

        return $connection->getConnection()->transaction(function () use ($connection, $linked, $activeKeys) {
            $current = BankHubConnection::query()->lockForUpdate()->findOrFail($connection->id);

            // An older sync response must not overwrite a newer selection.
            if ($current->company_xid !== $connection->company_xid
                || $current->account_xid !== $connection->account_xid
                || $current->qr_status !== $connection->qr_status
                || $current->getRawOriginal('accounts_checked_at') !== $connection->getRawOriginal('accounts_checked_at')) {
                // This provider response may predate the concurrent update. A
                // caller must retry rather than infer unlink from stale absence.
                return ['connection' => $current, 'active_account_keys' => null];
            }

            // Keep the current linked account, even when it is not QR-ready.
            // With no current account, prefer a QR-ready one, then use a stable XID.
            $account = $linked->firstWhere('xid', $connection->account_xid)
                ?? $linked->where('qr_status', 'ready')->sortBy('xid')->first()
                ?? $linked->sortBy('xid')->first();

            $current->update([
                'account_xid' => $account['xid'] ?? null,
                'bank_bin' => $account['bank_bin'] ?? null,
                'bank_name' => $account === null ? null : self::BANKS[$account['bank_bin']],
                'qr_status' => $account['qr_status'] ?? 'not_linked',
                'account_number' => $account['account_number'] ?? null,
                'account_holder' => $account === null ? null : $account['account_holder_name'],
                'accounts_checked_at' => now(),
            ]);

            return ['connection' => $current, 'active_account_keys' => $activeKeys];
        });
    }

    /**
     * Verify the complete company-scoped list before interpreting absence as an
     * inactive/unlinked account. Malformed/foreign/truncated responses fail closed.
     *
     * @return list<array<string, mixed>>
     */
    private function providerAccounts(string $companyId): array
    {
        abort_unless(Str::isUuid($companyId), 502, 'Mã công ty SePay không hợp lệ.');

        $accounts = [];
        $total = null;
        $hasMore = true;

        for ($page = 1; $page <= 10 && $hasMore; $page++) {
            $response = $this->request('GET', '/bank-account', [
                'company_xid' => $companyId,
                'per_page' => 100,
                'page' => $page,
            ]);
            $this->ensureProviderSuccess($response);
            $rows = $response['data'] ?? null;
            abort_unless(is_array($rows) && array_is_list($rows), 502, 'SePay không trả về danh sách tài khoản hợp lệ.');

            foreach ($rows as $account) {
                abort_unless(is_array($account)
                    && is_string($account['xid'] ?? null)
                    && Str::isUuid($account['xid'])
                    && ($account['company_xid'] ?? null) === $companyId
                    && ! isset($accounts[$account['xid']]), 502, 'Danh sách tài khoản SePay không khớp công ty.');

                $account['active'] = $this->providerBoolean($account['active'] ?? null);
                $account['bank_api_connected'] = $this->providerBoolean($account['bank_api_connected'] ?? null);
                abort_if($account['active'] === null || $account['bank_api_connected'] === null, 502, 'Trạng thái tài khoản SePay không hợp lệ.');

                $accounts[$account['xid']] = $account;
            }

            $meta = $response['meta'] ?? null;
            if ($meta === null) {
                // Existing single-page responses may omit metadata, but a full
                // page without pagination metadata cannot prove account absence.
                abort_unless($page === 1 && count($rows) < 100, 502, 'Không xác minh được đầy đủ danh sách tài khoản SePay.');
                $hasMore = false;
            } else {
                abort_unless(is_array($meta), 502, 'Thông tin phân trang SePay không hợp lệ.');
                $hasMore = $this->providerBoolean($meta['has_more'] ?? null);
                $pageTotal = filter_var($meta['total'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                abort_unless($hasMore !== null
                    && $pageTotal !== false
                    && ($total === null || $total === $pageTotal)
                    && (! $hasMore || $rows !== []), 502, 'Không xác minh được đầy đủ danh sách tài khoản SePay.');
                $total = $pageTotal;
            }
        }

        abort_if($hasMore || ($total !== null && $total !== count($accounts)), 502, 'Danh sách tài khoản SePay chưa đầy đủ.');

        return array_values($accounts);
    }

    private function providerBoolean(mixed $value): ?bool
    {
        return match ($value) {
            true, 1, '1', 'true' => true,
            false, 0, '0', 'false' => false,
            default => null,
        };
    }

    private function ensureProviderSuccess(array $response): void
    {
        if (array_key_exists('code', $response)) {
            $code = filter_var($response['code'], FILTER_VALIDATE_INT);
            abort_unless($code !== false && $code >= 200 && $code < 300, 502, 'SePay không xử lý được yêu cầu.');
        }
    }

    /**
     * @param  list<array<string, mixed>>  $accounts
     * @return Collection<int, covariant non-empty-array<string, mixed>>
     */
    private function linkedProviderAccounts(array $accounts): Collection
    {
        return collect($accounts)->filter(function (array $account): bool {
            // Inactive entries include deactivated Bank Hub links; do not resurrect them.
            if (! $account['active']) {
                return false;
            }

            $bankBin = $account['bank_bin'] ?? null;
            abort_unless((is_string($bankBin) || is_int($bankBin))
                && preg_match('/\A[0-9]{6}\z/', (string) $bankBin) === 1, 502, 'Mã ngân hàng SePay không hợp lệ.');
            if (! isset(self::BANKS[(string) $bankBin])) {
                return false;
            }

            abort_unless(is_string($account['account_number'] ?? null)
                && preg_match('/\A[0-9]{1,34}\z/', $account['account_number']) === 1
                && is_string($account['account_holder_name'] ?? null)
                && trim($account['account_holder_name']) !== ''
                && (! isset($account['brand_name']) || is_string($account['brand_name']))
                && (! isset($account['bank_code']) || is_string($account['bank_code']))
                && (! isset($account['account_type']) || is_string($account['account_type'])), 502, 'Thông tin tài khoản SePay không hợp lệ.');

            return true;
        })->map(function (array $account): array {
            $account['bank_bin'] = (string) $account['bank_bin'];
            $account['qr_status'] = $this->providerQrStatus($account);

            return $account;
        })->values();
    }

    private function providerQrStatus(array $account): string
    {
        if (! $account['bank_api_connected']) {
            return 'bank_api_disconnected';
        }

        // These banks need a VA (not the main account) for automatic notification.
        // The Bank Hub detail API does not distinguish official VA vs description-based
        // VA, so we must not guess a receiving account or transfer description.
        // https://developer.sepay.vn/vi/tien-ich-khac/tao-qr-code
        if (! in_array($account['bank_bin'], self::DIRECT_QR_BANKS, true)) {
            return 'virtual_account_required';
        }

        $type = $account['account_type'] ?? null;
        if ($account['bank_bin'] === '970432') {
            // VPBank NEO household accounts receive via VA only.
            return match ($type) {
                'individual' => 'ready',
                'business_household' => 'virtual_account_required',
                default => 'account_type_unverified',
            };
        }

        if ($type !== null && ! in_array($type, ['individual', 'business_household', 'enterprise'], true)) {
            return 'account_type_unverified';
        }

        // Require a documented direct-QR type for VietinBank and Sacombank.
        if (in_array($account['bank_bin'], ['970415', '970403'], true)
            && ! in_array($type, ['individual', 'business_household'], true)) {
            return 'account_type_unverified';
        }

        return 'ready';
    }

    /**
     * @return array{outcome: string, reference: ?string}
     */
    public function simulate(BankHubPayment $payment): array
    {
        return $this->simulateCreditTransaction(
            (string) $payment->account_xid,
            (int) $payment->amount_vnd,
            $payment->transferContent(),
        );
    }

    public function simulateSaasTransaction(string $bankAccountXid, int $amount, string $content): array
    {
        return $this->simulateCreditTransaction($bankAccountXid, $amount, $content);
    }

    private function simulateCreditTransaction(string $bankAccountXid, int $amount, string $transactionContent): array
    {
        $payload = [
            'bank_account_xid' => $bankAccountXid,
            'transfer_type' => 'credit',
            'amount' => $amount,
            'transaction_content' => $transactionContent,
        ];

        try {
            $token = $this->token();
        } catch (ConnectionException) {
            return ['outcome' => 'rejected', 'reference' => null];
        }

        try {
            $response = $this->http()->withToken($token)->post('/transaction/create', $payload);
            if ($response->unauthorized()) {
                $this->accessToken = null;
                try {
                    $token = $this->token();
                } catch (ConnectionException) {
                    return ['outcome' => 'rejected', 'reference' => null];
                }
                $response = $this->http()->withToken($token)->post('/transaction/create', $payload);
            }
        } catch (ConnectionException) {
            return ['outcome' => 'uncertain', 'reference' => null];
        }

        if ($response->clientError()) {
            return ['outcome' => 'rejected', 'reference' => null];
        }

        if (! $response->successful()) {
            return ['outcome' => 'uncertain', 'reference' => null];
        }

        $body = $response->json();
        if (! is_array($body)) {
            return ['outcome' => 'uncertain', 'reference' => null];
        }

        if (array_key_exists('code', $body)) {
            $code = $body['code'];
            if (! is_int($code) && ! (is_string($code) && preg_match('/\A[0-9]{3}\z/', $code) === 1)) {
                return ['outcome' => 'uncertain', 'reference' => null];
            }

            $code = (int) $code;

            if ($code >= 400 && $code <= 499) {
                if ($response->status() === 201 && $this->simulationReference($body) !== null) {
                    return ['outcome' => 'uncertain', 'reference' => null];
                }

                return ['outcome' => 'rejected', 'reference' => null];
            }

            if ($code === 200) {
                return [
                    'outcome' => 'accepted',
                    'reference' => $this->simulationReference($body),
                ];
            }

            if ($code !== 201) {
                return ['outcome' => 'uncertain', 'reference' => null];
            }
        } elseif ($response->status() !== 201) {
            return ['outcome' => 'uncertain', 'reference' => null];
        }

        $reference = $this->simulationReference($body);
        if ($reference === null) {
            return ['outcome' => 'uncertain', 'reference' => null];
        }

        return [
            'outcome' => 'accepted',
            'reference' => $reference,
        ];
    }

    private function simulationReference(array $body): ?string
    {
        $candidates = [];
        if (is_array($body['data'] ?? null)) {
            $candidates[] = $body['data']['transaction_id'] ?? null;
            $candidates[] = $body['data']['id'] ?? null;
            $candidates[] = $body['data']['xid'] ?? null;
        }

        $candidates[] = $body['transaction_id'] ?? null;
        $candidates[] = $body['id'] ?? null;
        $candidates[] = $body['xid'] ?? null;

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && preg_match('/\A\S{1,100}\z/', $candidate) === 1) {
                return $candidate;
            }

            if (is_int($candidate) && $candidate >= 0 && strlen((string) $candidate) <= 100) {
                return (string) $candidate;
            }
        }

        return null;
    }

    private function request(string $method, string $path, array $parameters): array
    {
        try {
            $options = [$method === 'GET' ? 'query' : 'json' => $parameters];
            $response = $this->http()->withToken($this->token())->send($method, $path, $options);
            if ($response->unauthorized()) {
                $this->accessToken = null;
                $response = $this->http()->withToken($this->token())->send($method, $path, $options);
            }
        } catch (ConnectionException) {
            abort(502, 'Không thể kết nối SePay Bank Hub sandbox.');
        }

        abort_unless($response->successful() && is_array($response->json()), 502, 'SePay Bank Hub sandbox không xử lý được yêu cầu.');

        return $response->json();
    }

    private function token(): string
    {
        if ($this->accessToken === null) {
            $response = $this->http()->asForm()->withBasicAuth(
                config('services.sepay_bank_hub.client_id'),
                config('services.sepay_bank_hub.client_secret'),
            )->post('/token');
            $token = $response->json('access_token');
            abort_unless($response->successful() && is_string($token) && $token !== '', 502, 'Không xác thực được với SePay Bank Hub sandbox.');
            $this->accessToken = $token;
        }

        return $this->accessToken;
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(self::BASE_URL)->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(8);
    }
}
