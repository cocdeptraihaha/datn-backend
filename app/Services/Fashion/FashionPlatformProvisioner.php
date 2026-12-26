<?php

namespace App\Services\Fashion;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use Database\Seeders\TenantSitePageSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Stancl\Tenancy\Contracts\TenantDatabaseManager;
use Stancl\Tenancy\Database\Models\Domain;
use Throwable;

class FashionPlatformProvisioner
{
    public const SHOP_SLUGS = ['nep-studio', 'nhip-daily'];

    public const SINGLE_SHOP_SLUGS = ['nhip-daily'];

    public const SHOP_LABELS = [
        'nep-studio' => 'NẾP Studio',
        'nhip-daily' => 'NHỊP Daily',
    ];

    public const SHOP_TAGLINES = [
        'nep-studio' => 'Mặc nhẹ những ngày nắng',
        'nhip-daily' => 'Từ phố đến sân tập',
    ];

    public const SHOP_THEME_COLORS = [
        'nep-studio' => '#5B4636',
        'nhip-daily' => '#1D4ED8',
    ];

    public const SUPER_ADMIN_EMAIL = 'superadmin@fashion.example.invalid';

    public const PLAN_SLUG = 'fashion-demo';

    public const MIN_PASSWORD_LENGTH = 12;

    public const MAX_PASSWORD_LENGTH = 72;

    private const CENTRAL_CONNECTION = 'fashion_central';

    private const TENANT_TEMPLATE_CONNECTION = 'fashion_tenant_template';

    private const MARKER_FILE = '.datn-fashion-platform.json';

    private const MARKER_FORMAT = 'datn-fashion-platform';

    private const MARKER_VERSION = 1;

    private const SQLITE_FILES = [
        'central.sqlite',
        'tenant-template.sqlite',
        'tenant-nep-studio.sqlite',
        'tenant-nhip-daily.sqlite',
    ];

    /**
     * Validate a database directory path without creating or writing anything.
     */
    public function inspectDirectory(string $directoryOption): string
    {
        $path = $this->resolvePath($directoryOption);

        if (file_exists($path) && ! is_dir($path)) {
            throw new RuntimeException("Fashion database path [{$path}] exists and is not a directory.");
        }

        if (is_dir($path)) {
            $realPath = realpath($path);

            if ($realPath === false) {
                throw new RuntimeException('Could not resolve fashion database directory: '.$path.'.');
            }

            $path = str_replace('\\', '/', $realPath);
            $this->assertDirectoryState($path);
        }

        return $path;
    }

    /**
     * Provision isolated SQLite shops (legacy two-shop or single NHỊP Daily) with domains and access.
     *
     * @param  array<int, mixed>  $shops  Raw shop identifiers are checked by resolveShops.
     * @return array<string, mixed>
     */
    public function provision(string $directoryOption, string $password, array $shops = self::SHOP_SLUGS): array
    {
        $shops = $this->resolveShops($shops);
        $this->assertPassword($password);
        $directory = $this->prepareDirectory($directoryOption, $shops);
        $this->configureDatabase($directory);
        $this->ensureCentralSchema();

        $plan = $this->seedPlan();
        $tenants = $this->provisionTenants($directory, $shops);
        $this->ensureTenantDatabases($shops);
        $users = $this->seedUsers(Hash::make($password), $shops);
        $this->seedMemberships($tenants, $users, $shops);
        $this->seedSubscriptions($tenants, $users, $plan, $shops);
        $this->seedDefaultSitePages($tenants);

        return [
            'directory' => $directory,
            'central_database' => $directory.'/central.sqlite',
            'tenants' => $tenants,
            'users' => $this->accessList($shops),
            'plan' => $plan->only(['id', 'slug', 'name']),
        ];
    }

    /**
     * @param  array<int, mixed>  $shops
     * @return array<int, string>
     */
    private function resolveShops(array $shops): array
    {
        $requested = array_values($shops);

        foreach ($requested as $shop) {
            if (! is_string($shop)) {
                throw new RuntimeException('Fashion shop identifiers must be strings.');
            }
        }

        $unique = array_values(array_unique($requested));
        $legacy = self::SHOP_SLUGS;
        sort($legacy);

        if ($unique === self::SINGLE_SHOP_SLUGS) {
            return self::SINGLE_SHOP_SLUGS;
        }

        sort($unique);

        if ($unique === $legacy) {
            return self::SHOP_SLUGS;
        }

        throw new RuntimeException(
            'Unsupported fashion shop set ['.implode(', ', $requested).']. Allowed: both legacy shops or nhip-daily only.'
        );
    }

    public function assertPassword(string $password): void
    {
        $length = strlen($password);

        if ($length < self::MIN_PASSWORD_LENGTH || $length > self::MAX_PASSWORD_LENGTH) {
            throw new RuntimeException(sprintf(
                'Fashion demo password must be between %d and %d characters.',
                self::MIN_PASSWORD_LENGTH,
                self::MAX_PASSWORD_LENGTH,
            ));
        }
    }

    /**
     * @param  array<int, string>  $shops
     * @return array<int, array{email: string, name: string, super_admin: bool}>
     */
    private function userSpecs(array $shops): array
    {
        $specs = [
            ['email' => self::SUPER_ADMIN_EMAIL, 'name' => 'Super Admin Fashion Demo', 'super_admin' => true],
        ];

        foreach ($shops as $shop) {
            $specs[] = ['email' => 'owner.'.$shop.'@fashion.example.invalid', 'name' => 'Chủ '.self::SHOP_LABELS[$shop], 'super_admin' => false];
            $specs[] = ['email' => 'admin.'.$shop.'@fashion.example.invalid', 'name' => 'Quản trị '.self::SHOP_LABELS[$shop], 'super_admin' => false];
        }

        $specs[] = ['email' => 'multi.shop@fashion.example.invalid', 'name' => 'Merchant đa shop', 'super_admin' => false];

        return $specs;
    }

    /**
     * @param  array<int, string>  $shops
     * @return array<int, array{email: string, tenant: string, role: string}>
     */
    private function membershipSpecs(array $shops): array
    {
        $specs = [];

        foreach ($shops as $shop) {
            $specs[] = ['email' => 'owner.'.$shop.'@fashion.example.invalid', 'tenant' => $shop, 'role' => 'owner'];
            $specs[] = ['email' => 'admin.'.$shop.'@fashion.example.invalid', 'tenant' => $shop, 'role' => 'admin'];
        }

        foreach ($shops as $shop) {
            $specs[] = [
                'email' => 'multi.shop@fashion.example.invalid',
                'tenant' => $shop,
                'role' => $shop === 'nep-studio' ? 'owner' : 'admin',
            ];
        }

        return $specs;
    }

    /**
     * @param  array<int, string>  $shops
     * @return array<int, array{email: string, shop: string|null, role: string}>
     */
    private function accessList(array $shops): array
    {
        $access = [['email' => self::SUPER_ADMIN_EMAIL, 'shop' => null, 'role' => 'super_admin']];

        foreach ($this->membershipSpecs($shops) as $spec) {
            $access[] = ['email' => $spec['email'], 'shop' => $spec['tenant'], 'role' => $spec['role']];
        }

        return $access;
    }

    private function resolvePath(string $option): string
    {
        $path = trim($option);
        $path = $path !== '' ? $path : storage_path('app/fashion-platform');
        $path = str_replace('\\', '/', $path);

        if (! preg_match('#^(?:[A-Za-z]:/|/)#', $path)) {
            $path = str_replace('\\', '/', base_path($path));
        }

        $path = rtrim($path, '/');

        if ($path === '' || $path === '/' || preg_match('#^[A-Za-z]:$#', $path)) {
            throw new RuntimeException('Fashion database directory must not be a filesystem root.');
        }

        if (str_starts_with($path, '//')) {
            throw new RuntimeException('Fashion database directory must be a local path, not a network share.');
        }

        if (is_link($path)) {
            throw new RuntimeException('Fashion database directory must not be a symlink or alias.');
        }

        $defaultConnection = (string) config('database.default');
        $isOwnConnection = in_array($defaultConnection, [self::CENTRAL_CONNECTION, self::TENANT_TEMPLATE_CONNECTION], true);

        if (! $isOwnConnection) {
            $configuredDatabase = (string) config("database.connections.{$defaultConnection}.database");

            if ($configuredDatabase !== '' && $configuredDatabase !== ':memory:') {
                $configuredPath = $this->absolutePath($configuredDatabase);

                if ($this->normalizeFilePath($configuredPath) === $this->normalizeFilePath($path.'/central.sqlite')) {
                    throw new RuntimeException(
                        'Fashion database directory would overwrite the configured database. Choose a dedicated directory.'
                    );
                }
            }
        }

        return $path;
    }

    /**
     * @param  array<int, string>  $shops
     */
    private function prepareDirectory(string $directoryOption, array $shops): string
    {
        $path = $this->inspectDirectory($directoryOption);

        if (! is_dir($path) && ! @mkdir($path, 0775, true) && ! is_dir($path)) {
            throw new RuntimeException("Could not create fashion database directory: {$path}.");
        }

        $realPath = realpath($path);

        if ($realPath === false) {
            throw new RuntimeException("Could not resolve fashion database directory: {$path}.");
        }

        $path = str_replace('\\', '/', $realPath);
        $this->assertDirectoryState($path, $shops);

        $markerPath = $path.'/'.self::MARKER_FILE;

        if (is_file($markerPath)) {
            $this->assertMarker($markerPath, $shops);

            return $path;
        }

        $payload = json_encode([
            'format' => self::MARKER_FORMAT,
            'version' => self::MARKER_VERSION,
            'shops' => $shops,
            'created_at' => now()->toIso8601String(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        if ($payload === false || File::put($markerPath, $payload."\n") === false) {
            throw new RuntimeException("Could not write the DATN fashion marker in {$path}.");
        }

        return $path;
    }

    /**
     * @param  array<int, string>|null  $requiredShops
     */
    private function assertDirectoryState(string $directory, ?array $requiredShops = null): void
    {
        $markerPath = $directory.'/'.self::MARKER_FILE;

        if (is_file($markerPath)) {
            $this->assertMarker($markerPath, $requiredShops);

            return;
        }

        $entries = array_values(array_diff(@scandir($directory) ?: [], ['.', '..']));

        if ($entries !== []) {
            $sqliteFiles = array_values(array_filter(
                self::SQLITE_FILES,
                static fn (string $file): bool => is_file($directory.'/'.$file),
            ));

            if ($sqliteFiles !== []) {
                throw new RuntimeException(
                    'Refusing to adopt pre-existing SQLite file(s) without a DATN fashion marker: '
                    .implode(', ', $sqliteFiles).'. Choose a new or empty directory.'
                );
            }

            throw new RuntimeException(
                "Fashion database directory [{$directory}] is not empty and has no DATN fashion marker. Choose a new or empty directory."
            );
        }
    }

    /**
     * @param  array<int, string>|null  $requiredShops
     */
    private function assertMarker(string $markerPath, ?array $requiredShops = null): void
    {
        try {
            $marker = json_decode(File::get($markerPath), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable $exception) {
            throw new RuntimeException("Fashion directory marker [{$markerPath}] is not valid JSON.", 0, $exception);
        }

        $markerShops = is_array($marker) && is_array($marker['shops'] ?? null)
            ? array_values($marker['shops'])
            : [];

        if (! is_array($marker)
            || ($marker['format'] ?? null) !== self::MARKER_FORMAT
            || (int) ($marker['version'] ?? 0) !== self::MARKER_VERSION
            || ! in_array($markerShops, [self::SHOP_SLUGS, self::SINGLE_SHOP_SLUGS], true)) {
            throw new RuntimeException(
                "Directory [{$markerPath}] is not an owned DATN fashion directory. Choose a new or empty directory."
            );
        }

        if ($requiredShops !== null) {
            $missing = array_values(array_diff($requiredShops, $markerShops));

            if ($missing !== []) {
                throw new RuntimeException(
                    "Directory [{$markerPath}] was provisioned for [".implode(', ', $markerShops)
                    .'] and does not include ['.implode(', ', $missing).']. Choose a new or empty directory.'
                );
            }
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

        $fromDrive = strtolower($from[0]);
        $toDrive = strtolower($to[0]);

        if (preg_match('/^[a-z]:$/', $fromDrive) && preg_match('/^[a-z]:$/', $toDrive) && $fromDrive !== $toDrive) {
            throw new RuntimeException('Fashion database directory must be on the same drive as the application.');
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
            throw new RuntimeException('Central fashion migrations failed: '.trim(Artisan::output()));
        }

        if (! Schema::connection(self::CENTRAL_CONNECTION)->hasTable('tenants')) {
            throw new RuntimeException('Central fashion migrations did not create the tenants table.');
        }
    }

    private function seedPlan(): Plan
    {
        $spec = [
            'slug' => self::PLAN_SLUG,
            'name' => 'Fashion Demo',
            'price' => 0,
            'interval' => 'month',
            'trial_days' => 0,
            'limits' => ['max_products' => 500, 'max_storage_mb' => 4096],
            'features' => ['Fashion demo catalog', 'Puck pages'],
            'is_active' => true,
        ];

        $plan = Plan::query()->firstOrCreate(['slug' => self::PLAN_SLUG], $spec);

        if ($plan->name !== $spec['name']) {
            throw new RuntimeException('Collision: plan ['.self::PLAN_SLUG.'] exists with a different name.');
        }

        return $plan;
    }

    /**
     * @param  array<int, string>  $shops
     * @return array<string, array{tenant: Tenant, domain: string, database: string}>
     */
    private function provisionTenants(string $directory, array $shops): array
    {
        $rootDomain = (string) config('tenancy.root_domain', 'localhost');
        $tenants = [];

        foreach ($shops as $slug) {
            $domain = $slug.'.'.$rootDomain;
            $tenant = Tenant::query()->find($slug);

            if ($tenant !== null) {
                if (($tenant->fashion_profile ?? null) !== $slug) {
                    throw new RuntimeException(
                        "Collision: tenant [{$slug}] already exists without the fashion marker; refusing to modify it."
                    );
                }

                if (! in_array((string) $tenant->status, ['active', 'suspended'], true)) {
                    throw new RuntimeException(
                        "Collision: tenant [{$slug}] has status [{$tenant->status}] and is not a fashion demo store."
                    );
                }

                $expectedDatabase = (string) config('tenancy.database.prefix')
                    .$slug
                    .(string) config('tenancy.database.suffix');

                if ((string) ($tenant->tenancy_db_name ?? '') !== $expectedDatabase) {
                    throw new RuntimeException(
                        "Collision: tenant [{$slug}] belongs to a different fashion database directory."
                    );
                }
            } else {
                $tenant = Tenant::withoutEvents(fn () => Tenant::create([
                    'id' => $slug,
                    'status' => 'active',
                    'store_name' => self::SHOP_LABELS[$slug],
                    'tagline' => self::SHOP_TAGLINES[$slug],
                    'theme_color' => self::SHOP_THEME_COLORS[$slug],
                    'fashion_profile' => $slug,
                    'demo' => true,
                ]));
                $tenant->database()->makeCredentials();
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

            $tenants[$slug] = [
                'tenant' => $tenant->fresh(),
                'domain' => $domain,
                'database' => $directory.'/tenant-'.$slug.'.sqlite',
            ];
        }

        return $tenants;
    }

    private function assertDatabaseCreated(TenantDatabaseManager $manager, string $name): void
    {
        // Query the database manager again after creation; its state may have changed.
        if (! $manager->databaseExists($name)) {
            throw new RuntimeException("Could not create fashion tenant database [{$name}].");
        }
    }

    /**
     * @param  array<int, string>  $shops
     */
    private function ensureTenantDatabases(array $shops): void
    {
        foreach ($shops as $slug) {
            $tenant = Tenant::query()->findOrFail($slug);
            $databaseName = $tenant->database()->getName();
            $manager = $tenant->database()->manager();

            if (! $manager->databaseExists($databaseName)) {
                $manager->createDatabase($tenant);

                $this->assertDatabaseCreated($manager, $databaseName);
            }
        }

        $exitCode = Artisan::call('tenants:migrate', [
            '--tenants' => $shops,
            '--force' => true,
        ]);

        if ($exitCode !== 0) {
            throw new RuntimeException('Fashion tenant migrations failed: '.trim(Artisan::output()));
        }
    }

    /**
     * @param  array<int, string>  $shops
     * @return array<string, User>
     */
    private function seedUsers(string $passwordHash, array $shops): array
    {
        $users = [];

        foreach ($this->userSpecs($shops) as $spec) {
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
     * @param  array<string, array{tenant: Tenant, domain: string, database: string}>  $tenants
     * @param  array<string, User>  $users
     * @param  array<int, string>  $shops
     */
    private function seedMemberships(array $tenants, array $users, array $shops): void
    {
        foreach ($this->membershipSpecs($shops) as $spec) {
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
                'permissions' => null,
            ]);
        }
    }

    /**
     * @param  array<string, array{tenant: Tenant, domain: string, database: string}>  $tenants
     * @param  array<string, User>  $users
     * @param  array<int, string>  $shops
     */
    private function seedSubscriptions(array $tenants, array $users, Plan $plan, array $shops): void
    {
        foreach ($shops as $slug) {
            $owner = $users['owner.'.$slug.'@fashion.example.invalid'];

            $existing = Subscription::query()
                ->where('user_id', $owner->id)
                ->where('tenant_id', (string) $tenants[$slug]['tenant']->id)
                ->first();

            if ($existing !== null) {
                continue;
            }

            Subscription::create([
                'user_id' => $owner->id,
                'tenant_id' => (string) $tenants[$slug]['tenant']->id,
                'plan_id' => $plan->id,
                'status' => 'active',
                'starts_at' => now(),
                'ends_at' => now()->addMonth(),
                'trial_ends_at' => null,
            ]);
        }
    }

    /**
     * @param  array<string, array{tenant: Tenant, domain: string, database: string}>  $tenants
     */
    private function seedDefaultSitePages(array $tenants): void
    {
        foreach ($tenants as $info) {
            tenancy()->initialize($info['tenant']);

            try {
                app(TenantSitePageSeeder::class)->run();
            } finally {
                if (tenancy()->initialized) {
                    tenancy()->end();
                }
            }
        }
    }
}
