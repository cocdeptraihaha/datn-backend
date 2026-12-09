<?php

namespace Database\Seeders;

use App\Models\CustomerAccount;
use App\Models\Plan;
use App\Models\PlatformInvoice;
use App\Models\StaffInvitation;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use App\Support\StaffPermissionCatalog;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;
use Stancl\Tenancy\Database\Models\Domain;
use Throwable;

class FullDemoPlatformSeeder extends Seeder
{
    public const PROFILES = ['bep-nha', 'goc-so'];

    public const PROFILE_LABELS = [
        'bep-nha' => 'Bếp Nhà',
        'goc-so' => 'Góc Số',
    ];

    public const SUPER_ADMIN_EMAIL = 'superadmin@demo.example.invalid';

    public const MIN_PASSWORD_LENGTH = 12;

    public const MAX_PASSWORD_LENGTH = 72;

    private const CENTRAL_CONNECTION = 'demo_central';

    private const TENANT_TEMPLATE_CONNECTION = 'demo_tenant_template';

    private const MARKER_FILE = '.datn-demo-platform.json';

    private const MARKER_FORMAT = 'datn-demo-platform';

    private const MARKER_VERSION = 1;

    private const DEMO_SQLITE_FILES = [
        'central.sqlite',
        'tenant-bep-nha.sqlite',
        'tenant-goc-so.sqlite',
        'tenant-template.sqlite',
    ];

    public function run(): void
    {
        throw new RuntimeException(
            'FullDemoPlatformSeeder is invoked by the demo:seed command so it can use an isolated database directory.'
        );
    }

    /**
     * Provision two central demo tenants and their central fixtures, then ask
     * FullDemoTenantSeeder to seed tenant business data in each tenant context.
     *
     * @return array{
     *     directory: string,
     *     central_database: string,
     *     tenants: array<int, array{id: string, domain: string, database: string}>,
     *     super_admin_email: string,
     *     users: int,
     *     plans: int,
     *     customer_accounts: int,
     *     subscriptions: int,
     *     platform_invoices: int,
     *     tenant_scenarios: array<string, array<string, mixed>>
     * }
     */
    public function seed(string $directoryOption, string $password): array
    {
        $this->assertPassword($password);
        $scenarios = $this->loadScenarios();
        $directory = $this->resolveDirectory($directoryOption);

        $this->configureDatabase($directory);
        $this->ensureCentralSchema();

        $passwordHash = Hash::make($password);
        $plans = $this->seedPlans();
        $tenants = $this->provisionTenants($scenarios);
        $this->migrateTenantSchemas($tenants);

        $users = $this->seedUsers($passwordHash);
        $this->seedMemberships($tenants, $users);
        $this->seedInvitations($tenants, $users);
        $this->seedSubscriptionsAndInvoices($tenants, $users, $plans);

        $accountMaps = $this->seedCustomerAccounts($scenarios, $passwordHash);
        $tenantStats = $this->seedTenantScenarios($tenants, $accountMaps);

        return [
            'directory' => $directory,
            'central_database' => $directory.'/central.sqlite',
            'tenants' => array_map(
                static fn (string $profile, array $info): array => [
                    'id' => (string) $info['tenant']->id,
                    'domain' => $info['domain'],
                    'database' => $directory.'/tenant-'.$profile.'.sqlite',
                ],
                array_keys($tenants),
                array_values($tenants),
            ),
            'super_admin_email' => self::SUPER_ADMIN_EMAIL,
            'users' => count($users),
            'plans' => count($plans),
            'customer_accounts' => array_sum(array_map('count', $accountMaps)),
            'subscriptions' => Subscription::query()->count(),
            'platform_invoices' => PlatformInvoice::query()->count(),
            'tenant_scenarios' => $tenantStats,
        ];
    }

    private function assertPassword(string $password): void
    {
        $length = strlen($password);

        if ($length < self::MIN_PASSWORD_LENGTH || $length > self::MAX_PASSWORD_LENGTH) {
            throw new RuntimeException(sprintf(
                'Demo password must be between %d and %d characters.',
                self::MIN_PASSWORD_LENGTH,
                self::MAX_PASSWORD_LENGTH,
            ));
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function loadScenarios(): array
    {
        $path = database_path('seeders/data/demo-scenarios.json');

        if (! File::isFile($path)) {
            throw new RuntimeException("Demo scenario data file is missing: {$path}.");
        }

        try {
            $data = json_decode(File::get($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Demo scenario data is not valid JSON: '.$exception->getMessage(), 0, $exception);
        }

        if (! is_array($data)) {
            throw new RuntimeException('Demo scenario data must be a JSON object.');
        }

        $scenarios = [];
        $seenSlugs = [];
        $seenPromoCodes = [];

        foreach (self::PROFILES as $profile) {
            $scenario = $data[$profile] ?? null;

            if (! is_array($scenario)) {
                throw new RuntimeException("Demo scenario data has no [{$profile}] object.");
            }

            $label = self::PROFILE_LABELS[$profile];

            foreach (['shop_name', 'tagline'] as $field) {
                $this->assertNonEmptyString($scenario[$field] ?? null, "{$label} [{$field}]");
            }

            $locations = $scenario['locations'] ?? null;

            if (! is_array($locations) || count($locations) !== 2) {
                throw new RuntimeException("{$label} must contain exactly two locations.");
            }

            foreach ($locations as $index => $location) {
                $this->assertNonEmptyString($location, "{$label} location ".($index + 1));
            }

            $customers = $scenario['customers'] ?? null;

            if (! is_array($customers) || count($customers) !== 12) {
                throw new RuntimeException("{$label} must contain exactly twelve customers.");
            }

            foreach ($customers as $index => $customer) {
                $customerLabel = "{$label} customer ".($index + 1);

                if (! is_array($customer)) {
                    throw new RuntimeException("{$customerLabel} must be an object.");
                }

                foreach (['name', 'slug', 'city'] as $field) {
                    $this->assertNonEmptyString($customer[$field] ?? null, "{$customerLabel} [{$field}]");
                }

                if (! preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', (string) $customer['slug'])) {
                    throw new RuntimeException("{$customerLabel} slug must be an ASCII lowercase slug.");
                }

                if (isset($seenSlugs[$customer['slug']])) {
                    throw new RuntimeException("{$customerLabel} reuses customer slug [{$customer['slug']}].");
                }

                $seenSlugs[$customer['slug']] = true;
            }

            $reviews = $scenario['reviews'] ?? null;

            if (! is_array($reviews) || count($reviews) !== 6) {
                throw new RuntimeException("{$label} must contain exactly six reviews.");
            }

            foreach ($reviews as $index => $review) {
                $this->assertNonEmptyString($review, "{$label} review ".($index + 1));
            }

            $promos = $scenario['promos'] ?? null;

            if (! is_array($promos) || count($promos) !== 3) {
                throw new RuntimeException("{$label} must contain exactly three promos.");
            }

            foreach ($promos as $index => $promo) {
                $promoLabel = "{$label} promo ".($index + 1);

                if (! is_array($promo)) {
                    throw new RuntimeException("{$promoLabel} must be an object.");
                }

                $this->assertNonEmptyString($promo['code'] ?? null, "{$promoLabel} [code]");
                $this->assertNonEmptyString($promo['name'] ?? null, "{$promoLabel} [name]");

                if (isset($seenPromoCodes[$promo['code']])) {
                    throw new RuntimeException("{$promoLabel} reuses promo code [{$promo['code']}].");
                }

                $seenPromoCodes[$promo['code']] = true;

                if (! is_int($promo['percent'] ?? null) || $promo['percent'] < 1 || $promo['percent'] > 100) {
                    throw new RuntimeException("{$promoLabel} percent must be an integer between 1 and 100.");
                }
            }

            $scenarios[$profile] = $scenario;
        }

        return $scenarios;
    }

    private function assertNonEmptyString(mixed $value, string $label): void
    {
        if (! is_string($value) || trim($value) === '') {
            throw new RuntimeException("{$label} must be a non-empty string.");
        }
    }

    private function resolveDirectory(string $option): string
    {
        $path = trim($option);
        $path = $path !== '' ? $path : storage_path('app/demo-platform');
        $path = str_replace('\\', '/', $path);

        if (! preg_match('#^(?:[A-Za-z]:/|/)#', $path)) {
            $path = str_replace('\\', '/', base_path($path));
        }

        $path = rtrim($path, '/');

        if ($path === '' || $path === '/' || preg_match('#^[A-Za-z]:$#', $path)) {
            throw new RuntimeException('Demo database directory must not be a filesystem root.');
        }

        if (str_starts_with($path, '//')) {
            throw new RuntimeException('Demo database directory must be a local path, not a network share.');
        }

        if (is_link($path)) {
            throw new RuntimeException('Demo database directory must not be a symlink or alias.');
        }

        $defaultConnection = (string) config('database.default');
        $isOwnConnection = in_array($defaultConnection, [self::CENTRAL_CONNECTION, self::TENANT_TEMPLATE_CONNECTION], true);

        if (! $isOwnConnection) {
            $configuredDatabase = (string) config("database.connections.{$defaultConnection}.database");

            if ($configuredDatabase !== '' && $configuredDatabase !== ':memory:') {
                $configuredPath = $this->absolutePath($configuredDatabase);

                if ($this->normalizeFilePath($configuredPath) === $this->normalizeFilePath($path.'/central.sqlite')) {
                    throw new RuntimeException(
                        'Demo database directory would overwrite the configured database. Choose a dedicated directory.'
                    );
                }
            }
        }

        if (! is_dir($path) && ! @mkdir($path, 0775, true) && ! is_dir($path)) {
            throw new RuntimeException("Could not create demo database directory: {$path}.");
        }

        $realPath = realpath($path);

        if ($realPath === false) {
            throw new RuntimeException("Could not resolve demo database directory: {$path}.");
        }

        $path = str_replace('\\', '/', $realPath);
        $this->assertDemoDirectory($path);

        return $path;
    }

    private function assertDemoDirectory(string $directory): void
    {
        $markerPath = $directory.'/'.self::MARKER_FILE;

        if (is_file($markerPath)) {
            $this->assertMarker($markerPath);

            return;
        }

        $entries = array_values(array_diff(@scandir($directory) ?: [], ['.', '..']));

        if ($entries !== []) {
            $sqliteFiles = array_values(array_filter(
                self::DEMO_SQLITE_FILES,
                static fn (string $file): bool => is_file($directory.'/'.$file),
            ));

            if ($sqliteFiles !== []) {
                throw new RuntimeException(
                    'Refusing to adopt pre-existing SQLite file(s) without a DATN demo marker: '
                    .implode(', ', $sqliteFiles).'. Choose a new or empty directory.'
                );
            }

            throw new RuntimeException(
                "Demo database directory [{$directory}] is not empty and has no DATN demo marker. Choose a new or empty directory."
            );
        }

        $payload = json_encode([
            'format' => self::MARKER_FORMAT,
            'version' => self::MARKER_VERSION,
            'profiles' => self::PROFILES,
            'created_at' => now()->toIso8601String(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        if ($payload === false || File::put($markerPath, $payload."\n") === false) {
            throw new RuntimeException("Could not write the DATN demo marker in {$directory}.");
        }
    }

    private function assertMarker(string $markerPath): void
    {
        try {
            $marker = json_decode(File::get($markerPath), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException("Demo directory marker [{$markerPath}] is not valid JSON.", 0, $exception);
        }

        if (! is_array($marker)
            || ($marker['format'] ?? null) !== self::MARKER_FORMAT
            || (int) ($marker['version'] ?? 0) !== self::MARKER_VERSION
            || array_values($marker['profiles'] ?? []) !== self::PROFILES) {
            throw new RuntimeException(
                "Directory [{$markerPath}] is not an owned DATN demo directory. Choose a new or empty directory."
            );
        }
    }

    private function absolutePath(string $path): string
    {
        $path = str_replace('\\', '/', $path);

        return preg_match('#^(?:[A-Za-z]:/|/)#', $path) ? $path : str_replace('\\', '/', base_path($path));
    }

    private function normalizeFilePath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $directory = realpath(dirname($path));

        $normalized = $directory === false
            ? $path
            : str_replace('\\', '/', $directory).'/'.basename($path);

        return strtolower($normalized);
    }

    private function configureDatabase(string $directory): void
    {
        $sqlite = [
            'driver' => 'sqlite',
            'url' => null,
            'prefix' => '',
            'foreign_key_constraints' => true,
            'busy_timeout' => null,
            'journal_mode' => null,
            'synchronous' => null,
            'transaction_mode' => 'DEFERRED',
        ];

        $relative = $this->relativeFromDatabasePath($directory);

        config([
            'database.connections.'.self::CENTRAL_CONNECTION => $sqlite + ['database' => $directory.'/central.sqlite'],
            'database.connections.'.self::TENANT_TEMPLATE_CONNECTION => $sqlite + ['database' => $directory.'/tenant-template.sqlite'],
            'database.default' => self::CENTRAL_CONNECTION,
            'tenancy.database.central_connection' => self::CENTRAL_CONNECTION,
            'tenancy.database.template_tenant_connection' => self::TENANT_TEMPLATE_CONNECTION,
            'tenancy.database.prefix' => $relative === '.' ? 'tenant-' : $relative.'/tenant-',
            'tenancy.database.suffix' => '.sqlite',
        ]);

        DB::setDefaultConnection(self::CENTRAL_CONNECTION);
        DB::purge(self::CENTRAL_CONNECTION);
        DB::purge(self::TENANT_TEMPLATE_CONNECTION);
    }

    private function relativeFromDatabasePath(string $directory): string
    {
        $from = explode('/', trim(str_replace('\\', '/', database_path()), '/'));
        $to = explode('/', trim($directory, '/'));

        $fromDrive = strtolower((string) ($from[0] ?? ''));
        $toDrive = strtolower((string) ($to[0] ?? ''));

        if (preg_match('/^[a-z]:$/', $fromDrive) && preg_match('/^[a-z]:$/', $toDrive) && $fromDrive !== $toDrive) {
            throw new RuntimeException('Demo database directory must be on the same drive as the application.');
        }

        $common = 0;
        $limit = min(count($from), count($to));

        while ($common < $limit && strtolower($from[$common]) === strtolower($to[$common])) {
            $common++;
        }

        $segments = array_merge(
            array_fill(0, count($from) - $common, '..'),
            array_slice($to, $common),
        );

        return $segments === [] ? '.' : implode('/', $segments);
    }

    private function ensureCentralSchema(): void
    {
        $exitCode = Artisan::call('migrate', [
            '--database' => self::CENTRAL_CONNECTION,
            '--path' => 'database/migrations',
            '--force' => true,
        ]);

        if ($exitCode !== 0) {
            throw new RuntimeException('Central demo migrations failed: '.trim(Artisan::output()));
        }

        if (! Schema::connection(self::CENTRAL_CONNECTION)->hasTable('tenants')) {
            throw new RuntimeException('Central demo migrations did not create the tenants table.');
        }
    }

    /**
     * @return array<string, Plan>
     */
    private function seedPlans(): array
    {
        $specs = [
            [
                'slug' => 'demo-starter',
                'name' => 'Demo Starter',
                'price' => 250000,
                'interval' => 'month',
                'limits' => ['max_products' => 20, 'max_storage_mb' => 1024],
                'features' => ['Cửa hàng cơ bản', 'Quản lý đơn hàng', 'Hỗ trợ email'],
                'is_active' => true,
            ],
            [
                'slug' => 'demo-growth',
                'name' => 'Demo Growth',
                'price' => 490000,
                'interval' => 'month',
                'limits' => ['max_products' => 200, 'max_storage_mb' => 4096],
                'features' => ['Đầy đủ quản lý bán hàng', 'Nội dung Puck', 'Báo cáo cơ bản'],
                'is_active' => true,
            ],
            [
                'slug' => 'demo-scale',
                'name' => 'Demo Scale',
                'price' => 990000,
                'interval' => 'month',
                'limits' => ['max_products' => null, 'max_storage_mb' => 16384],
                'features' => ['Không giới hạn sản phẩm', 'Nhiều kho', 'Ưu tiên hỗ trợ'],
                'is_active' => true,
            ],
        ];

        $plans = [];

        foreach ($specs as $spec) {
            $plan = Plan::query()->firstOrCreate(['slug' => $spec['slug']], $spec);

            if ($plan->name !== $spec['name']) {
                throw new RuntimeException("Collision: plan [{$spec['slug']}] exists with a different name.");
            }

            $plans[$spec['slug']] = $plan;
        }

        return $plans;
    }

    /**
     * @param  array<string, array<string, mixed>>  $scenarios
     * @return array<string, array{tenant: Tenant, domain: string, scenario: array<string, mixed>}>
     */
    private function provisionTenants(array $scenarios): array
    {
        $rootDomain = (string) config('tenancy.root_domain', 'localhost');
        $tenants = [];

        foreach (self::PROFILES as $profile) {
            $scenario = $scenarios[$profile];
            $domain = $profile.'.'.$rootDomain;
            $tenant = Tenant::query()->find($profile);

            if ($tenant !== null) {
                if (($tenant->demo_profile ?? null) !== $profile) {
                    throw new RuntimeException(
                        "Collision: tenant [{$profile}] already exists without the demo marker; refusing to modify it."
                    );
                }

                if (! in_array((string) $tenant->status, ['active', 'suspended'], true)) {
                    throw new RuntimeException(
                        "Collision: tenant [{$profile}] has status [{$tenant->status}] and is not a demo store."
                    );
                }

                $expectedDatabase = (string) config('tenancy.database.prefix')
                    .$profile
                    .(string) config('tenancy.database.suffix');

                if ((string) ($tenant->tenancy_db_name ?? '') !== $expectedDatabase) {
                    throw new RuntimeException(
                        "Collision: tenant [{$profile}] belongs to a different demo database directory."
                    );
                }
            } else {
                $tenant = Tenant::create([
                    'id' => $profile,
                    'status' => 'active',
                    'store_name' => $scenario['shop_name'],
                    'tagline' => $scenario['tagline'],
                    'theme_color' => $profile === 'bep-nha' ? '#B45309' : '#0F766E',
                    'demo_profile' => $profile,
                    'demo' => true,
                ]);
            }

            $existingDomain = Domain::query()->where('domain', $domain)->first();

            if ($existingDomain !== null && (string) $existingDomain->tenant_id !== (string) $tenant->id) {
                throw new RuntimeException("Collision: domain [{$domain}] is already assigned to another tenant.");
            }

            if ($existingDomain === null) {
                try {
                    $tenant->domains()->create(['domain' => $domain]);
                } catch (Throwable $exception) {
                    throw new RuntimeException(
                        "Could not attach domain [{$domain}]: ".$exception->getMessage(),
                        0,
                        $exception,
                    );
                }
            }

            $tenants[$profile] = [
                'tenant' => $tenant->fresh(),
                'domain' => $domain,
                'scenario' => $scenario,
            ];
        }

        return $tenants;
    }

    /**
     * @param  array<string, array{tenant: Tenant, domain: string, scenario: array<string, mixed>}>  $tenants
     */
    private function migrateTenantSchemas(array $tenants): void
    {
        $exitCode = Artisan::call('tenants:migrate', [
            '--tenants' => array_keys($tenants),
            '--force' => true,
        ]);

        if ($exitCode !== 0) {
            throw new RuntimeException('Tenant demo migrations failed: '.trim(Artisan::output()));
        }
    }

    /**
     * @return array<string, User>
     */
    private function seedUsers(string $passwordHash): array
    {
        $specs = [
            ['email' => self::SUPER_ADMIN_EMAIL, 'name' => 'Super Admin Demo', 'super_admin' => true],
            ['email' => 'owner.bep-nha@demo.example.invalid', 'name' => 'Chủ Bếp Nhà', 'super_admin' => false],
            ['email' => 'owner.goc-so@demo.example.invalid', 'name' => 'Chủ Góc Số', 'super_admin' => false],
            ['email' => 'admin.bep-nha@demo.example.invalid', 'name' => 'Quản trị Bếp Nhà', 'super_admin' => false],
            ['email' => 'admin.goc-so@demo.example.invalid', 'name' => 'Quản trị Góc Số', 'super_admin' => false],
            ['email' => 'catalog.bep-nha@demo.example.invalid', 'name' => 'Nhân viên danh mục Bếp Nhà', 'super_admin' => false],
            ['email' => 'orders.goc-so@demo.example.invalid', 'name' => 'Nhân viên đơn hàng Góc Số', 'super_admin' => false],
            ['email' => 'multi.shop@demo.example.invalid', 'name' => 'Merchant đa cửa hàng', 'super_admin' => false],
            ['email' => 'no.shop@demo.example.invalid', 'name' => 'Merchant chưa có cửa hàng', 'super_admin' => false],
        ];

        $users = [];

        foreach ($specs as $spec) {
            $user = User::query()->where('email', $spec['email'])->first();

            if ($user !== null) {
                if ($user->name !== $spec['name'] || (bool) $user->is_super_admin !== $spec['super_admin']) {
                    throw new RuntimeException(
                        "Collision: user [{$spec['email']}] exists with a different identity."
                    );
                }
            } else {
                $user = User::create([
                    'name' => $spec['name'],
                    'email' => $spec['email'],
                    'password' => $passwordHash,
                    'is_super_admin' => $spec['super_admin'],
                ]);
            }

            $users[$spec['email']] = $user;
        }

        return $users;
    }

    /**
     * @param  array<string, array{tenant: Tenant, domain: string, scenario: array<string, mixed>}>  $tenants
     * @param  array<string, User>  $users
     */
    private function seedMemberships(array $tenants, array $users): void
    {
        $catalogPermissions = StaffPermissionCatalog::permissionsForGroups(['catalog']);
        $orderPermissions = StaffPermissionCatalog::permissionsForGroups(['orders']);

        $specs = [
            ['email' => 'owner.bep-nha@demo.example.invalid', 'tenant' => 'bep-nha', 'role' => 'owner', 'permissions' => null],
            ['email' => 'owner.goc-so@demo.example.invalid', 'tenant' => 'goc-so', 'role' => 'owner', 'permissions' => null],
            ['email' => 'admin.bep-nha@demo.example.invalid', 'tenant' => 'bep-nha', 'role' => 'admin', 'permissions' => null],
            ['email' => 'admin.goc-so@demo.example.invalid', 'tenant' => 'goc-so', 'role' => 'admin', 'permissions' => null],
            ['email' => 'catalog.bep-nha@demo.example.invalid', 'tenant' => 'bep-nha', 'role' => 'staff', 'permissions' => $catalogPermissions],
            ['email' => 'orders.goc-so@demo.example.invalid', 'tenant' => 'goc-so', 'role' => 'staff', 'permissions' => $orderPermissions],
            ['email' => 'multi.shop@demo.example.invalid', 'tenant' => 'bep-nha', 'role' => 'owner', 'permissions' => null],
            ['email' => 'multi.shop@demo.example.invalid', 'tenant' => 'goc-so', 'role' => 'admin', 'permissions' => null],
        ];

        foreach ($specs as $spec) {
            $user = $users[$spec['email']];
            $tenantId = (string) $tenants[$spec['tenant']]['tenant']->id;

            $membership = UserTenant::query()
                ->where('user_id', $user->id)
                ->where('tenant_id', $tenantId)
                ->first();

            if ($membership !== null) {
                if ($membership->role !== $spec['role']) {
                    throw new RuntimeException(
                        "Collision: user [{$spec['email']}] already has role [{$membership->role}] in [{$tenantId}]."
                    );
                }

                continue;
            }

            UserTenant::create([
                'user_id' => $user->id,
                'tenant_id' => $tenantId,
                'role' => $spec['role'],
                'permissions' => $spec['permissions'],
            ]);
        }
    }

    /**
     * @param  array<string, array{tenant: Tenant, domain: string, scenario: array<string, mixed>}>  $tenants
     * @param  array<string, User>  $users
     */
    private function seedInvitations(array $tenants, array $users): void
    {
        $specs = [
            [
                'tenant' => 'bep-nha',
                'email' => 'pending.staff.bep-nha@demo.example.invalid',
                'name' => 'Nhân viên chờ duyệt',
                'groups' => ['catalog'],
                'revoked' => false,
                'invited_by' => 'owner.bep-nha@demo.example.invalid',
            ],
            [
                'tenant' => 'goc-so',
                'email' => 'revoked.staff.goc-so@demo.example.invalid',
                'name' => 'Nhân viên đã thu hồi',
                'groups' => ['orders'],
                'revoked' => true,
                'invited_by' => 'owner.goc-so@demo.example.invalid',
            ],
        ];

        foreach ($specs as $spec) {
            $tenantId = (string) $tenants[$spec['tenant']]['tenant']->id;

            $existing = StaffInvitation::query()
                ->where('tenant_id', $tenantId)
                ->where('email', $spec['email'])
                ->first();

            if ($existing !== null) {
                continue;
            }

            StaffInvitation::create([
                'tenant_id' => $tenantId,
                'email' => $spec['email'],
                'name' => $spec['name'],
                'permissions' => StaffPermissionCatalog::permissionsForGroups($spec['groups']),
                'token_hash' => hash('sha256', Str::random(64)),
                'invited_by' => $users[$spec['invited_by']]->id,
                'expires_at' => now()->addHours(72),
                'accepted_at' => null,
                'revoked_at' => $spec['revoked'] ? now() : null,
                'last_sent_at' => null,
            ]);
        }
    }

    /**
     * @param  array<string, array{tenant: Tenant, domain: string, scenario: array<string, mixed>}>  $tenants
     * @param  array<string, User>  $users
     * @param  array<string, Plan>  $plans
     */
    private function seedSubscriptionsAndInvoices(array $tenants, array $users, array $plans): void
    {
        $subscriptionSpecs = [
            [
                'user' => 'owner.bep-nha@demo.example.invalid',
                'tenant' => 'bep-nha',
                'plan' => 'demo-growth',
                'status' => 'active',
                'starts_at' => now()->subDays(10),
                'ends_at' => now()->addDays(20),
                'trial_ends_at' => null,
            ],
            [
                'user' => 'owner.goc-so@demo.example.invalid',
                'tenant' => 'goc-so',
                'plan' => 'demo-starter',
                'status' => 'trialing',
                'starts_at' => now()->subDays(2),
                'ends_at' => now()->addDays(5),
                'trial_ends_at' => now()->addDays(5),
            ],
            [
                'user' => 'no.shop@demo.example.invalid',
                'tenant' => null,
                'plan' => 'demo-starter',
                'status' => 'trialing',
                'starts_at' => now(),
                'ends_at' => now()->addDays(7),
                'trial_ends_at' => now()->addDays(7),
            ],
        ];

        foreach ($subscriptionSpecs as $spec) {
            $tenantId = $spec['tenant'] === null
                ? null
                : (string) $tenants[$spec['tenant']]['tenant']->id;

            $userId = $users[$spec['user']]->id;

            $existing = Subscription::query()
                ->where('user_id', $userId)
                ->where('tenant_id', $tenantId)
                ->first();

            if ($existing !== null) {
                continue;
            }

            Subscription::create([
                'user_id' => $userId,
                'tenant_id' => $tenantId,
                'plan_id' => $plans[$spec['plan']]->id,
                'status' => $spec['status'],
                'starts_at' => $spec['starts_at'],
                'ends_at' => $spec['ends_at'],
                'trial_ends_at' => $spec['trial_ends_at'],
            ]);
        }

        $billingStart = now()->startOfMonth();
        $billingEnd = now()->endOfMonth();
        $nextBillingStart = now()->startOfMonth()->addMonthNoOverflow();
        $nextBillingEnd = now()->startOfMonth()->addMonthNoOverflow()->endOfMonth();

        $invoiceSpecs = [
            [
                'tenant' => 'bep-nha',
                'plan' => 'demo-growth',
                'number' => 'DEMO-INV-BEP-0001',
                'status' => 'paid',
                'payment_method' => 'simulated',
                'transaction_id' => 'DEMO-SIM-PAID-BEP',
                'paid_at' => now()->subDays(10),
                'billing_start' => $billingStart,
                'billing_end' => $billingEnd,
                'notes' => 'Hoá đơn kỳ hiện tại đã thanh toán mô phỏng.',
            ],
            [
                'tenant' => 'bep-nha',
                'plan' => 'demo-growth',
                'number' => 'DEMO-INV-BEP-0002',
                'status' => 'pending',
                'payment_method' => null,
                'transaction_id' => null,
                'paid_at' => null,
                'billing_start' => $nextBillingStart,
                'billing_end' => $nextBillingEnd,
                'notes' => 'Hoá đơn kỳ tới đang chờ thanh toán.',
            ],
            [
                'tenant' => 'goc-so',
                'plan' => 'demo-starter',
                'number' => 'DEMO-INV-SO-0001',
                'status' => 'failed',
                'payment_method' => 'simulated',
                'transaction_id' => null,
                'paid_at' => null,
                'billing_start' => $billingStart,
                'billing_end' => $billingEnd,
                'notes' => 'Giao dịch mô phỏng thất bại để minh hoạ trạng thái.',
            ],
            [
                'tenant' => 'goc-so',
                'plan' => 'demo-starter',
                'number' => 'DEMO-INV-SO-0002',
                'status' => 'pending',
                'payment_method' => null,
                'transaction_id' => null,
                'paid_at' => null,
                'billing_start' => $nextBillingStart,
                'billing_end' => $nextBillingEnd,
                'notes' => 'Hoá đơn kỳ tới đang chờ thanh toán.',
            ],
        ];

        foreach ($invoiceSpecs as $spec) {
            $tenantId = (string) $tenants[$spec['tenant']]['tenant']->id;
            $plan = $plans[$spec['plan']];

            $existing = PlatformInvoice::query()
                ->where('invoice_number', $spec['number'])
                ->first();

            if ($existing !== null) {
                if ((string) $existing->tenant_id !== $tenantId) {
                    throw new RuntimeException(
                        "Collision: platform invoice [{$spec['number']}] belongs to another tenant."
                    );
                }

                continue;
            }

            PlatformInvoice::create([
                'tenant_id' => $tenantId,
                'plan_id' => $plan->id,
                'invoice_number' => $spec['number'],
                'amount' => $plan->price,
                'status' => $spec['status'],
                'payment_method' => $spec['payment_method'],
                'transaction_id' => $spec['transaction_id'],
                'paid_at' => $spec['paid_at'],
                'billing_start' => $spec['billing_start']->toDateString(),
                'billing_end' => $spec['billing_end']->toDateString(),
                'notes' => $spec['notes'],
            ]);
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $scenarios
     * @return array<string, array<string, int>>
     */
    private function seedCustomerAccounts(array $scenarios, string $passwordHash): array
    {
        $maps = [];

        foreach (self::PROFILES as $profile) {
            $map = [];

            foreach ($scenarios[$profile]['customers'] as $customer) {
                $email = $customer['slug'].'@example.invalid';

                $account = CustomerAccount::query()->where('email', $email)->first();

                if ($account !== null) {
                    if ($account->name !== $customer['name']) {
                        throw new RuntimeException(
                            "Collision: customer account [{$email}] exists with a different name."
                        );
                    }
                } else {
                    $account = CustomerAccount::create([
                        'name' => $customer['name'],
                        'email' => $email,
                        'phone' => null,
                        'password' => $passwordHash,
                    ]);
                }

                $map[$customer['slug']] = (int) $account->id;
            }

            $maps[$profile] = $map;
        }

        return $maps;
    }

    /**
     * @param  array<string, array{tenant: Tenant, domain: string, scenario: array<string, mixed>}>  $tenants
     * @param  array<string, array<string, int>>  $accountMaps
     * @return array<string, array<string, mixed>>
     */
    private function seedTenantScenarios(array $tenants, array $accountMaps): array
    {
        $seeder = $this->scenarioSeeder();
        $stats = [];
        $errors = [];

        foreach (self::PROFILES as $profile) {
            try {
                tenancy()->initialize($tenants[$profile]['tenant']);

                $result = $seeder->seedProfile($profile, $accountMaps[$profile]);

                if (! is_array($result)) {
                    throw new RuntimeException('FullDemoTenantSeeder::seedProfile() must return an array.');
                }

                $stats[$profile] = $result;
            } catch (Throwable $exception) {
                $errors[$profile] = $exception->getMessage();
            } finally {
                if (tenancy()->initialized) {
                    tenancy()->end();
                }
            }
        }

        if ($errors !== []) {
            $message = implode('; ', array_map(
                static fn (string $profile, string $error): string => "{$profile}: {$error}",
                array_keys($errors),
                array_values($errors),
            ));

            throw new RuntimeException('Tenant scenario seeding failed: '.$message);
        }

        return $stats;
    }

    private function scenarioSeeder(): object
    {
        $class = 'Database\\Seeders\\FullDemoTenantSeeder';

        if (! app()->bound($class) && ! class_exists($class)) {
            throw new RuntimeException(
                'Database\\Seeders\\FullDemoTenantSeeder is not available; tenant scenario seeding is pending. '
                .'Rerun demo:seed after that seeder is added.'
            );
        }

        $seeder = app($class);

        if (! method_exists($seeder, 'seedProfile')) {
            throw new RuntimeException('FullDemoTenantSeeder must expose seedProfile(string $profile, array $customerAccountIds).');
        }

        return $seeder;
    }
}
