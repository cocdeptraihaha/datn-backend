<?php

namespace Tests\Feature;

use App\Models\CustomerAccount;
use App\Models\Plan;
use App\Models\PlatformInvoice;
use App\Models\StaffInvitation;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use App\Support\StaffPermissionCatalog;
use Database\Seeders\FullDemoPlatformSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class FullDemoPlatformSeederTest extends TestCase
{
    private string $directory;

    private string $password;

    private array $originalConfig;

    private object $scenarioSeeder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/datn-demo-'.Str::lower(Str::random(10));
        $this->password = 'Demo-'.Str::random(24);

        $this->originalConfig = [
            'default' => config('database.default'),
            'central' => config('tenancy.database.central_connection'),
            'template' => config('tenancy.database.template_tenant_connection'),
            'prefix' => config('tenancy.database.prefix'),
            'suffix' => config('tenancy.database.suffix'),
            'mail' => config('mail.default'),
            'demo_central' => config('database.connections.demo_central'),
            'demo_tenant_template' => config('database.connections.demo_tenant_template'),
        ];

        $this->scenarioSeeder = new class
        {
            public array $calls = [];

            public function seedProfile(string $profile, array $customerAccountIds): array
            {
                $this->calls[$profile] = $customerAccountIds;

                foreach ($customerAccountIds as $accountId) {
                    $account = CustomerAccount::query()->findOrFail($accountId);

                    DB::table('customers')->updateOrInsert(
                        ['customer_account_id' => $account->id],
                        [
                            'name' => $account->name,
                            'email' => $account->email,
                            'phone' => null,
                            'loyalty_points' => 0,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ],
                    );
                }

                return ['profile' => $profile, 'customers' => count($customerAccountIds)];
            }
        };

        $this->app->instance('Database\\Seeders\\FullDemoTenantSeeder', $this->scenarioSeeder);
    }

    protected function tearDown(): void
    {
        if (tenancy()->initialized) {
            tenancy()->end();
        }

        foreach (['tenant', 'demo_central', 'demo_tenant_template'] as $connection) {
            DB::purge($connection);
        }

        config([
            'database.default' => $this->originalConfig['default'],
            'tenancy.database.central_connection' => $this->originalConfig['central'],
            'tenancy.database.template_tenant_connection' => $this->originalConfig['template'],
            'tenancy.database.prefix' => $this->originalConfig['prefix'],
            'tenancy.database.suffix' => $this->originalConfig['suffix'],
            'mail.default' => $this->originalConfig['mail'],
            'database.connections.demo_central' => $this->originalConfig['demo_central'],
            'database.connections.demo_tenant_template' => $this->originalConfig['demo_tenant_template'],
        ]);

        DB::setDefaultConnection($this->originalConfig['default']);

        if (is_dir($this->directory)) {
            File::deleteDirectory($this->directory);
        }

        parent::tearDown();
    }

    public function test_it_provisions_an_isolated_platform_with_two_tenant_mappings_and_authorization_fixtures(): void
    {
        $this->assertSame(0, $this->seedDemo($this->password), Artisan::output());

        $this->assertFileExists($this->directory.'/central.sqlite');
        $this->assertFileExists($this->directory.'/tenant-bep-nha.sqlite');
        $this->assertFileExists($this->directory.'/tenant-goc-so.sqlite');
        $this->assertFileExists($this->directory.'/.datn-demo-platform.json');

        $tenants = Tenant::query()->whereIn('id', FullDemoPlatformSeeder::PROFILES)->get()->keyBy('id');

        $this->assertCount(2, $tenants);
        $this->assertSame('active', $tenants['bep-nha']->status);
        $this->assertSame('Bếp Nhà', $tenants['bep-nha']->store_name);
        $this->assertSame('Góc Số', $tenants['goc-so']->store_name);

        $this->assertEqualsCanonicalizing(
            ['bep-nha.localhost', 'goc-so.localhost'],
            DB::connection('demo_central')
                ->table('domains')
                ->whereIn('tenant_id', FullDemoPlatformSeeder::PROFILES)
                ->pluck('domain')
                ->all(),
        );

        $this->assertSame(3, Plan::query()->where('slug', 'like', 'demo-%')->count());

        $superAdmin = User::query()->where('email', FullDemoPlatformSeeder::SUPER_ADMIN_EMAIL)->firstOrFail();
        $this->assertTrue($superAdmin->is_super_admin);

        $this->assertMembershipRoles('multi.shop@demo.example.invalid', [
            'bep-nha' => 'owner',
            'goc-so' => 'admin',
        ]);

        $noShopId = User::query()->where('email', 'no.shop@demo.example.invalid')->value('id');
        $this->assertSame(0, UserTenant::query()->where('user_id', $noShopId)->count());

        $catalogMembership = UserTenant::query()
            ->where('user_id', User::query()->where('email', 'catalog.bep-nha@demo.example.invalid')->value('id'))
            ->firstOrFail();
        $this->assertSame(
            StaffPermissionCatalog::permissionsForGroups(['catalog']),
            $catalogMembership->effectivePermissions(),
        );

        $ordersMembership = UserTenant::query()
            ->where('user_id', User::query()->where('email', 'orders.goc-so@demo.example.invalid')->value('id'))
            ->firstOrFail();
        $this->assertSame(
            StaffPermissionCatalog::permissionsForGroups(['orders']),
            $ordersMembership->effectivePermissions(),
        );

        $pending = StaffInvitation::query()
            ->where('email', 'pending.staff.bep-nha@demo.example.invalid')
            ->firstOrFail();
        $revoked = StaffInvitation::query()
            ->where('email', 'revoked.staff.goc-so@demo.example.invalid')
            ->firstOrFail();

        $this->assertTrue($pending->isOutstanding());
        $this->assertFalse($revoked->isOutstanding());
        $this->assertNotNull($revoked->revoked_at);

        $this->assertSame(24, CustomerAccount::query()->count());
        $this->assertSame(0, CustomerAccount::query()->where('email', 'not like', '%@example.invalid')->count());

        $this->assertTrue(Subscription::query()->where('status', 'active')->exists());
        $this->assertTrue(Subscription::query()->where('status', 'trialing')->exists());
        $this->assertEqualsCanonicalizing(
            ['failed', 'paid', 'pending'],
            PlatformInvoice::query()->pluck('status')->unique()->sort()->values()->all(),
        );

        foreach (FullDemoPlatformSeeder::PROFILES as $profile) {
            tenancy()->initialize($tenants[$profile]);

            try {
                $this->assertSame(12, DB::table('customers')->count());
                $this->assertSame(0, DB::table('customers')->whereNull('customer_account_id')->count());
                $this->assertEqualsCanonicalizing(
                    array_values($this->scenarioSeeder->calls[$profile]),
                    array_map('intval', DB::table('customers')->pluck('customer_account_id')->all()),
                );
            } finally {
                tenancy()->end();
            }
        }
    }

    public function test_it_is_idempotent_and_runs_the_real_customer_otp_flow_through_the_array_mailer(): void
    {
        $this->assertSame(0, $this->seedDemo($this->password), Artisan::output());
        $this->assertFileExists($this->directory.'/.datn-demo-platform.json');
        $snapshot = $this->centralCounts();

        $this->assertSame(0, $this->seedDemo($this->password), Artisan::output());
        $this->assertSame($snapshot, $this->centralCounts());
        $this->assertCount(12, $this->scenarioSeeder->calls['bep-nha']);

        $transport = Mail::mailer('array')->getSymfonyTransport();
        $before = $transport->messages()->count();

        $this->post('http://bep-nha.localhost/api/customer/otp/request', [
            'email' => 'tran-ngoc-han@example.invalid',
        ])->assertOk();

        $messages = $transport->messages();
        $this->assertSame($before + 1, $messages->count());

        $original = $messages->last()->getOriginalMessage();
        $body = (string) ($original->getHtmlBody() ?? $original->getTextBody());

        $this->assertSame(1, preg_match('/>\s*(\d{6})\s*<\/p>/', $body, $matches));

        $this->post('http://bep-nha.localhost/api/customer/otp/verify', [
            'email' => 'tran-ngoc-han@example.invalid',
            'code' => $matches[1],
        ])->assertOk()->assertJsonStructure(['token', 'account', 'customer']);

        $this->assertSame(
            1,
            DB::connection('demo_central')->table('customer_email_otps')->whereNotNull('used_at')->count(),
        );
    }

    public function test_it_fails_closed_for_production_non_sqlite_invalid_passwords_and_unmarked_sqlite_files(): void
    {
        $originalDefault = config('database.default');

        config(['database.default' => 'mysql']);
        $this->assertSame(1, $this->seedDemo($this->password));
        $this->assertDirectoryDoesNotExist($this->directory);
        config(['database.default' => $originalDefault]);

        $originalEnvironment = $this->app['env'];
        $this->app['env'] = 'production';
        $this->assertSame(1, $this->seedDemo($this->password));
        $this->assertDirectoryDoesNotExist($this->directory);
        $this->app['env'] = $originalEnvironment;

        $this->assertSame(1, $this->seedDemo('short'));
        $this->assertDirectoryDoesNotExist($this->directory);

        $this->assertSame(1, $this->seedDemo('', ['--no-interaction' => true]));
        $this->assertDirectoryDoesNotExist($this->directory);

        $unmarkedCentral = $this->directory.'-central';
        $unmarkedTenant = $this->directory.'-tenant';
        $foreignMarker = $this->directory.'-marker';

        try {
            File::ensureDirectoryExists($unmarkedCentral);
            File::put($unmarkedCentral.'/central.sqlite', 'not a demo database');

            $this->assertSame(1, $this->seedDemo($this->password, [], $unmarkedCentral));
            $this->assertSame('not a demo database', File::get($unmarkedCentral.'/central.sqlite'));
            $this->assertFileDoesNotExist($unmarkedCentral.'/.datn-demo-platform.json');
            $this->assertFileDoesNotExist($unmarkedCentral.'/tenant-bep-nha.sqlite');

            File::ensureDirectoryExists($unmarkedTenant);
            File::put($unmarkedTenant.'/tenant-bep-nha.sqlite', 'foreign tenant database');

            $this->assertSame(1, $this->seedDemo($this->password, [], $unmarkedTenant));
            $this->assertSame('foreign tenant database', File::get($unmarkedTenant.'/tenant-bep-nha.sqlite'));
            $this->assertFileDoesNotExist($unmarkedTenant.'/central.sqlite');
            $this->assertFileDoesNotExist($unmarkedTenant.'/.datn-demo-platform.json');

            File::ensureDirectoryExists($foreignMarker);
            File::put($foreignMarker.'/.datn-demo-platform.json', '{"format":"other","version":1,"profiles":["bep-nha","goc-so"]}');

            $this->assertSame(1, $this->seedDemo($this->password, [], $foreignMarker));
            $this->assertFileDoesNotExist($foreignMarker.'/central.sqlite');
        } finally {
            File::deleteDirectory($unmarkedCentral);
            File::deleteDirectory($unmarkedTenant);
            File::deleteDirectory($foreignMarker);
        }

        $this->assertSame(1, $this->seedDemo($this->password, [], '//server/share/datn-demo'));
    }

    private function seedDemo(string $password, array $options = [], ?string $directory = null): int
    {
        $directory ??= $this->directory;
        $previous = getenv('DATN_DEMO_PASSWORD');

        if ($password === '') {
            putenv('DATN_DEMO_PASSWORD');
        } else {
            putenv('DATN_DEMO_PASSWORD='.$password);
        }

        try {
            return Artisan::call('demo:seed', array_merge([
                '--database-directory' => $directory,
            ], $options));
        } finally {
            if ($previous === false) {
                putenv('DATN_DEMO_PASSWORD');
            } else {
                putenv('DATN_DEMO_PASSWORD='.$previous);
            }
        }
    }

    /**
     * @param  array<string, string>  $expected
     */
    private function assertMembershipRoles(string $email, array $expected): void
    {
        $userId = User::query()->where('email', $email)->value('id');
        $actual = UserTenant::query()->where('user_id', $userId)->pluck('role', 'tenant_id')->all();

        ksort($expected);
        ksort($actual);

        $this->assertSame($expected, $actual);
    }

    /**
     * @return array<string, int>
     */
    private function centralCounts(): array
    {
        return [
            'tenants' => Tenant::query()->count(),
            'domains' => DB::connection('demo_central')->table('domains')->count(),
            'plans' => Plan::query()->count(),
            'users' => User::query()->count(),
            'memberships' => UserTenant::query()->count(),
            'invitations' => StaffInvitation::query()->count(),
            'customer_accounts' => CustomerAccount::query()->count(),
            'subscriptions' => Subscription::query()->count(),
            'platform_invoices' => PlatformInvoice::query()->count(),
        ];
    }
}
