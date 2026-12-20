<?php

namespace App\Services\Payment;

use App\Models\BankHubConnection;
use App\Models\BankHubPayment;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class BankHubService
{
    private const BASE_URL = 'https://bankhub-api-sandbox.sepay.vn/v1';

    private const BANKS = ['970422', '970416'];

    private ?string $accessToken = null;

    public function enabled(): bool
    {
        return config('services.sepay_bank_hub.enabled')
            && filled(config('services.sepay_bank_hub.client_id'))
            && filled(config('services.sepay_bank_hub.client_secret'))
            && filled(config('services.sepay_bank_hub.ipn_key'));
    }

    public function simulationEnabled(): bool
    {
        return config('services.sepay_bank_hub.simulation_enabled') === true
            && self::BASE_URL === 'https://bankhub-api-sandbox.sepay.vn/v1'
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
        return config('services.sepay_saas.simulation_enabled') === true
            && self::BASE_URL === 'https://bankhub-api-sandbox.sepay.vn/v1'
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
            && in_array($connection->bank_bin, self::BANKS, true)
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

        $link = $this->request('POST', '/link-token/create', [
            'company_xid' => $companyId,
            'purpose' => 'LINK_BANK_ACCOUNT',
            'is_mobile_app' => 0,
            'language' => 'vi',
        ])['hosted_link_url'] ?? '';

        $host = parse_url($link, PHP_URL_HOST);
        abort_unless(parse_url($link, PHP_URL_SCHEME) === 'https'
            && is_string($host) && str_ends_with($host, '.sepay.vn'), 502, 'SePay không trả về đường dẫn liên kết hợp lệ.');

        return $link;
    }

    public function syncAccount(BankHubConnection $connection): BankHubConnection
    {
        if ($connection->company_xid === null) {
            return $connection;
        }

        $accounts = $this->request('GET', '/bank-account', [
            'company_xid' => $connection->company_xid,
            'per_page' => 100,
        ])['data'] ?? null;
        abort_unless(is_array($accounts), 502, 'SePay không trả về danh sách tài khoản hợp lệ.');

        $eligible = collect($accounts)->filter(fn (array $account): bool => ($account['company_xid'] ?? null) === $connection->company_xid
            && Str::isUuid($account['xid'] ?? '')
            && in_array((string) ($account['bank_bin'] ?? ''), self::BANKS, true)
            && filter_var($account['active'] ?? false, FILTER_VALIDATE_BOOLEAN)
            && filter_var($account['bank_api_connected'] ?? false, FILTER_VALIDATE_BOOLEAN)
            && preg_match('/\A[0-9]{1,34}\z/', (string) ($account['account_number'] ?? '')) === 1
        );
        $account = $eligible->firstWhere('xid', $connection->account_xid) ?? $eligible->sortBy('xid')->first();

        $connection->update([
            'account_xid' => $account['xid'] ?? null,
            'bank_bin' => $account['bank_bin'] ?? null,
            'bank_name' => $account['brand_name'] ?? ($account['bank_code'] ?? $account['bank_bin'] ?? null),
            'account_number' => $account['account_number'] ?? null,
            'account_holder' => $account === null ? null : ($account['account_holder_name'] ?? ''),
            'accounts_checked_at' => now(),
        ]);

        return $connection;
    }

    /**
     * @return array{outcome: string, reference: ?string}
     */
    public function simulate(BankHubPayment $payment): array
    {
        return $this->simulateCreditTransaction(
            (string) $payment->account_xid,
            (int) $payment->amount_vnd,
            (string) $payment->transfer_code,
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
