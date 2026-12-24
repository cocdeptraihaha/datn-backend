<?php

namespace Tests\Feature;

use App\Console\Commands\CheckBankHubDelivery;
use App\Models\BankHubPayment;
use App\Models\Order;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

class CheckBankHubDeliveryTest extends TestCase
{
    public function test_decimal_string_amount_matches_expected_and_reports_webhook_success(): void
    {
        $result = $this->analyze([$this->row(['amount' => '289000.00'])], 289000);

        $this->assertSame([
            'local_paid' => false,
            'match_count' => 1,
            'exact_match_count' => 1,
            'duplicate_deposits' => false,
            'account_mismatch' => false,
            'amount_mismatch' => false,
            'webhook_success' => true,
            'potential_missed_ipn' => true,
        ], $result);
    }

    public function test_paid_order_with_decimal_string_amount_is_not_a_missed_ipn(): void
    {
        $result = $this->analyze(
            [$this->row(['amount' => '289000.00', 'webhook_success' => 1])],
            289000,
            ['financial_status' => 'paid'],
            ['transaction_id' => 'tx-paid', 'paid_at' => '2026-12-24 00:00:00'],
        );

        $this->assertTrue($result['local_paid']);
        $this->assertSame(1, $result['exact_match_count']);
        $this->assertTrue($result['webhook_success']);
        $this->assertFalse($result['potential_missed_ipn']);
    }

    public function test_decimal_string_amount_mismatch_is_still_detected(): void
    {
        $result = $this->analyze([$this->row(['amount' => '289000.00'])], 240000);

        $this->assertSame(1, $result['match_count']);
        $this->assertSame(0, $result['exact_match_count']);
        $this->assertTrue($result['amount_mismatch']);
        $this->assertTrue($result['webhook_success']);
    }

    public function test_nonzero_fraction_is_invalid_for_mismatch_detection(): void
    {
        $result = $this->analyze([$this->row(['amount' => '289000.01'])], 289000);

        $this->assertSame(0, $result['match_count']);
        $this->assertSame(0, $result['exact_match_count']);
        $this->assertTrue($result['amount_mismatch']);
        $this->assertFalse($result['webhook_success']);
    }

    public function test_duplicate_deposits_are_flagged_for_decimal_string_amounts(): void
    {
        $rows = [
            $this->row(['amount' => '289000.00', 'transaction_id' => 'tx-1']),
            $this->row(['amount' => '289000', 'transaction_id' => 'tx-2']),
        ];

        $result = $this->analyze($rows, 289000);

        $this->assertSame(2, $result['match_count']);
        $this->assertSame(2, $result['exact_match_count']);
        $this->assertTrue($result['duplicate_deposits']);
        $this->assertTrue($result['webhook_success']);
    }

    public function test_account_mismatch_is_flagged_without_counting_the_deposit(): void
    {
        $result = $this->analyze([$this->row(['amount' => '289000.00', 'account_number' => '9999999999'])], 289000);

        $this->assertTrue($result['account_mismatch']);
        $this->assertSame(0, $result['match_count']);
        $this->assertFalse($result['amount_mismatch']);
        $this->assertFalse($result['webhook_success']);
    }

    #[DataProvider('validAmounts')]
    public function test_integer_amount_accepts_supported_values(mixed $value, int $expected): void
    {
        $this->assertSame($expected, $this->integerAmount($value));
    }

    public static function validAmounts(): array
    {
        return [
            'zero' => [0, 0],
            'integer string' => ['289000', 289000],
            'integer zero padded' => ['000289000', 289000],
            'one zero fraction' => ['289000.0', 289000],
            'two zero fraction' => ['289000.00', 289000],
            'many zero fraction' => ['289000.000000', 289000],
            'zero string' => ['0.00', 0],
            'max 18 digits' => ['999999999999999999.00', 999999999999999999],
            'int value' => [42, 42],
            'whole float' => [12.0, 12],
        ];
    }

    #[DataProvider('invalidAmounts')]
    public function test_integer_amount_rejects_unsupported_values(mixed $value): void
    {
        $this->assertNull($this->integerAmount($value));
    }

    public static function invalidAmounts(): array
    {
        return [
            'negative int' => [-1],
            'negative string' => ['-289000'],
            'negative zero string' => ['-0'],
            'plus sign' => ['+289000'],
            'leading plus decimal' => ['+289000.00'],
            'negative decimal' => ['-289000.00'],
            'trailing whitespace' => ['289000.00 '],
            'leading whitespace' => [' 289000.00'],
            'internal whitespace' => ['289 000.00'],
            'nonzero fraction' => ['289000.01'],
            'small nonzero fraction' => ['289000.000000000000000001'],
            'two dots' => ['289000.00.00'],
            'bare trailing dot' => ['289000.'],
            'comma decimal' => ['289000,00'],
            'empty string' => [''],
            'dot only' => ['.00'],
            'junk suffix' => ['289000.00abc'],
            'junk prefix' => ['abc289000.00'],
            'scientific lowercase' => ['2.89e5'],
            'scientific uppercase' => ['2E5'],
            'negative exponent' => ['289000e0'],
            'hex string' => ['0x10'],
            '19 digits' => ['0000000000000000000'],
            '19 digit value' => ['9999999999999999999'],
            '19 digits with fraction' => ['9999999999999999999.00'],
            'non whole float' => [12.5],
            'negative float' => [-1.0],
            'nan float' => [NAN],
            'infinite float' => [INF],
            'null' => [null],
            'bool' => [true],
            'array' => [[]],
        ];
    }

    private function analyze(array $rows, int $expectedAmount, array $orderOverrides = [], array $paymentOverrides = []): array
    {
        $order = $this->order($orderOverrides);
        $payment = $this->payment($expectedAmount, $paymentOverrides);

        $method = new ReflectionMethod(CheckBankHubDelivery::class, 'analyze');

        return $method->invoke(app(CheckBankHubDelivery::class), $rows, $payment, $order);
    }

    private function integerAmount(mixed $value): ?int
    {
        $method = new ReflectionMethod(CheckBankHubDelivery::class, 'integerAmount');

        return $method->invoke(app(CheckBankHubDelivery::class), $value);
    }

    private function order(array $overrides = []): Order
    {
        return new Order(array_merge(['financial_status' => 'pending'], $overrides));
    }

    private function payment(int $expectedAmount, array $overrides = []): BankHubPayment
    {
        return new BankHubPayment(array_merge([
            'transfer_code' => 'BH-TEST-CODE',
            'account_xid' => 'XID-1',
            'account_number' => '0123456789',
            'amount_vnd' => $expectedAmount,
        ], $overrides));
    }

    private function row(array $overrides = []): array
    {
        return array_merge([
            'transfer_type' => 'credit',
            'payment_code' => 'BH-TEST-CODE',
            'bank_account_xid' => 'xid-1',
            'account_number' => '0123456789',
            'transaction_id' => 'tx-1',
            'amount' => '289000.00',
            'webhook_success' => '1',
        ], $overrides);
    }
}
