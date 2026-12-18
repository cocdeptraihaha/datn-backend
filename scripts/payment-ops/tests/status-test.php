<?php

declare(strict_types=1);

/**
 * Focused regression check for scripts/payment-ops/ops.php status output.
 *
 * Runs the probe against an isolated SQLite file with fake Bank Hub secrets and
 * asserts the output is boolean-only, reports route readiness, and never leaks
 * configured secret values. No repository files or shared databases are used.
 */
$root = dirname(__DIR__, 3);
$script = __DIR__.'/../ops.php';
$database = tempnam(sys_get_temp_dir(), 'datn-payment-ops-');

if ($database === false) {
    fwrite(STDERR, "failed to create temporary sqlite path\n");
    exit(1);
}

$secrets = [
    'secret-client-id-value',
    'secret-client-secret-value',
    'secret-ipn-key-value',
];

$env = array_merge(
    getenv() ?: [],
    $_ENV,
    [
        'APP_ENV' => 'testing',
        'DB_CONNECTION' => 'sqlite',
        'DB_DATABASE' => $database,
        'DB_URL' => '',
        'CACHE_STORE' => 'array',
        'SESSION_DRIVER' => 'array',
        'QUEUE_CONNECTION' => 'sync',
        'SEPAY_BANK_HUB_ENABLED' => 'true',
        'SEPAY_BANK_HUB_SIMULATION_ENABLED' => 'true',
        'SEPAY_CLIENT_ID' => $secrets[0],
        'SEPAY_CLIENT_SECRET' => $secrets[1],
        'SEPAY_BANK_HUB_IPN_KEY' => $secrets[2],
    ],
);

$pipes = [];
$process = proc_open(
    [PHP_BINARY, $script, 'status'],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes,
    $root,
    $env,
);

$cleanup = static function () use ($database): void {
    @unlink($database);
};

if (! is_resource($process)) {
    $cleanup();
    fwrite(STDERR, "failed to start status probe\n");
    exit(1);
}

$stdout = stream_get_contents($pipes[1]);
$stderr = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$exitCode = proc_close($process);
$cleanup();

$errors = [];

if ($exitCode !== 0) {
    $errors[] = 'exit code was '.$exitCode;
}

$lines = preg_split('/\r?\n/', trim((string) $stdout)) ?: [];
$values = [];

foreach ($lines as $line) {
    if ($line === '') {
        continue;
    }

    if (preg_match('/^([a-z0-9_]+)=(yes|no)$/', $line, $matches) !== 1) {
        $errors[] = 'non-boolean output line';

        continue;
    }

    $values[$matches[1]] = $matches[2];
}

$expected = [
    'laravel_runtime' => 'yes',
    'bank_hub_config_enabled' => 'yes',
    'bank_hub_config_simulation' => 'yes',
    'bank_hub_credentials_present' => 'yes',
    'bank_hub_ipn_key_present' => 'yes',
    'bank_hub_effective_enabled' => 'yes',
    'bank_hub_effective_simulation' => 'yes',
    'central_migrations_ready' => 'no',
    'central_bank_hub_connections_table' => 'no',
    'qa_tenant_resolved' => 'no',
    'tenant_migrations_ready' => 'no',
    'tenant_bank_hub_payments_table' => 'no',
    'route_ipn_ready' => 'yes',
    'route_availability_ready' => 'yes',
    'route_simulation_ready' => 'yes',
];

foreach ($expected as $key => $value) {
    if (! array_key_exists($key, $values)) {
        $errors[] = 'missing key '.$key;
    } elseif ($values[$key] !== $value) {
        $errors[] = $key.' expected '.$value.' got '.$values[$key];
    }
}

foreach ($secrets as $secret) {
    if (str_contains((string) $stdout, $secret) || str_contains((string) $stderr, $secret)) {
        $errors[] = 'secret value leaked in output';
    }
}

if ($stderr !== '') {
    $errors[] = 'unexpected stderr output';
}

if ($errors !== []) {
    foreach ($errors as $error) {
        fwrite(STDERR, $error."\n");
    }

    exit(1);
}

echo "payment-ops status contract ok\n";
