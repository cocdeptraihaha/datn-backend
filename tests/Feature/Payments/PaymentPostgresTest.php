<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Exceptions\CheckoutException;
use App\Http\Controllers\Api\BankHubIpnController;
use App\Http\Controllers\Api\Tenant\PaymentNoticeController;
use App\Models\BankHubConnection;
use App\Models\BankHubPayment;
use App\Models\Customer;
use App\Models\Discount;
use App\Models\DiscountRedemption;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\PaymentEvent;
use App\Models\PaymentNotice;
use App\Models\PaymentNotification;
use App\Models\PaymentReconciliation;
use App\Models\PaymentReconciliationAudit;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Tenant;
use App\Services\Orders\BankHubPaymentExpiryService;
use App\Services\Orders\OrderRefundService;
use App\Services\Payment\BankHubService;
use App\Tenancy\DatabaseTenancyBootstrapper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use RuntimeException;
use Stancl\Tenancy\Jobs\CreateDatabase;
use Tests\TestCase;
use Throwable;

class PaymentPostgresTest extends TestCase
{
    private const EXPIRY_ORDER_ID = 880001;

    private const REFUND_ORDER_ID = 880002;

    private const IPN_ORDER_ID = 880003;

    private ?string $connection = null;

    /** @var array<int, string> */
    private array $tenantSchemas = [];

    private bool $booted = false;

    /** @var array<string, mixed>|null */
    private ?array $originalConfig = null;

    protected function setUp(): void
    {
        if ($this->envValue('PAYMENT_PG_TEST') !== '1') {
            $this->markTestSkipped('Opt-in isolated payment PostgreSQL test: set PAYMENT_PG_TEST=1 with a disposable datn_payment_test* database.');
        }
        parent::setUp();
        $this->booted = true;
        if (! app()->environment('testing')) {
            throw new RuntimeException('PaymentPostgresTest only runs with APP_ENV=testing.');
        }
        if (! extension_loaded('pdo_pgsql')) {
            throw new RuntimeException('PaymentPostgresTest requires the pdo_pgsql extension.');
        }
        $host = $this->envValue('PAYMENT_PG_HOST') ?? '127.0.0.1';
        $port = (int) ($this->envValue('PAYMENT_PG_PORT') ?? '5432');
        $database = $this->envValue('PAYMENT_PG_DATABASE') ?? '';
        if (! in_array($host, ['127.0.0.1', 'localhost'], true)) {
            throw new RuntimeException('PaymentPostgresTest only connects to loopback PostgreSQL.');
        }
        if (preg_match('/^datn_payment_test(_[a-z0-9]+)?$/', $database) !== 1 || $database === 'postgres') {
            throw new RuntimeException('PaymentPostgresTest requires a disposable datn_payment_test* database.');
        }
        $this->originalConfig = [
            'database' => config('database'), 'tenancy' => config('tenancy'), 'cache.default' => config('cache.default'),
            'queue' => config('queue'), 'mail.default' => config('mail.default'), 'session.driver' => config('session.driver'),
            'broadcasting.default' => config('broadcasting.default'), 'services.sepay_bank_hub' => config('services.sepay_bank_hub'),
            'payment_expiry' => config('payment_expiry'),
        ];
        $this->connection = 'payment_pg_test_'.bin2hex(random_bytes(4));
        config([
            'database.connections.'.$this->connection => [
                'driver' => 'pgsql', 'url' => null, 'host' => $host, 'port' => $port, 'database' => $database,
                'username' => $this->envValue('PAYMENT_PG_USERNAME') ?? 'postgres', 'password' => $this->envValue('PAYMENT_PG_PASSWORD') ?? '',
                'charset' => 'utf8', 'prefix' => '', 'prefix_indexes' => true, 'search_path' => 'public',
                'sslmode' => $this->envValue('PAYMENT_PG_SSLMODE') ?? 'disable', 'options' => [],
            ],
            'database.default' => $this->connection,
            'tenancy.database.central_connection' => $this->connection, 'tenancy.database.template_tenant_connection' => $this->connection,
            'tenancy.database.prefix' => 'tenant', 'tenancy.database.suffix' => '', 'tenancy.database.schema_check' => 'never',
            'tenancy.root_domain' => 'localhost', 'tenancy.platform_domain' => 'platform.localhost',
            'tenancy.central_domains' => ['localhost', 'platform.localhost', '127.0.0.1'], 'tenancy.bootstrappers' => [DatabaseTenancyBootstrapper::class],
            'cache.default' => 'array', 'queue.default' => 'sync', 'mail.default' => 'array', 'session.driver' => 'array', 'broadcasting.default' => 'null',
            'services.sepay_bank_hub' => ['enabled' => true, 'simulation_enabled' => false, 'client_id' => 'payment-pg-client', 'client_secret' => 'payment-pg-secret', 'ipn_key' => 'payment-pg-ipn-key'],
            'payment_expiry.bank_hub_ttl_minutes' => 15,
        ]);
        DB::purge($this->connection);
        DB::setDefaultConnection($this->connection);
        $conn = DB::connection($this->connection);
        if ((string) $conn->selectOne('SELECT current_database() AS db')->db !== $database) {
            throw new RuntimeException('Unexpected PostgreSQL database connection.');
        }
        if ($conn->selectOne("SELECT 1 AS present FROM pg_extension WHERE extname = 'vector'") === null) {
            throw new RuntimeException('pgvector extension must be installed in the disposable test database before tests run.');
        }
        $this->artisanOrFail('migrate:fresh', ['--database' => $this->connection, '--force' => true], 'Central fresh migration');
    }

    protected function tearDown(): void
    {
        if (! $this->booted) {
            return;
        }
        $errors = [];
        $run = function (string $label, callable $callback) use (&$errors): void {
            try {
                $callback();
            } catch (Throwable $exception) {
                $errors[] = $label.': '.$exception->getMessage();
            }
        };
        $run('tenancy cleanup', function (): void {
            if (app()->bound('tenancy') && tenancy()->initialized) {
                tenancy()->end();
            }
            DB::purge('tenant');
            if ($this->connection !== null) {
                $conn = DB::connection($this->connection);
                foreach ($this->tenantSchemas as $schema) {
                    if (preg_match('/^tenant[a-z0-9_]+$/', $schema) !== 1) {
                        throw new RuntimeException('Refusing to drop an unexpected tenant schema name.');
                    }
                    $conn->statement('DROP SCHEMA IF EXISTS "'.$schema.'" CASCADE');
                }
            }
        });
        $run('restore config', function (): void {
            DB::purge('tenant');
            if ($this->connection !== null) {
                DB::purge($this->connection);
            }
            if ($this->originalConfig !== null) {
                $snapshot = $this->originalConfig;
                $this->originalConfig = null;
                config($snapshot);
                try {
                    DB::setDefaultConnection((string) config('database.default'));
                } catch (Throwable) {
                }
            }
        });
        $this->connection = null;
        $this->tenantSchemas = [];
        $this->booted = false;
        parent::tearDown();
        if ($errors !== []) {
            throw new RuntimeException('PaymentPostgresTest cleanup failed: '.implode('; ', $errors));
        }
    }

    public function test_fresh_migrations_cover_payment_tables_on_two_real_tenant_schemas(): void
    {
        $tenantA = $this->createTenant('paymenta', 'paymenta.localhost');
        $tenantB = $this->createTenant('paymentb', 'paymentb.localhost');
        $this->assertNotSame($tenantA->database()->getName(), $tenantB->database()->getName());
        $this->assertSame(0, PaymentNotification::query()->count());
        $this->assertSame(1, (int) DB::connection($this->connection)->selectOne(
            "SELECT COUNT(*) AS total FROM information_schema.tables WHERE table_schema = 'public' AND table_name = 'payment_notifications'"
        )->total);
        foreach ([$tenantA, $tenantB] as $tenant) {
            $tenant->run(function () use ($tenant): void {
                $this->assertSame($tenant->database()->getName(), DB::selectOne('SELECT current_schema() AS schema')->schema);
                $this->assertColumns('bank_hub_payments', ['expires_at', 'simulation_requested_at', 'simulation_state', 'simulation_reference', 'token_nonce']);
                $this->assertColumns('invoices', ['kind', 'snapshot', 'issued_at', 'issued_by', 'voided_at', 'voided_by', 'void_reason']);
                $this->assertColumns('orders', ['vnpay_transaction_id', 'vnpay_response_code', 'vnpay_paid_at', 'cod_collected_dong', 'cod_remitted_dong']);
                $this->assertColumns('payment_reconciliations', ['assignee_id', 'reason', 'resolved_at', 'resolved_by']);
                $this->assertColumns('payment_reconciliation_audits', ['payment_reconciliation_id', 'action', 'from_status', 'to_status', 'to_assignee_id']);
                $this->assertColumns('order_refunds', ['order_id', 'return_id', 'amount_dong', 'status', 'is_sandbox', 'confirmed_at', 'proof_note']);
                $this->assertColumns('payment_notices', ['order_id', 'order_number', 'customer_id', 'recipient_type', 'event', 'reference', 'amount_dong']);
                $this->assertColumns('cod_settlements', ['reference', 'expected_dong', 'received_dong', 'difference_dong', 'status']);
                $this->assertColumns('cod_settlement_items', ['cod_settlement_id', 'order_id', 'expected_dong', 'matched_dong', 'difference_dong', 'status']);
                $this->assertSame(1, (int) DB::table('invoice_number_sequences')->where('name', 'invoice')->count());
                $reconciliation = PaymentReconciliation::create([
                    'order_id' => null, 'source' => 'bank_hub_ipn', 'issue' => 'underpaid', 'transaction_id' => 'MIG-'.$tenant->id,
                    'expected_dong' => 100, 'received_dong' => 90, 'status' => PaymentReconciliation::OPEN, 'assignee_id' => 7, 'reason' => 'Assigned for review',
                ]);
                PaymentReconciliationAudit::create([
                    'payment_reconciliation_id' => $reconciliation->id, 'actor_id' => 7, 'action' => 'assigned', 'to_assignee_id' => 7, 'reason' => 'Assigned for review',
                ]);
                $this->assertSame(1, $reconciliation->audits()->count());
            });
        }
    }

    public function test_same_order_id_expiry_refunds_ipn_notices_invoices_and_reconciliation_are_isolated(): void
    {
        $tenantA = $this->createTenant('paymentflowa', 'paymentflowa.localhost');
        $tenantB = $this->createTenant('paymentflowb', 'paymentflowb.localhost');
        $scenarioA = $this->seedScenario($tenantA);
        $scenarioB = $this->seedScenario($tenantB);
        $this->assertNotSame($scenarioA['transfer_code'], $scenarioB['transfer_code']);

        $tenantA->run(function (): void {
            $this->assertSame(1, app(BankHubPaymentExpiryService::class)->expireDue());
            $this->assertSame(0, app(BankHubPaymentExpiryService::class)->expireDue());
            $this->assertSame('cancelled', Order::query()->findOrFail(self::EXPIRY_ORDER_ID)->status);
            $this->assertSame(0, DiscountRedemption::query()->where('order_id', self::EXPIRY_ORDER_ID)->count());
            $this->assertSame(7, (int) ProductVariant::query()->where('sku', 'PG-EXP-VAR')->value('stock_quantity'));
        });
        $tenantB->run(function (): void {
            $this->assertSame('open', Order::query()->findOrFail(self::EXPIRY_ORDER_ID)->status);
            $this->assertSame(1, DiscountRedemption::query()->where('order_id', self::EXPIRY_ORDER_ID)->count());
            $this->assertSame(5, (int) ProductVariant::query()->where('sku', 'PG-EXP-VAR')->value('stock_quantity'));
            $this->assertSame(1, app(BankHubPaymentExpiryService::class)->expireDue());
            $this->assertSame('cancelled', Order::query()->findOrFail(self::EXPIRY_ORDER_ID)->status);
        });

        $refundIdA = $tenantA->run(function (): int {
            $service = app(OrderRefundService::class);
            $refund = $service->requestRefund(self::REFUND_ORDER_ID, 7, 150000, 'Hoàn một phần A');
            $this->assertTrue($refund->is_sandbox);
            $service->approve($refund->id, 7);
            $confirmed = $service->confirm($refund->id, 7, 'RF-PG-A', 'Chứng từ A');
            $blocked = null;
            try {
                $service->requestRefund(self::REFUND_ORDER_ID, 7, 50001, 'Vượt số đã thu');
            } catch (CheckoutException $exception) {
                $blocked = $exception->reason;
            }
            $this->assertSame('refund_exceeds_paid', $blocked);
            $this->assertSame('confirmed', $confirmed->status);
            $this->assertSame(3, PaymentEvent::query()->where('order_id', self::REFUND_ORDER_ID)->count());
            $notice = PaymentNotice::query()->where('order_id', self::REFUND_ORDER_ID)->where('recipient_type', 'shop')->where('event', 'refunded')->firstOrFail();
            $this->assertSame(150000, (int) $notice->amount_dong);

            return $confirmed->id;
        });
        $refundIdB = $tenantB->run(function (): int {
            $service = app(OrderRefundService::class);
            $refund = $service->requestRefund(self::REFUND_ORDER_ID, 9, 180000, 'Hoàn một phần B');
            $service->approve($refund->id, 9);
            $confirmed = $service->confirm($refund->id, 9, 'RF-PG-B', 'Chứng từ B');
            $this->assertSame(180000, (int) $confirmed->amount_dong);
            $notice = PaymentNotice::query()->where('order_id', self::REFUND_ORDER_ID)->where('recipient_type', 'shop')->where('event', 'refunded')->firstOrFail();
            $this->assertSame(180000, (int) $notice->amount_dong);
            $this->assertSame(1, OrderRefund::query()->where('order_id', self::REFUND_ORDER_ID)->count());

            return $confirmed->id;
        });
        $this->assertSame($refundIdA, $refundIdB);
        $tenantA->run(fn () => $this->assertSame(150000, (int) OrderRefund::query()->findOrFail($refundIdA)->amount_dong));
        $tenantB->run(fn () => $this->assertSame(180000, (int) OrderRefund::query()->findOrFail($refundIdB)->amount_dong));

        $this->postIpn('TX-PG-A', $scenarioA, 240000);
        $tenantA->run(function () use ($scenarioA): void {
            $this->assertSame('Thanh toan '.$scenarioA['transfer_code'], $this->currentTenantIpnMemo());
            $this->assertSame('paid', Order::query()->findOrFail(self::IPN_ORDER_ID)->financial_status);
            $this->assertSame('TX-PG-A', BankHubPayment::query()->findOrFail(self::IPN_ORDER_ID)->transaction_id);
            $this->assertSame(1, PaymentEvent::query()->where('order_id', self::IPN_ORDER_ID)->where('event_type', PaymentEvent::BANK_IPN_MATCHED)->count());
            $this->assertSame(2, PaymentNotice::query()->where('order_id', self::IPN_ORDER_ID)->where('event', 'paid')->count());
        });
        $tenantB->run(function (): void {
            $this->assertNull($this->currentTenantIpnMemo());
            $this->assertSame('pending', Order::query()->findOrFail(self::IPN_ORDER_ID)->financial_status);
            $this->assertSame(0, PaymentNotice::query()->where('order_id', self::IPN_ORDER_ID)->count());
        });
        $centralA = PaymentNotification::query()->where('transaction_id', 'TX-PG-A')->firstOrFail();
        $this->assertSame('processed', $centralA->issue);
        $this->assertSame($tenantA->id, $centralA->tenant_id);
        $this->assertSame(self::IPN_ORDER_ID, (int) $centralA->order_id);
        $this->assertSame(240000, (int) $centralA->received_dong);

        $this->postIpn('TX-PG-A', $scenarioA, 240000);
        $tenantA->run(function (): void {
            $this->assertSame(1, PaymentReconciliation::query()->where('transaction_id', 'TX-PG-A')->where('issue', 'duplicate')->count());
            $this->assertSame('paid', Order::query()->findOrFail(self::IPN_ORDER_ID)->financial_status);
            $this->assertSame(1, PaymentEvent::query()->where('order_id', self::IPN_ORDER_ID)->count());
            $this->assertSame(2, PaymentNotice::query()->where('order_id', self::IPN_ORDER_ID)->count());
        });
        $tenantB->run(function (): void {
            $this->assertSame(0, PaymentReconciliation::query()->where('transaction_id', 'TX-PG-A')->count());
            $this->assertSame('pending', Order::query()->findOrFail(self::IPN_ORDER_ID)->financial_status);
        });

        $this->postIpn('TX-PG-B', $scenarioB, 240000);
        $tenantB->run(function () use ($scenarioB): void {
            $this->assertSame('Thanh toan '.$scenarioB['transfer_code'], $this->currentTenantIpnMemo());
            $this->assertSame('paid', Order::query()->findOrFail(self::IPN_ORDER_ID)->financial_status);
            $this->assertSame(2, PaymentNotice::query()->where('order_id', self::IPN_ORDER_ID)->where('event', 'paid')->count());
            $this->assertSame(0, PaymentReconciliation::query()->count());
        });
        $centralB = PaymentNotification::query()->where('transaction_id', 'TX-PG-B')->firstOrFail();
        $this->assertSame($tenantB->id, $centralB->tenant_id);
        $this->assertSame('processed', $centralB->issue);
        $this->assertSame(2, PaymentNotification::query()->count());

        foreach ([[$tenantA, 240000], [$tenantB, 250000]] as [$tenant, $amount]) {
            $tenant->run(function () use ($amount): void {
                Invoice::create([
                    'order_id' => self::IPN_ORDER_ID, 'invoice_number' => 'INV-PG-SAME', 'total_amount' => $amount, 'vat_amount' => 0,
                    'status' => 'issued', 'kind' => 'slip', 'snapshot' => ['order_number' => 'ORD-PG-IPN', 'grand_total' => $amount],
                    'issued_at' => now(), 'issued_by' => 7,
                ]);
                $this->assertSame(1, Invoice::query()->where('order_id', self::IPN_ORDER_ID)->count());
            });
        }
    }

    private function seedScenario(Tenant $tenant): array
    {
        $connection = BankHubConnection::create([
            'tenant_id' => $tenant->id, 'company_xid' => Str::uuid()->toString(), 'account_xid' => Str::uuid()->toString(),
            'bank_bin' => '970422', 'bank_name' => 'MBBank', 'account_number' => '0123456789', 'account_holder' => 'NGUYEN VAN A', 'accounts_checked_at' => now(), 'qr_status' => 'ready',
        ]);
        $transferCode = 'BH'.$connection->id.'X'.strtoupper(substr(hash('sha256', $tenant->id), 0, 16));
        $tenant->run(function () use ($connection, $transferCode): void {
            $customer = Customer::create(['name' => 'Khách PG', 'phone' => '0900000001']);
            $product = Product::create(['name' => 'Sản phẩm PG', 'slug' => 'pg-product', 'base_price' => 120000, 'is_active' => true]);
            $variant = ProductVariant::create(['product_id' => $product->id, 'sku' => 'PG-EXP-VAR', 'price' => 120000, 'stock_quantity' => 5, 'is_active' => true]);
            $discount = Discount::create(['code' => 'PG-EXPIRE', 'type' => 'percentage', 'value' => '10.00', 'usage_limit' => 1]);
            $expiry = new Order([
                'order_number' => 'ORD-PG-EXP', 'customer_id' => $customer->id, 'customer_name' => 'Khách PG', 'customer_phone' => '0900000001',
                'payment_method' => 'banking', 'subtotal' => 120000, 'grand_total' => 120000, 'shipping_address' => ['address' => '1 PG Street'],
            ]);
            $expiry->id = self::EXPIRY_ORDER_ID;
            $expiry->save();
            $expiry->items()->create([
                'variant_id' => $variant->id, 'product_name' => 'Sản phẩm PG', 'sku' => 'PG-EXP-VAR', 'price' => 120000, 'quantity' => 2, 'total' => 240000,
            ]);
            DiscountRedemption::create([
                'discount_id' => $discount->id, 'order_id' => $expiry->id, 'code' => 'PG-EXPIRE', 'type' => 'percentage', 'value' => '10.00', 'amount_dong' => 12000,
            ]);
            BankHubPayment::create([
                'order_id' => $expiry->id, 'transfer_code' => 'PG-EXPIRY-SAME-1', 'token_hash' => hash('sha256', 'pg-expiry'),
                'account_xid' => '11111111-1111-4111-8111-111111111111', 'bank_bin' => '970422', 'bank_name' => 'MBBank',
                'account_number' => '0123456789', 'account_holder' => 'NGUYEN VAN A', 'amount_vnd' => 120000, 'expires_at' => now()->subMinute(),
            ]);
            $refund = new Order([
                'order_number' => 'ORD-PG-REF', 'customer_id' => $customer->id, 'customer_name' => 'Khách PG', 'customer_phone' => '0900000001',
                'status' => 'completed', 'fulfillment_status' => 'delivered', 'financial_status' => 'paid', 'payment_method' => 'banking',
                'subtotal' => 200000, 'grand_total' => 200000, 'shipping_address' => ['address' => '1 PG Street'],
            ]);
            $refund->id = self::REFUND_ORDER_ID;
            $refund->save();
            BankHubPayment::create([
                'order_id' => $refund->id, 'transfer_code' => 'PG-REFUND-SAME-1', 'token_hash' => hash('sha256', 'pg-refund'),
                'account_xid' => '22222222-2222-4222-8222-222222222222', 'bank_bin' => '970422', 'bank_name' => 'MBBank',
                'account_number' => '0123456789', 'account_holder' => 'NGUYEN VAN A', 'amount_vnd' => 200000,
                'transaction_id' => 'PG-PAID-REF-SAME', 'paid_at' => now(),
            ]);
            $ipn = new Order([
                'order_number' => 'ORD-PG-IPN', 'customer_id' => $customer->id, 'customer_name' => 'Khách PG', 'customer_phone' => '0900000001',
                'payment_method' => 'banking', 'subtotal' => 240000, 'grand_total' => 240000, 'shipping_address' => ['address' => '1 PG Street'],
            ]);
            $ipn->id = self::IPN_ORDER_ID;
            $ipn->save();
            BankHubPayment::create([
                'order_id' => $ipn->id, 'transfer_code' => $transferCode, 'token_hash' => hash('sha256', 'pg-ipn'),
                'account_xid' => $connection->account_xid, 'bank_bin' => '970422', 'bank_name' => 'MBBank',
                'account_number' => $connection->account_number, 'account_holder' => 'NGUYEN VAN A', 'amount_vnd' => 240000, 'expires_at' => now()->addMinutes(15),
            ]);
        });

        return ['account_xid' => (string) $connection->account_xid, 'account_number' => (string) $connection->account_number, 'transfer_code' => $transferCode];
    }

    private function currentTenantIpnMemo(): ?string
    {
        $request = Request::create('/api/admin/payment-notices', 'GET', [
            'event' => 'paid',
            'order_id' => self::IPN_ORDER_ID,
        ]);
        $response = app(PaymentNoticeController::class)->index($request, app(BankHubService::class));
        $this->assertSame(200, $response->getStatusCode());

        return $response->getData(true)['data'][0]['payment_content'] ?? null;
    }

    private function postIpn(string $transactionId, array $scenario, int $amount): void
    {
        $request = Request::create('/api/webhooks/sepay-bank-hub', 'POST', [
            'transfer_type' => 'credit', 'transaction_id' => $transactionId, 'bank_account_xid' => $scenario['account_xid'],
            'account_number' => $scenario['account_number'], 'amount' => $amount, 'content' => 'Thanh toan '.$scenario['transfer_code'],
        ]);
        $request->headers->set('Authorization', 'Apikey payment-pg-ipn-key');
        $response = app(BankHubIpnController::class)->__invoke($request);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['success' => true], $response->getData(true));
    }

    private function createTenant(string $id, string $domain): Tenant
    {
        $tenant = Event::fakeFor(fn () => Tenant::create(['id' => $id, 'status' => 'active']));
        app()->call([new CreateDatabase($tenant), 'handle']);
        $tenant->domains()->create(['domain' => $domain]);
        $this->tenantSchemas[] = $tenant->database()->getName();
        $this->artisanOrFail('tenants:migrate', ['--tenants' => [$tenant->id]], 'Tenant migration for '.$id);

        return $tenant->fresh();
    }

    private function assertColumns(string $table, array $expected): void
    {
        $columns = collect(DB::select(
            'SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ?', [$table],
        ))->pluck('column_name')->all();
        foreach ($expected as $column) {
            $this->assertContains($column, $columns, "{$table}.{$column} is missing in tenant schema.");
        }
    }

    private function artisanOrFail(string $command, array $parameters, string $context): void
    {
        try {
            $exitCode = Artisan::call($command, $parameters);
        } catch (Throwable $exception) {
            throw new RuntimeException($context.' threw: '.$exception->getMessage(), 0, $exception);
        }
        if ($exitCode !== 0) {
            throw new RuntimeException($context.' failed (exit '.$exitCode.'): '.trim(Artisan::output()));
        }
    }

    private function envValue(string $name): ?string
    {
        foreach ([$_ENV, $_SERVER] as $source) {
            if (isset($source[$name]) && is_string($source[$name]) && $source[$name] !== '') {
                return $source[$name];
            }
        }
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
