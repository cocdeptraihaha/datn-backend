<?php

namespace Tests\Feature;

use App\Models\BankHubConnection;
use App\Models\BankHubPayment;
use App\Models\Order;
use App\Models\Plan;
use App\Models\PlatformInvoice;
use App\Models\SaasTransaction;
use Illuminate\Support\Str;
use Tests\TenantApiTestCase;

class SaasBankHubSharedAccountIpnTest extends TenantApiTestCase
{
    private const PLATFORM_XID = '22222222-2222-4222-8222-222222222222';

    private const ACCOUNT_NUMBER = '0123456789';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.sepay_bank_hub' => [
                'enabled' => true,
                'simulation_enabled' => false,
                'client_id' => 'sandbox-id',
                'client_secret' => 'sandbox-secret',
                'ipn_key' => 'shared-ipn-key',
            ],
            'services.sepay_saas' => [
                'environment' => 'sandbox',
                'webhook_secret' => 'whsec-shared',
                'simulation_enabled' => false,
                'gateway' => 'sepay_sandbox',
            ],
            'platform.billing.bank_account_xid' => self::PLATFORM_XID,
            'platform.billing.vietqr' => [
                'base_url' => 'https://img.vietqr.io/image',
                'template' => 'compact2',
                'bank_bin' => '970422',
                'bank_name' => 'MBBank',
                'account_number' => self::ACCOUNT_NUMBER,
                'account_holder' => 'TENANTIFY SANDBOX',
            ],
        ]);
    }

    public function test_single_bh_order_reference_settles_order_even_when_platform_xid_and_account_match(): void
    {
        [$tenant] = $this->actingAsTenantRole('owner');
        $connection = $this->sharedConnection($tenant->id);
        $payment = $this->existingPayment($connection, 'ORD-SHARED-1');
        $invoice = $this->platformInvoice($tenant->id, 'INV-202612-SHR001', 240000);

        $this->notify([
            'transfer_type' => 'credit',
            'bank_account_xid' => self::PLATFORM_XID,
            'account_number' => self::ACCOUNT_NUMBER,
            'transaction_id' => 'shared-order-tx-1',
            'amount' => 240000,
            'currency' => 'VND',
            'content' => 'Thanh toan '.$payment->transfer_code,
        ]);

        $this->assertDatabaseHas('orders', ['id' => $payment->order_id, 'financial_status' => 'paid']);
        $this->assertSame('pending', $invoice->fresh()->status);
        $this->assertSame(0, SaasTransaction::query()->count());
    }

    public function test_mixed_references_settle_neither_and_invoice_requires_matching_platform_account(): void
    {
        [$tenant] = $this->actingAsTenantRole('owner');
        $connection = $this->sharedConnection($tenant->id);
        $payment = $this->existingPayment($connection, 'ORD-SHARED-2');
        $invoice = $this->platformInvoice($tenant->id, 'INV-202612-SHR002', 240000);
        $otherInvoice = $this->platformInvoice($tenant->id, 'INV-202612-SHR003', 240000);

        $this->notify([
            'transfer_type' => 'credit',
            'bank_account_xid' => self::PLATFORM_XID,
            'account_number' => self::ACCOUNT_NUMBER,
            'transaction_id' => 'shared-mixed-tx-1',
            'amount' => 240000,
            'currency' => 'VND',
            'content' => 'Thanh toan '.$payment->transfer_code.' '.$invoice->invoice_number,
        ]);

        $this->assertDatabaseHas('orders', ['id' => $payment->order_id, 'financial_status' => 'pending']);
        $this->assertNull($payment->fresh()->transaction_id);
        $this->assertSame('pending', $invoice->fresh()->status);
        $this->assertSame(0, SaasTransaction::query()->count());

        $this->notify([
            'transfer_type' => 'credit',
            'bank_account_xid' => self::PLATFORM_XID,
            'account_number' => '9999999999',
            'transaction_id' => 'shared-account-mismatch-tx-1',
            'amount' => 240000,
            'currency' => 'VND',
            'content' => 'Thanh toan '.$invoice->invoice_number,
        ]);
        $this->assertSame('pending', $invoice->fresh()->status);
        $this->assertSame(0, SaasTransaction::query()->count());

        $this->notify([
            'transfer_type' => 'credit',
            'bank_account_xid' => self::PLATFORM_XID,
            'account_number' => self::ACCOUNT_NUMBER,
            'transaction_id' => 'shared-ambiguous-tx-1',
            'amount' => 240000,
            'currency' => 'VND',
            'content' => 'Thanh toan '.$invoice->invoice_number.' va '.$otherInvoice->invoice_number,
        ]);
        $this->assertSame('pending', $invoice->fresh()->status);
        $this->assertSame('pending', $otherInvoice->fresh()->status);
        $this->assertSame(0, SaasTransaction::query()->count());

        $this->notify([
            'transfer_type' => 'credit',
            'bank_account_xid' => self::PLATFORM_XID,
            'account_number' => self::ACCOUNT_NUMBER,
            'transaction_id' => 'shared-invoice-tx-1',
            'amount' => '240000.00',
            'currency' => 'VND',
            'content' => 'Thanh toan '.$invoice->invoice_number,
        ]);
        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertSame('pending', $otherInvoice->fresh()->status);
        $this->assertDatabaseHas('orders', ['id' => $payment->order_id, 'financial_status' => 'pending']);
        $this->assertSame(1, SaasTransaction::query()->where('platform_invoice_id', $invoice->id)->count());
    }

    private function sharedConnection(string $tenantId): BankHubConnection
    {
        return BankHubConnection::create([
            'tenant_id' => $tenantId,
            'company_xid' => Str::uuid()->toString(),
            'account_xid' => self::PLATFORM_XID,
            'bank_bin' => '970422',
            'qr_status' => 'ready',
            'bank_name' => 'MBBank',
            'account_number' => self::ACCOUNT_NUMBER,
            'account_holder' => 'TENANTIFY SANDBOX',
            'accounts_checked_at' => now(),
        ]);
    }

    private function existingPayment(BankHubConnection $connection, string $orderNumber): BankHubPayment
    {
        $order = Order::create([
            'order_number' => $orderNumber,
            'customer_name' => 'Shared Account Customer',
            'customer_phone' => '0901234567',
            'shipping_address' => ['address' => '1 Test Street'],
            'payment_method' => 'banking',
            'subtotal' => 240000,
            'grand_total' => 240000,
        ]);

        return $order->bankHubPayment()->create([
            'transfer_code' => 'BH'.$connection->id.'X'.strtoupper(substr(hash('sha256', $orderNumber), 0, 16)),
            'token_hash' => hash('sha256', Str::random(48)),
            'account_xid' => $connection->account_xid,
            'bank_bin' => $connection->bank_bin,
            'bank_name' => $connection->bank_name,
            'account_number' => $connection->account_number,
            'account_holder' => $connection->account_holder,
            'amount_vnd' => 240000,
        ]);
    }

    private function platformInvoice(string $tenantId, string $number, int $amount): PlatformInvoice
    {
        $plan = Plan::query()->firstOrCreate(
            ['slug' => 'shared-plan'],
            [
                'name' => 'Shared Plan',
                'price' => $amount,
                'interval' => 'month',
                'is_active' => true,
            ],
        );

        return PlatformInvoice::create([
            'tenant_id' => $tenantId,
            'plan_id' => $plan->id,
            'invoice_number' => $number,
            'kind' => 'manual',
            'subtotal' => $amount,
            'discount_amount' => 0,
            'amount' => $amount,
            'currency' => 'VND',
            'environment' => 'sandbox',
            'status' => 'pending',
            'expires_at' => now()->addDays(7),
        ]);
    }

    private function notify(array $transaction): void
    {
        $this->postJson($this->adminUrl('webhooks/sepay-bank-hub'), $transaction, [
            'Authorization' => 'Apikey shared-ipn-key',
        ])->assertOk()->assertExactJson(['success' => true]);
    }
}
