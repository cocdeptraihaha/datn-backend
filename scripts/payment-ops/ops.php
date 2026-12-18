<?php

declare(strict_types=1);

use App\Models\Tenant;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Support\Facades\DB;

const PAYMENT_QA_TENANT_IDENTIFIER = 'nep-nha-qa17';
const PAYMENT_QA_TENANT_HOST = 'nep-nha-qa17.localhost';

function paymentFail(string $code, int $exitCode = 1): never
{
    fwrite(STDERR, 'error='.$code."\n");
    exit($exitCode);
}

function paymentBool(string $key, bool $value): void
{
    echo $key.'='.($value ? 'yes' : 'no')."\n";
}

function paymentFlag(mixed $value): bool
{
    if (is_bool($value)) {
        return $value;
    }

    if ($value === null) {
        return false;
    }

    return filter_var($value, FILTER_VALIDATE_BOOLEAN);
}

function paymentEndTenancy(): void
{
    try {
        if (function_exists('tenancy') && tenancy()->initialized) {
            tenancy()->end();
        }
    } catch (Throwable) {
        // Best effort cleanup; only booleans are reported.
    }
}

function paymentEmitDefaults(): void
{
    $keys = [
        'laravel_runtime',
        'bank_hub_config_enabled',
        'bank_hub_config_simulation',
        'bank_hub_credentials_present',
        'bank_hub_ipn_key_present',
        'bank_hub_effective_enabled',
        'bank_hub_effective_simulation',
        'central_migrations_ready',
        'central_bank_hub_connections_table',
        'qa_tenant_resolved',
        'tenant_migrations_ready',
        'tenant_bank_hub_payments_table',
        'route_ipn_ready',
        'route_availability_ready',
        'route_simulation_ready',
    ];

    foreach ($keys as $key) {
        paymentBool($key, false);
    }
}

/**
 * @return array<int, string>
 */
function paymentMigrationFiles(string $directory): array
{
    $files = glob(rtrim($directory, '/').'/*.php') ?: [];

    return array_map(static fn (string $file): string => basename($file, '.php'), $files);
}

function paymentMigrationsReady(string $directory): bool
{
    $expected = paymentMigrationFiles($directory);

    if ($expected === []) {
        return false;
    }

    $connection = DB::connection();

    if (! $connection->getSchemaBuilder()->hasTable('migrations')) {
        return false;
    }

    $ran = $connection->table('migrations')->pluck('migration')->all();
    $missing = array_diff($expected, $ran);

    return $missing === [];
}

function paymentResolveQaTenant(): ?Tenant
{
    $tenant = Tenant::query()->find(PAYMENT_QA_TENANT_IDENTIFIER);

    if ($tenant !== null) {
        return $tenant;
    }

    $rootDomain = (string) config('tenancy.root_domain', 'localhost');
    $domains = array_values(array_unique([
        PAYMENT_QA_TENANT_HOST,
        PAYMENT_QA_TENANT_IDENTIFIER.'.'.$rootDomain,
    ]));

    return Tenant::query()
        ->whereHas('domains', function (EloquentBuilder $query) use ($domains): void {
            $query->whereIn('domain', $domains);
        })
        ->first();
}

function paymentRouteReady(string $uri, string $method): bool
{
    try {
        foreach (app('router')->getRoutes() as $route) {
            if ($route->uri() === $uri && in_array($method, $route->methods(), true)) {
                return true;
            }
        }
    } catch (Throwable) {
        return false;
    }

    return false;
}

function paymentStatus(): int
{
    try {
        $root = getcwd();
        require $root.'/vendor/autoload.php';
        $app = require $root.'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
    } catch (Throwable) {
        paymentEmitDefaults();

        return 0;
    }

    paymentBool('laravel_runtime', true);

    $config = $app->make('config');
    $bankHub = $config->get('services.sepay_bank_hub', []);
    $bankHub = is_array($bankHub) ? $bankHub : [];

    $configEnabled = paymentFlag($bankHub['enabled'] ?? false);
    $configSimulation = paymentFlag($bankHub['simulation_enabled'] ?? false);
    $clientId = is_scalar($bankHub['client_id'] ?? null) ? trim((string) $bankHub['client_id']) : '';
    $clientSecret = is_scalar($bankHub['client_secret'] ?? null) ? trim((string) $bankHub['client_secret']) : '';
    $ipnKey = is_scalar($bankHub['ipn_key'] ?? null) ? trim((string) $bankHub['ipn_key']) : '';
    $credentialsPresent = $clientId !== '' && $clientSecret !== '';
    $ipnKeyPresent = $ipnKey !== '';
    $effectiveEnabled = $configEnabled && $credentialsPresent && $ipnKeyPresent;
    // BankHubService::simulationEnabled() only allows the fixed sandbox base URL.
    $effectiveSimulation = $configSimulation && $effectiveEnabled;

    paymentBool('bank_hub_config_enabled', $configEnabled);
    paymentBool('bank_hub_config_simulation', $configSimulation);
    paymentBool('bank_hub_credentials_present', $credentialsPresent);
    paymentBool('bank_hub_ipn_key_present', $ipnKeyPresent);
    paymentBool('bank_hub_effective_enabled', $effectiveEnabled);
    paymentBool('bank_hub_effective_simulation', $effectiveSimulation);

    try {
        paymentEndTenancy();
        paymentBool('central_migrations_ready', paymentMigrationsReady($root.'/database/migrations'));
        paymentBool(
            'central_bank_hub_connections_table',
            DB::connection()->getSchemaBuilder()->hasTable('bank_hub_connections')
        );
    } catch (Throwable) {
        paymentBool('central_migrations_ready', false);
        paymentBool('central_bank_hub_connections_table', false);
    }

    $tenantResolved = false;
    $tenantMigrationsReady = false;
    $tenantPaymentsTable = false;

    try {
        paymentEndTenancy();
        $tenant = paymentResolveQaTenant();

        if ($tenant !== null) {
            $tenantResolved = true;

            try {
                tenancy()->initialize($tenant);

                try {
                    $tenantMigrationsReady = paymentMigrationsReady($root.'/database/migrations/tenant');
                } catch (Throwable) {
                    $tenantMigrationsReady = false;
                }

                try {
                    $tenantPaymentsTable = DB::connection()
                        ->getSchemaBuilder()
                        ->hasTable('bank_hub_payments');
                } catch (Throwable) {
                    $tenantPaymentsTable = false;
                }
            } catch (Throwable) {
                $tenantMigrationsReady = false;
                $tenantPaymentsTable = false;
            } finally {
                paymentEndTenancy();
            }
        }
    } catch (Throwable) {
        $tenantResolved = false;
    } finally {
        paymentEndTenancy();
    }

    paymentBool('qa_tenant_resolved', $tenantResolved);
    paymentBool('tenant_migrations_ready', $tenantMigrationsReady);
    paymentBool('tenant_bank_hub_payments_table', $tenantPaymentsTable);

    paymentBool('route_ipn_ready', paymentRouteReady('api/webhooks/sepay-bank-hub', 'POST'));
    paymentBool('route_availability_ready', paymentRouteReady('api/checkout/sepay-bank-hub', 'GET'));
    paymentBool('route_simulation_ready', paymentRouteReady('api/checkout/sepay-bank-hub/simulate', 'POST'));

    return 0;
}

$root = realpath(dirname(__DIR__, 2));

if ($root === false) {
    paymentFail('app_root_invalid');
}

$autoload = $root.'/vendor/autoload.php';
$bootstrap = $root.'/bootstrap/app.php';
$artisan = $root.'/artisan';

if (! is_file($autoload) || ! is_file($bootstrap) || ! is_file($artisan)) {
    paymentFail('app_root_incomplete');
}

$command = (string) ($argv[1] ?? '');

switch ($command) {
    case 'status':
        exit(paymentStatus());

    default:
        paymentFail('unknown_command');
}
