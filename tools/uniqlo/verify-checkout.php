<?php

declare(strict_types=1);

/**
 * Isolated checkout smoke verification for the two fashion demo shops.
 *
 * Copies the verified demo SQLite databases to a temporary directory and runs
 * the real storefront cart/checkout HTTP endpoints there. The original files are
 * never opened for writing and are hash-checked before and after the run.
 */

$backend = dirname(__DIR__, 2);
$sourceDir = $backend.'/storage/app/fashion-platform';
$shops = ['nep-studio', 'nhip-daily'];
$sourceFiles = array_merge(['central.sqlite'], array_map(fn (string $shop): string => 'tenant-'.$shop.'.sqlite', $shops));
$tempRoot = null;
$exitCode = 1;

$originalHashes = [];
$originalSizes = [];

function stop(string $message): never
{
    throw new RuntimeException($message);
}

function check(bool $condition, string $message): void
{
    if (! $condition) {
        stop($message);
    }
}

function money(float|int|string $value): string
{
    return number_format((float) $value, 2, '.', '');
}

function openSqlite(string $path): PDO
{
    return new PDO('sqlite:'.$path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}

function removeTree(string $path): void
{
    if (! is_dir($path)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($iterator as $item) {
        if ($item->isDir() && ! $item->isLink()) {
            @rmdir($item->getPathname());
        } else {
            @chmod($item->getPathname(), 0666);
            @unlink($item->getPathname());
        }
    }

    @rmdir($path);
}

try {
    // 1) Verify the source marker and create an isolated, byte-identical copy.
    check(is_dir($sourceDir), 'Missing fashion-platform source directory.');
    $markerPath = $sourceDir.'/.datn-fashion-platform.json';
    check(is_file($markerPath), 'Missing fashion-platform marker.');
    $marker = json_decode((string) file_get_contents($markerPath), true);
    check(
        is_array($marker)
            && ($marker['format'] ?? null) === 'datn-fashion-platform'
            && array_values($marker['shops'] ?? []) === $shops,
        'The source directory is not the verified fashion-platform demo directory.',
    );

    foreach ($sourceFiles as $file) {
        $sourcePath = $sourceDir.'/'.$file;
        check(is_file($sourcePath), "Missing source dataset file: {$file}.");
        $originalHashes[$file] = hash_file('sha256', $sourcePath);
        $originalSizes[$file] = filesize($sourcePath);
    }

    $tempRoot = sys_get_temp_dir().'/datn-fashion-checkout-smoke-'.bin2hex(random_bytes(6));
    $tempStorage = $tempRoot.'/storage';
    $tempPlatform = $tempStorage.'/app/fashion-platform';
    $tempDatabase = $tempRoot.'/database';
    $tempBootstrapCache = $tempRoot.'/bootstrap/cache';
    $tempEnvDir = $tempRoot.'/env';

    foreach ([
        $tempPlatform,
        $tempDatabase,
        $tempBootstrapCache,
        $tempEnvDir,
        $tempStorage.'/framework/cache',
        $tempStorage.'/framework/sessions',
        $tempStorage.'/framework/views',
        $tempStorage.'/logs',
    ] as $directory) {
        check(mkdir($directory, 0775, true) || is_dir($directory), "Cannot create scratch directory: {$directory}.");
    }

    file_put_contents($tempEnvDir.'/empty.env', '');

    foreach ($sourceFiles as $file) {
        $copyPath = $tempPlatform.'/'.$file;
        check(copy($sourceDir.'/'.$file, $copyPath), "Could not copy dataset file: {$file}.");
        check(hash_file('sha256', $copyPath) === $originalHashes[$file], "Copied dataset hash mismatch: {$file}.");
    }

    // 2) Explicit isolated testing environment. No .env file is loaded.
    $environment = [
        'APP_ENV' => 'testing',
        'APP_DEBUG' => 'false',
        'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
        'APP_URL' => 'http://localhost:8000',
        'APP_MAINTENANCE_DRIVER' => 'file',
        'DB_CONNECTION' => 'sqlite',
        'DB_DATABASE' => $tempPlatform.'/central.sqlite',
        'DB_URL' => '(null)',
        'TENANCY_TEMPLATE_CONNECTION' => 'sqlite',
        'TENANCY_ROOT_DOMAIN' => 'localhost',
        'TENANCY_PLATFORM_DOMAIN' => 'platform.localhost',
        'TENANCY_API_DOMAIN' => '(null)',
        'CACHE_STORE' => 'array',
        'QUEUE_CONNECTION' => 'sync',
        'SESSION_DRIVER' => 'array',
        'MAIL_MAILER' => 'array',
        'BROADCAST_CONNECTION' => 'null',
        'LOG_CHANNEL' => 'null',
        'LOG_DEPRECATIONS_CHANNEL' => 'null',
        'FILESYSTEM_DISK' => 'local',
        'SEMANTIC_SEARCH_ENABLED' => 'false',
        'SEMANTIC_INDEXING_ENABLED' => 'false',
        'SEPAY_BANK_HUB_ENABLED' => 'false',
        'SEPAY_BANK_HUB_SIMULATION_ENABLED' => 'false',
        'CUSTOMER_OTP_LOG' => 'false',
        'SANCTUM_LAST_USED_AT' => 'false',
        'TELESCOPE_ENABLED' => 'false',
        'PULSE_ENABLED' => 'false',
        'NIGHTWATCH_ENABLED' => 'false',
        'BCRYPT_ROUNDS' => '4',
        'APP_CONFIG_CACHE' => $tempBootstrapCache.'/config.php',
        'APP_ROUTES_CACHE' => $tempBootstrapCache.'/routes-v7.php',
        'APP_EVENTS_CACHE' => $tempBootstrapCache.'/events.php',
        'APP_SERVICES_CACHE' => $tempBootstrapCache.'/services.php',
        'APP_PACKAGES_CACHE' => $tempBootstrapCache.'/packages.php',
    ];

    foreach ($environment as $key => $value) {
        putenv($key.'='.$value);
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }

    require $backend.'/vendor/autoload.php';
    $app = require $backend.'/bootstrap/app.php';
    $app->addAbsoluteCachePathPrefix(strtoupper(substr($tempRoot, 0, 2)));
    $app->useStoragePath($tempStorage);
    $app->useDatabasePath($tempDatabase);
    $app->useEnvironmentPath($tempEnvDir);
    $app->loadEnvironmentFrom('empty.env');

    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $kernel->bootstrap();

    // Prove both central and tenant database connections resolve inside the scratch root.
    $tempPrefix = str_replace('\\', '/', $tempRoot).'/';
    $centralConfigPath = str_replace('\\', '/', (string) config('database.connections.sqlite.database'));
    check(str_starts_with($centralConfigPath, $tempPrefix), 'Central database connection escaped the scratch root.');

    foreach ($shops as $shop) {
        $resolvedTenantPath = realpath((string) $app->databasePath('../storage/app/fashion-platform/tenant-'.$shop.'.sqlite'));
        check(
            $resolvedTenantPath !== false && str_starts_with(str_replace('\\', '/', $resolvedTenantPath), $tempPrefix),
            "Tenant database connection escaped the scratch root for {$shop}.",
        );
    }

    $apiRequest = static function (string $shop, string $method, string $path, ?array $body = null, array $headers = []) use ($kernel): array {
        $url = 'http://'.$shop.'.localhost/api/'.$path;
        $request = Illuminate\Http\Request::create(
            $url,
            $method,
            [],
            [],
            [],
            ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
            $body === null ? null : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        );
        $request->headers->set('Accept', 'application/json');

        if ($body !== null) {
            $request->headers->set('Content-Type', 'application/json');
        }

        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        $response = $kernel->handle($request);
        $status = $response->getStatusCode();
        $decoded = json_decode((string) $response->getContent(), true);

        if (function_exists('tenancy') && tenancy()->initialized) {
            tenancy()->end();
        }

        return [$status, is_array($decoded) ? $decoded : []];
    };

    // Verify the copied central database is the expected isolated dataset.
    $centralCopy = openSqlite($tempPlatform.'/central.sqlite');
    $domains = $centralCopy->query('SELECT tenant_id, domain FROM domains')->fetchAll();
    $tenantRows = $centralCopy->query('SELECT id, data FROM tenants')->fetchAll();
    $centralCopy = null;
    $domainMap = [];

    foreach ($domains as $row) {
        $domainMap[$row['domain']] = $row['tenant_id'];
    }

    foreach ($shops as $shop) {
        check(($domainMap[$shop.'.localhost'] ?? null) === $shop, "Missing isolated domain for {$shop}.");
        $found = false;

        foreach ($tenantRows as $row) {
            if ($row['id'] === $shop) {
                $data = json_decode((string) $row['data'], true);
                $found = is_array($data) && ($data['fashion_profile'] ?? null) === $shop && ($data['demo'] ?? null) === true;
            }
        }

        check($found, "Missing isolated demo marker for {$shop}.");
    }

    $report = [];

    foreach ($shops as $shop) {
        $tenantDbPath = $tempPlatform.'/tenant-'.$shop.'.sqlite';
        check(is_file($tenantDbPath), "Missing copied tenant database for {$shop}.");
        $pdo = openSqlite($tenantDbPath);

        $variantStmt = $pdo->query("
            SELECT v.id, v.sku, v.price, v.stock_quantity, v.options_summary, p.name AS product_name, p.slug AS product_slug,
                (SELECT av.value FROM variant_attribute_values vav
                    JOIN attribute_values av ON av.id = vav.attribute_value_id
                    JOIN attributes a ON a.id = vav.attribute_id
                    WHERE vav.variant_id = v.id AND a.code = 'color' LIMIT 1) AS color_internal,
                (SELECT av.label FROM variant_attribute_values vav
                    JOIN attribute_values av ON av.id = vav.attribute_value_id
                    JOIN attributes a ON a.id = vav.attribute_id
                    WHERE vav.variant_id = v.id AND a.code = 'color' LIMIT 1) AS color_label,
                (SELECT av.color_code FROM variant_attribute_values vav
                    JOIN attribute_values av ON av.id = vav.attribute_value_id
                    JOIN attributes a ON a.id = vav.attribute_id
                    WHERE vav.variant_id = v.id AND a.code = 'color' LIMIT 1) AS color_hex,
                (SELECT av.value FROM variant_attribute_values vav
                    JOIN attribute_values av ON av.id = vav.attribute_value_id
                    JOIN attributes a ON a.id = vav.attribute_id
                    WHERE vav.variant_id = v.id AND a.code = 'size' LIMIT 1) AS size_value
            FROM product_variants v
            JOIN products p ON p.id = v.product_id
            WHERE v.is_active = 1 AND p.is_active = 1 AND v.stock_quantity >= 2
                AND EXISTS (SELECT 1 FROM variant_attribute_values vav JOIN attributes a ON a.id = vav.attribute_id WHERE vav.variant_id = v.id AND a.code = 'color')
                AND EXISTS (SELECT 1 FROM variant_attribute_values vav JOIN attributes a ON a.id = vav.attribute_id WHERE vav.variant_id = v.id AND a.code = 'size')
            ORDER BY v.id LIMIT 1
        ");
        $variant = $variantStmt->fetch();
        $variantStmt->closeCursor();
        unset($variantStmt);
        check(is_array($variant), "No in-stock size+color variant found for {$shop}.");

        $soldOutStmt = $pdo->query("
            SELECT v.id, v.sku, v.stock_quantity
            FROM product_variants v
            JOIN products p ON p.id = v.product_id
            WHERE v.is_active = 1 AND p.is_active = 1 AND v.stock_quantity <= 0
            ORDER BY v.id LIMIT 1
        ");
        $soldOut = $soldOutStmt->fetch();
        $soldOutStmt->closeCursor();
        unset($soldOutStmt);
        check(is_array($soldOut), "No sold-out variant found for {$shop}.");

        $quantity = 2;
        $variantId = (int) $variant['id'];
        $variantSku = (string) $variant['sku'];
        $stockBefore = (int) $variant['stock_quantity'];
        check($stockBefore >= $quantity, "Insufficient stock for selected smoke variant in {$shop}.");
        check(is_string($variant['color_label']) && $variant['color_label'] !== '', "Selected variant lacks color label in {$shop}.");
        check(is_string($variant['size_value']) && $variant['size_value'] !== '', "Selected variant lacks size in {$shop}.");
        $expectedUnit = money($variant['price']);
        $expectedTotal = money((float) $variant['price'] * $quantity);
        $beforeOrders = (int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn();

        // Add an in-stock selected color+size SKU through the real cart endpoint.
        $sessionId = 'checkout-smoke-'.$shop.'-'.bin2hex(random_bytes(8));
        [$status, $cartJson] = $apiRequest($shop, 'POST', 'cart/items', [
            'variant_id' => $variantId,
            'quantity' => $quantity,
        ], ['X-Cart-Session' => $sessionId]);

        check($status === 200, "Cart add failed for {$shop} (HTTP {$status}).");
        $items = $cartJson['data']['items'] ?? [];
        check(is_array($items) && count($items) === 1, "Cart response shape mismatch for {$shop}.");
        check((int) ($items[0]['variant_id'] ?? 0) === $variantId, "Cart item variant mismatch for {$shop}.");
        check((int) ($items[0]['quantity'] ?? 0) === $quantity, "Cart item quantity mismatch for {$shop}.");

        $cartRow = $pdo->query('SELECT id FROM carts WHERE session_id = '.$pdo->quote($sessionId))->fetch();
        check(is_array($cartRow), "Cart row was not created for {$shop}.");
        $cartId = (int) $cartRow['id'];

        // COD checkout with synthetic data and deliberately wrong client-side money hints.
        $checkoutPayload = [
            'session_id' => $sessionId,
            'customer_name' => 'Checkout Smoke '.$shop,
            'customer_phone' => $shop === 'nep-studio' ? '0900000001' : '0900000002',
            'customer_email' => 'checkout-smoke-'.$shop.'@example.test',
            'shipping_address' => [
                'address' => '1 Duong Kiem Thu',
                'city' => 'Ho Chi Minh',
                'district' => 'Quan 1',
                'ward' => 'Ben Nghe',
            ],
            'payment_method' => 'cod',
            'price' => 1,
            'unit_price' => 1,
            'total' => 2,
        ];

        [$status, $checkoutJson] = $apiRequest($shop, 'POST', 'checkout', $checkoutPayload);
        check($status === 201, "COD checkout failed for {$shop} (HTTP {$status}).");

        $orderData = $checkoutJson['data'] ?? [];
        $orderNumber = $orderData['order_number'] ?? null;
        check(is_string($orderNumber) && $orderNumber !== '', "Checkout response missing order number for {$shop}.");
        check(($orderData['payment_method'] ?? null) === 'cod', "Order payment method mismatch for {$shop}.");
        check(($orderData['status'] ?? null) === 'open', "Unexpected order status for {$shop}.");
        check(($orderData['fulfillment_status'] ?? null) === 'unfulfilled', "Order should remain unfulfilled for {$shop}.");
        check(money($orderData['subtotal'] ?? 0) === $expectedTotal, "Checkout subtotal mismatch for {$shop}.");
        check(money($orderData['grand_total'] ?? 0) === $expectedTotal, "Checkout grand total mismatch for {$shop}.");

        $orderItems = $orderData['items'] ?? [];
        check(is_array($orderItems) && count($orderItems) === 1, "Checkout order item count mismatch for {$shop}.");
        $item = $orderItems[0];
        check((int) ($item['variant_id'] ?? 0) === $variantId, "Checkout order item variant mismatch for {$shop}.");
        check(($item['sku'] ?? null) === $variantSku, "Checkout order item SKU mismatch for {$shop}.");
        check(money($item['price'] ?? 0) === $expectedUnit, "Checkout order item price mismatch for {$shop}.");
        check(money($item['total'] ?? 0) === $expectedTotal, "Checkout order item total mismatch for {$shop}.");
        check(($item['options_snapshot']['color'] ?? null) === $variant['color_label'], "Order item color snapshot mismatch for {$shop}.");
        check(($item['options_snapshot']['size'] ?? null) === $variant['size_value'], "Order item size snapshot mismatch for {$shop}.");

        // Database assertions on the disposable tenant copy.
        $orderRowStmt = $pdo->prepare('SELECT * FROM orders WHERE order_number = ?');
        $orderRowStmt->execute([$orderNumber]);
        $orderRow = $orderRowStmt->fetch();
        check(is_array($orderRow), "Order row missing for {$shop}.");
        check((string) $orderRow['payment_method'] === 'cod', "Stored payment method mismatch for {$shop}.");
        check((string) $orderRow['status'] === 'open', "Stored order status mismatch for {$shop}.");
        check(money($orderRow['grand_total']) === $expectedTotal, "Stored grand total mismatch for {$shop}.");

        $itemRows = $pdo->query('SELECT * FROM order_items WHERE order_id = '.(int) $orderRow['id'])->fetchAll();
        check(count($itemRows) === 1, "Stored order item count mismatch for {$shop}.");
        $storedItem = $itemRows[0];
        check((int) $storedItem['variant_id'] === $variantId, "Stored order item variant mismatch for {$shop}.");
        check((string) $storedItem['sku'] === $variantSku, "Stored order item SKU mismatch for {$shop}.");
        check((int) $storedItem['quantity'] === $quantity, "Stored order item quantity mismatch for {$shop}.");
        check(money($storedItem['price']) === $expectedUnit, "Stored order item price mismatch for {$shop}.");
        check(money($storedItem['total']) === $expectedTotal, "Stored order item total mismatch for {$shop}.");
        $storedOptions = json_decode((string) $storedItem['options_snapshot'], true);
        check(is_array($storedOptions), "Stored order item options snapshot is invalid for {$shop}.");
        check(($storedOptions['color'] ?? null) === $variant['color_label'], "Stored order item color mismatch for {$shop}.");
        check(($storedOptions['size'] ?? null) === $variant['size_value'], "Stored order item size mismatch for {$shop}.");

        $stockAfter = (int) $pdo->query('SELECT stock_quantity FROM product_variants WHERE id = '.$variantId)->fetchColumn();
        check($stockAfter === $stockBefore - $quantity, "Stock decrement mismatch for {$shop}: {$stockBefore} -> {$stockAfter}.");
        $levels = $pdo->query('SELECT on_hand, committed, available FROM inventory_levels WHERE variant_id = '.$variantId)->fetchAll();
        check(count($levels) >= 1, "Inventory level was not created for {$shop}.");
        check((int) $levels[0]['available'] === $stockBefore - $quantity, "Inventory available mismatch for {$shop}.");
        check($pdo->query('SELECT COUNT(*) FROM carts WHERE id = '.$cartId)->fetchColumn() == 0, "Cart was not cleared for {$shop}.");
        check($pdo->query('SELECT COUNT(*) FROM cart_items WHERE cart_id = '.$cartId)->fetchColumn() == 0, "Cart items were not cleared for {$shop}.");
        check((int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn() === $beforeOrders + 1, "Order count delta mismatch for {$shop}.");

        // Sold-out SKU must be rejected on both cart add and checkout.
        $soldOutVariantId = (int) $soldOut['id'];
        $soldOutSession = 'soldout-smoke-'.$shop.'-'.bin2hex(random_bytes(8));
        [$soldOutCartStatus, $soldOutCartJson] = $apiRequest($shop, 'POST', 'cart/items', [
            'variant_id' => $soldOutVariantId,
            'quantity' => 1,
        ], ['X-Cart-Session' => $soldOutSession]);
        check($soldOutCartStatus === 422, "Sold-out cart add should return 422 for {$shop}, got {$soldOutCartStatus}.");
        $soldOutMessage = (string) ($soldOutCartJson['message'] ?? '');
        check(str_contains($soldOutMessage, 'tồn kho'), "Sold-out cart add message unexpected for {$shop}.");
        check($pdo->query('SELECT COUNT(*) FROM carts WHERE session_id = '.$pdo->quote($soldOutSession))->fetchColumn() == 0, "Sold-out cart add should not create a cart for {$shop}.");
        check((int) $pdo->query('SELECT stock_quantity FROM product_variants WHERE id = '.$soldOutVariantId)->fetchColumn() === 0, "Sold-out stock changed for {$shop}.");

        $pdo->prepare('INSERT INTO carts (session_id, created_at, updated_at) VALUES (?, ?, ?)')
            ->execute([$soldOutSession, date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
        $craftedCartId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, created_at, updated_at) VALUES (?, ?, 1, ?, ?)')
            ->execute([$craftedCartId, $soldOutVariantId, date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);

        $ordersBeforeSoldOutCheckout = (int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn();
        [$soldOutCheckoutStatus, $soldOutCheckoutJson] = $apiRequest($shop, 'POST', 'checkout', [
            'session_id' => $soldOutSession,
            'customer_name' => 'Checkout Smoke '.$shop.' Sold Out',
            'customer_phone' => $shop === 'nep-studio' ? '0900000011' : '0900000012',
            'customer_email' => 'soldout-smoke-'.$shop.'@example.test',
            'shipping_address' => [
                'address' => '2 Duong Kiem Thu',
                'city' => 'Ho Chi Minh',
                'district' => 'Quan 1',
                'ward' => 'Ben Nghe',
            ],
            'payment_method' => 'cod',
        ]);
        check($soldOutCheckoutStatus === 422, "Sold-out checkout should return 422 for {$shop}, got {$soldOutCheckoutStatus}.");
        $soldOutCheckoutMessage = (string) ($soldOutCheckoutJson['message'] ?? '');
        check(str_contains($soldOutCheckoutMessage, 'không đủ tồn kho'), "Sold-out checkout message unexpected for {$shop}.");
        check((int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn() === $ordersBeforeSoldOutCheckout, "Sold-out checkout created an order for {$shop}.");
        check((int) $pdo->query('SELECT stock_quantity FROM product_variants WHERE id = '.$soldOutVariantId)->fetchColumn() === 0, "Sold-out checkout changed stock for {$shop}.");

        $report[$shop] = [
            'variant_id' => $variantId,
            'sku' => $variantSku,
            'color' => $variant['color_label'],
            'size' => $variant['size_value'],
            'quantity' => $quantity,
            'unit_price' => $expectedUnit,
            'subtotal' => $expectedTotal,
            'stock_before' => $stockBefore,
            'stock_after' => $stockAfter,
            'order_number' => $orderNumber,
            'sold_out_variant_id' => $soldOutVariantId,
            'sold_out_sku' => $soldOut['sku'],
            'sold_out_cart_status' => $soldOutCartStatus,
            'sold_out_checkout_status' => $soldOutCheckoutStatus,
        ];

        $pdo = null;
        unset($orderRowStmt, $pdo);
    }

    // 3) Confirm the original source files were not changed.
    foreach ($sourceFiles as $file) {
        $sourcePath = $sourceDir.'/'.$file;
        clearstatcache(true, $sourcePath);
        check(hash_file('sha256', $sourcePath) === $originalHashes[$file], "Original dataset changed: {$file}.");
        check(filesize($sourcePath) === $originalSizes[$file], "Original dataset size changed: {$file}.");
    }

    foreach ($report as $shop => $row) {
        echo sprintf(
            "%s: PASS variant=%d sku=%s color=%s size=%s qty=%d unit=%s total=%s stock=%d->%d order=%s sold_out=%s cart=%d checkout=%d\n",
            $shop,
            $row['variant_id'],
            $row['sku'],
            $row['color'],
            $row['size'],
            $row['quantity'],
            $row['unit_price'],
            $row['subtotal'],
            $row['stock_before'],
            $row['stock_after'],
            $row['order_number'],
            $row['sold_out_sku'],
            $row['sold_out_cart_status'],
            $row['sold_out_checkout_status'],
        );
    }

    $exitCode = 0;
} catch (Throwable $exception) {
    fwrite(STDERR, 'FAILED: '.$exception->getMessage().PHP_EOL);
    $exitCode = 1;
} finally {
    if (isset($app)) {
        try {
            if (function_exists('tenancy') && tenancy()->initialized) {
                tenancy()->end();
            }

            foreach (array_keys((array) $app['config']->get('database.connections', [])) as $connection) {
                $app['db']->purge($connection);
            }
        } catch (Throwable) {
            // Best-effort cleanup only.
        }
    }

    if ($tempRoot !== null) {
        removeTree($tempRoot);
    }
}

exit($exitCode);
