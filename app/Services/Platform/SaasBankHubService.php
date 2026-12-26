<?php

namespace App\Services\Platform;

use App\Models\PlatformInvoice;
use App\Models\SaasGatewayEvent;
use App\Models\User;
use App\Models\UserTenant;
use App\Services\Payment\BankHubService;
use Illuminate\Support\Facades\DB;
use Throwable;

class SaasBankHubService
{
    public const IPN_PROVIDER = 'sepay_bank_hub_saas';

    private const SIMULATION_PROVIDER = 'sepay_bank_hub_saas_simulation';

    public function __construct(
        private readonly BillingService $billing,
        private readonly BankHubService $bankHub,
    ) {}

    public function simulationAvailable(): bool
    {
        return $this->bankHub->saasSimulationEnabled();
    }

    public function canSimulate(PlatformInvoice $invoice, ?User $user): bool
    {
        if ($user === null
            || ! $this->simulationAvailable()
            || ! $this->isOwner($user, (string) $invoice->tenant_id)
            || ! $this->isEligible($invoice)) {
            return false;
        }

        $event = SaasGatewayEvent::query()
            ->where('provider', self::SIMULATION_PROVIDER)
            ->where('event_id', $this->simulationEventId($invoice))
            ->first();

        return $event === null || $event->outcome === 'rejected';
    }

    /**
     * @return array<string, mixed>
     */
    public function simulate(PlatformInvoice $invoice, User $actor): array
    {
        $claim = DB::connection($this->centralConnection())->transaction(function () use ($invoice) {
            $locked = PlatformInvoice::query()->whereKey($invoice->id)->lockForUpdate()->first();

            if ($locked === null || ! $this->isEligible($locked)) {
                return ['outcome' => 'not_payable', 'invoice' => $locked ?? $invoice];
            }

            $event = SaasGatewayEvent::query()
                ->where('provider', self::SIMULATION_PROVIDER)
                ->where('event_id', $this->simulationEventId($locked))
                ->lockForUpdate()
                ->first();

            if ($event !== null && in_array($event->outcome, ['requested', 'accepted', 'uncertain'], true)) {
                return [
                    'outcome' => 'duplicate',
                    'invoice' => $locked,
                    'state' => $event->outcome,
                    'reference' => $event->payload['provider_reference'] ?? null,
                ];
            }

            $payload = [
                'invoice_reference' => (string) $locked->invoice_number,
                'amount' => (string) $locked->amount,
                'requested_at' => now()->toIso8601String(),
                'provider_reference' => null,
            ];

            if ($event === null) {
                $event = SaasGatewayEvent::create([
                    'provider' => self::SIMULATION_PROVIDER,
                    'event_id' => $this->simulationEventId($locked),
                    'type' => 'simulation.requested',
                    'platform_invoice_id' => $locked->id,
                    'payload' => $payload,
                    'outcome' => 'requested',
                    'processed_at' => now(),
                ]);
            } else {
                $event->forceFill([
                    'type' => 'simulation.requested',
                    'platform_invoice_id' => $locked->id,
                    'payload' => $payload,
                    'outcome' => 'requested',
                    'processed_at' => now(),
                ])->save();
            }

            return ['outcome' => 'claimed', 'invoice' => $locked, 'event' => $event];
        });

        if ($claim['outcome'] === 'not_payable') {
            return ['outcome' => 'not_payable', 'invoice' => $claim['invoice']];
        }

        if ($claim['outcome'] === 'duplicate') {
            return [
                'outcome' => 'accepted',
                'duplicate' => true,
                'invoice' => $claim['invoice'],
                'simulation_state' => (string) $claim['state'],
                'simulation_reference' => $claim['reference'],
            ];
        }

        $claimed = $claim['event'];
        $locked = $claim['invoice'];
        $xid = $this->bankHub->saasAccountXid();
        $amount = $this->wholeVndAmount($locked);
        $result = null;
        $exception = null;

        try {
            if ($xid === null || $amount === null) {
                throw new \RuntimeException('Tài khoản ngân hàng SaaS sandbox chưa được cấu hình.');
            }

            $result = $this->bankHub->simulateSaasTransaction($xid, $amount, (string) $locked->invoice_number);
        } catch (Throwable $caught) {
            $exception = $caught;
        }

        $providerOutcome = $exception !== null ? 'rejected' : ($result['outcome'] ?? 'uncertain');
        $reference = $exception !== null ? null : ($result['reference'] ?? null);
        $state = match ($providerOutcome) {
            'accepted' => 'accepted',
            'rejected' => 'rejected',
            default => 'uncertain',
        };

        $resolved = DB::connection($this->centralConnection())->transaction(function () use ($claimed, $state, $reference, $locked) {
            $row = SaasGatewayEvent::query()->whereKey($claimed->id)->lockForUpdate()->first();
            $current = PlatformInvoice::query()->find($locked->id) ?? $locked;
            $finalState = $current->status === 'paid' ? 'accepted' : $state;

            if ($row !== null) {
                $payload = is_array($row->payload) ? $row->payload : [];
                $payload['provider_reference'] = $reference;
                $payload['resolved_at'] = now()->toIso8601String();

                $row->forceFill([
                    'outcome' => $finalState,
                    'payload' => $payload,
                ])->save();
            }

            return ['invoice' => $current, 'state' => $finalState];
        });

        if ($exception !== null && $resolved['invoice']->status !== 'paid') {
            throw $exception;
        }

        if ($resolved['state'] !== 'accepted') {
            return [
                'outcome' => 'failed',
                'state' => $resolved['state'],
                'invoice' => $resolved['invoice'],
                'simulation_reference' => $reference,
            ];
        }

        return [
            'outcome' => 'accepted',
            'duplicate' => false,
            'invoice' => $resolved['invoice'],
            'simulation_state' => $resolved['state'],
            'simulation_reference' => $reference,
        ];
    }

    /**
     * Classify an authenticated Bank Hub IPN by its references. Order (BH...)
     * and SaaS invoice references are strictly disjoint; a payload carrying
     * both must settle neither.
     *
     * @param  array<string, mixed>  $transaction
     * @return array{has_bh_reference: bool, has_invoice_reference: bool, invoice_ambiguous: bool, invoice_reference: ?string}
     */
    public function classifyIpn(array $transaction): array
    {
        $rawText = trim(((string) ($transaction['payment_code'] ?? '')).' '.((string) ($transaction['content'] ?? '')));
        $upperText = strtoupper($rawText);
        $bhCodes = [];

        if ($upperText !== '') {
            $count = preg_match_all('/(?<![A-Z0-9])BH([1-9][0-9]{0,17})X[A-F0-9]{16}(?![A-Z0-9])/', $upperText, $bhMatches);
            $bhCodes = $count === false ? [] : array_values(array_unique($bhMatches[0]));
        }

        $invoice = $this->resolveInvoiceReference($rawText);

        return [
            'has_bh_reference' => $bhCodes !== [],
            'has_invoice_reference' => $invoice['present'],
            'invoice_ambiguous' => $invoice['ambiguous'],
            'invoice_reference' => $invoice['reference'],
        ];
    }

    /**
     * Settlement is restricted to the central SaaS tables via BillingService.
     * It never touches tenant order or shop payment rows.
     *
     * @param  array<string, mixed>  $transaction
     */
    public function settleIpn(array $transaction, ?string $reference = null): void
    {
        if (($transaction['transfer_type'] ?? null) !== 'credit') {
            return;
        }

        if ($reference === null) {
            $rawText = trim(((string) ($transaction['payment_code'] ?? '')).' '.((string) ($transaction['content'] ?? '')));
            $reference = $this->resolveInvoiceReference($rawText)['reference'] ?? '';
        }

        $currency = strtoupper(trim((string) ($transaction['currency'] ?? 'VND')));
        $accountNumber = (string) ($transaction['account_number'] ?? '');

        $payload = [
            'reference' => $reference,
            'amount' => $transaction['amount'] ?? null,
            'currency' => $currency === '' ? 'VND' : $currency,
            'environment' => 'sandbox',
            'transfer_type' => 'credit',
            'bank_account_xid' => strtolower((string) $transaction['bank_account_xid']),
            'account_number_last4' => strlen($accountNumber) > 4 ? substr($accountNumber, -4) : null,
        ];

        $this->billing->applyGatewayEvent(
            self::IPN_PROVIDER,
            (string) $transaction['transaction_id'],
            'invoice.paid',
            $payload,
            null,
        );
    }

    private function isEligible(PlatformInvoice $invoice): bool
    {
        if ($invoice->status !== 'pending'
            || $invoice->expires_at === null
            || $invoice->expires_at->lessThanOrEqualTo(now())
            || strtoupper((string) ($invoice->currency ?: 'VND')) !== 'VND') {
            return false;
        }

        $amount = $this->wholeVndAmount($invoice);

        if ($amount === null || $amount <= 0) {
            return false;
        }

        return $this->billing->invoiceEligibleForSandboxPayment($invoice);
    }

    private function isOwner(User $user, string $tenantId): bool
    {
        return UserTenant::query()
            ->where('user_id', $user->id)
            ->where('tenant_id', $tenantId)
            ->where('role', 'owner')
            ->exists();
    }

    private function wholeVndAmount(PlatformInvoice $invoice): ?int
    {
        $value = trim((string) $invoice->amount);

        if (preg_match('/\A\d{1,12}(?:\.0+)?\z/', $value) !== 1) {
            return null;
        }

        $whole = (int) explode('.', $value, 2)[0];

        return $whole <= 999_999_999_999 ? $whole : null;
    }

    /**
     * @return array{present: bool, ambiguous: bool, reference: ?string}
     */
    private function resolveInvoiceReference(string $text): array
    {
        if (trim($text) === '') {
            return ['present' => false, 'ambiguous' => false, 'reference' => null];
        }

        $tokenCount = preg_match_all('/[A-Za-z0-9][A-Za-z0-9._-]{2,99}/', $text, $matches);
        $formattedCount = preg_match_all('/INV-[0-9]{6}-[A-Z0-9]{6}/i', $text, $formatted);
        $values = [];

        if ($tokenCount === false || $formattedCount === false) {
            // Do not settle an invoice if reference parsing did not complete.
            return ['present' => true, 'ambiguous' => true, 'reference' => null];
        }

        foreach (array_merge($matches[0], $formatted[0]) as $token) {
            $trimmed = trim((string) $token, '._-');

            if ($trimmed === '') {
                continue;
            }

            $values[$trimmed] = $trimmed;
            $values[strtoupper($trimmed)] = strtoupper($trimmed);
            $values[strtolower($trimmed)] = strtolower($trimmed);
        }

        $formattedTokens = collect($formatted[0])
            ->map(fn ($token) => strtoupper(trim((string) $token, '._-')))
            ->filter(fn ($token) => $token !== '')
            ->unique()
            ->values();

        if ($values === []) {
            return [
                'present' => $formattedTokens->isNotEmpty(),
                'ambiguous' => $formattedTokens->count() > 1,
                'reference' => null,
            ];
        }

        $found = PlatformInvoice::query()
            ->whereIn('invoice_number', array_values($values))
            ->pluck('invoice_number')
            ->unique()
            ->values();

        $foundCount = $found->count();
        $formattedCount = $formattedTokens->count();
        $ambiguous = $foundCount > 1 || ($foundCount > 0 && $formattedCount > 1);
        $reference = ! $ambiguous && $foundCount === 1 ? (string) $found->first() : null;

        return [
            'present' => $foundCount > 0 || $formattedCount > 0,
            'ambiguous' => $ambiguous,
            'reference' => $reference,
        ];
    }

    private function simulationEventId(PlatformInvoice $invoice): string
    {
        return 'invoice:'.$invoice->id;
    }

    private function centralConnection(): string
    {
        return (string) config('tenancy.database.central_connection', config('database.default'));
    }
}
