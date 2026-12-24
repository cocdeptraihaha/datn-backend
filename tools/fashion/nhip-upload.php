<?php

declare(strict_types=1);

/**
 * Standalone NHỊP Daily 40 catalog uploader (prepared; do not run until approved).
 * - No Laravel/app boot, no DB, no installs, no git.
 * - Reads backend/.env only through Dotenv::createArrayBacked().
 * - Never prints secrets.
 * - Requires ready/storefront.json (supplied later) and rewrites relative paths,
 *   __BASE__/ placeholders, and old live catalog URLs to the new R2 public base.
 * - Conditional PutObject (IfNoneMatch: *) into a NEW random catalogs/nhip40-.../ prefix.
 * - Uploads storefront.json before catalog.json; catalog.json is last.
 * - Verifies remote SHA-256 and public HTTPS links.
 */

require __DIR__ . '/../../vendor/autoload.php';

use Aws\S3\S3Client;
use Dotenv\Dotenv;
use GuzzleHttp\Client as HttpClient;

function fail(string $message): never
{
    fwrite(STDERR, "UPLOAD BLOCKED: {$message}\n");
    exit(1);
}

/**
 * Rewrite one storefront string to the new R2 public base when it is a relative
 * asset path, __BASE__ placeholder, or an old live catalog URL.
 */
function rewriteStorefrontString(string $value, string $publicBase, string $publicBaseRoot, int &$changes): string
{
    $s = trim($value);
    if ($s === '') {
        return $value;
    }

    if ($s === '__BASE__') {
        $changes++;
        return rtrim($publicBase, '/');
    }

    if (str_starts_with($s, '__BASE__/')) {
        $rest = substr($s, strlen('__BASE__/'));
        if (preg_match('#^catalogs/[^/]+/(.+)$#', $rest, $m) === 1) {
            $rest = $m[1];
        }
        $changes++;
        return $publicBase . ltrim($rest, '/');
    }

    // Relative old catalog path, e.g. catalogs/livo40-old/images/x.webp
    if (preg_match('#^(?:\./)?/?catalogs/[^/]+/?$#', $s) === 1) {
        $changes++;
        return rtrim($publicBase, '/');
    }
    if (preg_match('#^(?:\./)?/?catalogs/[^/]+/(.+)$#', $s, $m) === 1) {
        $changes++;
        return $publicBase . ltrim($m[1], '/');
    }

    // Known relative asset paths.
    if (preg_match('#^(?:\./)?/?(?:(?:images|banners)/[A-Za-z0-9._/-]+|(?:catalog|storefront)\.json|LICENSE)$#', $s) === 1) {
        $changes++;
        return $publicBase . ltrim(preg_replace('#^\./#', '', $s), '/');
    }

    // Any old live URL that contains /catalogs/<prefix>/...
    if (preg_match('#^https?://[^/]+/catalogs/[^/]+/?$#i', $s) === 1) {
        $changes++;
        return rtrim($publicBase, '/');
    }
    if (preg_match('#^https?://[^/]+/catalogs/[^/]+/(.+)$#i', $s, $m) === 1) {
        $changes++;
        return $publicBase . ltrim($m[1], '/');
    }

    // Existing live R2 public root (with or without old catalog prefix).
    if ($s === $publicBaseRoot) {
        $changes++;
        return rtrim($publicBase, '/');
    }
    if (str_starts_with($s, $publicBaseRoot . '/')) {
        $rest = substr($s, strlen($publicBaseRoot) + 1);
        if (preg_match('#^catalogs/[^/]+/(.+)$#', $rest, $m) === 1) {
            $rest = $m[1];
        }
        $changes++;
        return $publicBase . ltrim($rest, '/');
    }

    return $value;
}

function rewriteStorefrontValue(mixed $value, string $publicBase, string $publicBaseRoot, int &$changes): mixed
{
    if (is_string($value)) {
        return rewriteStorefrontString($value, $publicBase, $publicBaseRoot, $changes);
    }
    if (is_array($value)) {
        foreach ($value as $key => $item) {
            $value[$key] = rewriteStorefrontValue($item, $publicBase, $publicBaseRoot, $changes);
        }
        return $value;
    }
    if (is_object($value)) {
        foreach (get_object_vars($value) as $key => $item) {
            $value->{$key} = rewriteStorefrontValue($item, $publicBase, $publicBaseRoot, $changes);
        }
        return $value;
    }
    return $value;
}

$backendDir = dirname(__DIR__, 2);
$outDir = $backendDir . '/storage/app/nhip40';
$readyDir = $outDir . '/ready';
$catalogPath = $readyDir . '/catalog.json';
$storefrontPath = $readyDir . '/storefront.json';
$reportPath = $outDir . '/upload-report.json';
$oldHost = 'pub-9adae20672074810a6136d2c7368d227.r2.dev';

$sensitive = [];

try {
    $env = Dotenv::createArrayBacked($backendDir)->safeLoad();
    $required = ['R2_ACCESS_KEY_ID', 'R2_SECRET_ACCESS_KEY', 'R2_BUCKET', 'R2_ENDPOINT', 'R2_PUBLIC_URL'];
    $missing = [];
    foreach ($required as $name) {
        if (!isset($env[$name]) || !is_string($env[$name]) || trim($env[$name]) === '') {
            $missing[] = $name;
        }
    }
    if ($missing !== []) {
        fail('missing required R2 variable names: ' . implode(', ', $missing));
    }

    $accessKey = trim($env['R2_ACCESS_KEY_ID']);
    $secretKey = trim($env['R2_SECRET_ACCESS_KEY']);
    $bucket = trim($env['R2_BUCKET']);
    $endpoint = rtrim(trim($env['R2_ENDPOINT']), '/');
    $publicBaseRoot = rtrim(trim($env['R2_PUBLIC_URL']), '/');
    $region = isset($env['R2_REGION']) && trim((string) $env['R2_REGION']) !== '' ? trim($env['R2_REGION']) : 'auto';
    $sensitive = [$accessKey, $secretKey];

    if (!str_starts_with(strtolower($endpoint), 'https://')) {
        fail('R2_ENDPOINT must use HTTPS');
    }
    if (!str_starts_with(strtolower($publicBaseRoot), 'https://')) {
        fail('R2_PUBLIC_URL must use HTTPS');
    }
    if (!is_file($catalogPath)) {
        fail('ready/catalog.json is missing');
    }
    if (!is_file($storefrontPath)) {
        fail('ready/storefront.json is required before upload (supplied later)');
    }

    $catalogRaw = file_get_contents($catalogPath);
    $storefrontRaw = file_get_contents($storefrontPath);
    if ($catalogRaw === false || $storefrontRaw === false) {
        fail('could not read ready/catalog.json or ready/storefront.json');
    }
    $catalog = json_decode($catalogRaw, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($catalog) || !isset($catalog['categories'], $catalog['products'], $catalog['meta'], $catalog['banners'])) {
        fail('ready/catalog.json is missing expected NHỊP keys');
    }
    if (!is_array($catalog['banners']) || array_keys($catalog['banners']) !== ['nhip-daily'] || !is_array($catalog['banners']['nhip-daily']) || count($catalog['banners']['nhip-daily']) !== 6) {
        fail('ready/catalog.json must contain banners only for nhip-daily with 6 relative paths');
    }
    if (!empty($catalog['meta']['uploadPrefix'])) {
        fail('ready/catalog.json was already finalized with a prefix; refusing to reuse/overwrite it');
    }
    if (count($catalog['products']) !== 40) {
        fail('catalog must contain exactly 40 products');
    }

    $prefixNoSlash = 'catalogs/nhip40-' . bin2hex(random_bytes(5));
    $prefix = $prefixNoSlash . '/';
    $publicBase = $publicBaseRoot . '/' . $prefix;
    $catalogPublicUrl = $publicBase . 'catalog.json';
    $storefrontPublicUrl = $publicBase . 'storefront.json';
    $licensePublicUrl = $publicBase . 'LICENSE';

    // Finalize catalog URLs including bannerUrls.nhip-daily (array).
    $catalog['meta']['uploadPrefix'] = $prefix;
    $catalog['meta']['publicBaseUrl'] = $publicBase;
    $catalog['meta']['catalogPublicUrl'] = $catalogPublicUrl;
    $catalog['meta']['storefrontPublicUrl'] = $storefrontPublicUrl;
    if (isset($catalog['license']) && is_array($catalog['license'])) {
        $catalog['license']['publicUrl'] = $licensePublicUrl;
    }
    foreach ($catalog['categories'] as &$category) {
        if (is_array($category) && isset($category['image']) && is_string($category['image']) && $category['image'] !== '') {
            $category['imageUrl'] = $publicBase . ltrim($category['image'], '/');
        }
    }
    unset($category);
    foreach ($catalog['products'] as &$product) {
        if (!is_array($product)) {
            continue;
        }
        if (isset($product['image']) && is_string($product['image']) && $product['image'] !== '') {
            $product['imageUrl'] = $publicBase . ltrim($product['image'], '/');
        }
        if (isset($product['variants']) && is_array($product['variants'])) {
            foreach ($product['variants'] as &$variant) {
                if (is_array($variant) && isset($variant['image']) && is_string($variant['image']) && $variant['image'] !== '') {
                    $variant['imageUrl'] = $publicBase . ltrim($variant['image'], '/');
                }
            }
            unset($variant);
        }
    }
    unset($product);
    $bannerUrls = [];
    foreach ($catalog['banners']['nhip-daily'] as $bannerRelative) {
        if (!is_string($bannerRelative) || preg_match('#^banners/nhip-daily/(?:hero|promo1|promo2|look1|look2|look3)\.webp$#', $bannerRelative) !== 1) {
            fail('invalid nhip-daily banner relative path in catalog');
        }
        $bannerUrls[] = $publicBase . ltrim($bannerRelative, '/');
    }
    $catalog['bannerUrls'] = ['nhip-daily' => $bannerUrls];
    $finalCatalogJson = json_encode($catalog, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    $finalCatalogBytes = strlen($finalCatalogJson);
    $finalCatalogHash = hash('sha256', $finalCatalogJson);
    if (str_contains($finalCatalogJson, '__BASE__') || str_contains($finalCatalogJson, 'catalogs/livo40-')) {
        fail('finalized catalog still contains stale URL/placeholder markers');
    }

    // Finalize storefront.json recursively.
    $storefront = json_decode($storefrontRaw, false, 512, JSON_THROW_ON_ERROR);
    $storefrontChanges = 0;
    $storefront = rewriteStorefrontValue($storefront, $publicBase, $publicBaseRoot, $storefrontChanges);
    $finalStorefrontJson = json_encode($storefront, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    if ($storefrontChanges === 0) {
        fail('storefront.json had no recognizable relative/placeholder/old live links to finalize');
    }
    if (str_contains($finalStorefrontJson, '__BASE__') || str_contains($finalStorefrontJson, 'catalogs/livo40-')) {
        fail('finalized storefront.json still contains stale URL/placeholder markers');
    }
    $finalStorefrontBytes = strlen($finalStorefrontJson);
    $finalStorefrontHash = hash('sha256', $finalStorefrontJson);

    // Enumerate only expected ready package files.
    $readyFiles = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($readyDir, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $fileInfo) {
        if (!$fileInfo->isFile()) {
            continue;
        }
        $absolute = $fileInfo->getPathname();
        $relative = str_replace('\\', '/', substr($absolute, strlen($readyDir) + 1));
        $allowed = in_array($relative, ['LICENSE', 'catalog.json', 'storefront.json'], true)
            || preg_match('#^images/products/[a-z0-9-]+\.webp$#', $relative) === 1
            || preg_match('#^images/categories/[a-z0-9-]+\.webp$#', $relative) === 1
            || preg_match('#^banners/nhip-daily/(?:hero|promo1|promo2|look1|look2|look3)\.webp$#', $relative) === 1;
        if (!$allowed) {
            fail("unexpected file in ready package: {$relative}");
        }
        $readyFiles[$relative] = $absolute;
    }
    ksort($readyFiles);
    if (!isset($readyFiles['LICENSE'], $readyFiles['catalog.json'], $readyFiles['storefront.json'])) {
        fail('ready package must include LICENSE, storefront.json, and catalog.json');
    }
    if (count($readyFiles) < 4) {
        fail('ready package is unexpectedly empty');
    }
    // Upload order: all binary/LICENSE files, then storefront.json, then catalog.json LAST.
    $uploadOrder = array_values(array_filter(array_keys($readyFiles), static fn (string $rel): bool => !in_array($rel, ['storefront.json', 'catalog.json'], true)));
    sort($uploadOrder);
    $uploadOrder[] = 'storefront.json';
    $uploadOrder[] = 'catalog.json';

    $s3 = new S3Client([
        'version' => 'latest',
        'region' => $region,
        'endpoint' => $endpoint,
        'use_path_style_endpoint' => true,
        'credentials' => ['key' => $accessKey, 'secret' => $secretKey],
        'http' => ['verify' => true, 'connect_timeout' => 20, 'timeout' => 120],
        'retries' => 1,
    ]);
    $http = new HttpClient([
        'verify' => true,
        'connect_timeout' => 20,
        'timeout' => 90,
        'http_errors' => false,
        'headers' => ['User-Agent' => 'datn-nhip40-verify/1.0'],
    ]);

    $uploaded = [];
    $reportFiles = [];
    $totalBytes = 0;
    $verifiedRemote = 0;
    $verifiedPublic = 0;

    try {
        foreach ($uploadOrder as $relative) {
            $absolute = $readyFiles[$relative];
            $bodyForPut = null;
            if ($relative === 'catalog.json') {
                $bodyForPut = $finalCatalogJson;
                $bytes = $finalCatalogBytes;
                $hash = $finalCatalogHash;
                $contentType = 'application/json; charset=utf-8';
                $cacheControl = 'public, max-age=300';
            } elseif ($relative === 'storefront.json') {
                $bodyForPut = $finalStorefrontJson;
                $bytes = $finalStorefrontBytes;
                $hash = $finalStorefrontHash;
                $contentType = 'application/json; charset=utf-8';
                $cacheControl = 'public, max-age=300';
            } else {
                $bodyForPut = file_get_contents($absolute);
                if ($bodyForPut === false) {
                    fail("could not read local file: {$relative}");
                }
                $bytes = strlen($bodyForPut);
                $hash = hash('sha256', $bodyForPut);
                if ($relative === 'LICENSE') {
                    $contentType = 'text/plain; charset=utf-8';
                    $cacheControl = 'public, max-age=86400';
                } else {
                    $contentType = 'image/webp';
                    $cacheControl = 'public, max-age=31536000, immutable';
                }
            }

            // Write finalized JSON locally only after all earlier binary uploads succeeded.
            if ($relative === 'storefront.json' || $relative === 'catalog.json') {
                $tmpPath = $absolute . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';
                if (file_put_contents($tmpPath, $bodyForPut) === false || !rename($tmpPath, $absolute)) {
                    fail("could not finalize local {$relative}");
                }
            }

            $key = $prefix . $relative;
            $result = $s3->putObject([
                'Bucket' => $bucket,
                'Key' => $key,
                'Body' => $bodyForPut,
                'ContentType' => $contentType,
                'CacheControl' => $cacheControl,
                'IfNoneMatch' => '*',
            ]);
            $status = $result['@metadata']['statusCode'] ?? null;
            if (!is_int($status) || $status < 200 || $status >= 300) {
                fail("conditional PutObject did not return 2xx for {$relative}");
            }
            $uploaded[] = $relative;
            $totalBytes += $bytes;
            $reportFiles[] = [
                'relative' => $relative,
                'key' => $key,
                'bytes' => $bytes,
                'sha256' => $hash,
                'publicUrl' => $publicBase . $relative,
                'conditionalPut' => 'IfNoneMatch: *',
            ];
        }

        // Verify remote S3 object hashes and public HTTPS links for every uploaded object.
        foreach ($reportFiles as &$entry) {
            $key = $entry['key'];
            $remote = $s3->getObject(['Bucket' => $bucket, 'Key' => $key]);
            $remoteBody = (string) ($remote['Body'] ?? '');
            $remoteHash = hash('sha256', $remoteBody);
            if ($remoteHash !== $entry['sha256']) {
                fail("remote hash mismatch for {$entry['relative']}");
            }
            $entry['remoteSha256'] = $remoteHash;
            $verifiedRemote++;

            $response = $http->get($entry['publicUrl']);
            $publicStatus = $response->getStatusCode();
            $publicBody = (string) $response->getBody();
            $publicHash = hash('sha256', $publicBody);
            if ($publicStatus !== 200) {
                fail("public URL returned HTTP {$publicStatus} for {$entry['relative']}");
            }
            if ($publicHash !== $entry['sha256']) {
                fail("public URL hash mismatch for {$entry['relative']}");
            }
            $entry['publicStatus'] = $publicStatus;
            $entry['publicSha256'] = $publicHash;
            $verifiedPublic++;
        }
        unset($entry);
    } catch (Throwable $exception) {
        $message = $exception->getMessage();
        foreach ($sensitive as $secret) {
            if (is_string($secret) && $secret !== '') {
                $message = str_replace($secret, '[redacted]', $message);
            }
        }
        $blockedReport = [
            'ok' => false,
            'blockedAt' => gmdate('c'),
            'prefix' => $prefix,
            'publicBaseUrl' => $publicBase,
            'uploaded' => $uploaded,
            'errorClass' => get_class($exception),
            'error' => $message,
            'localPackagePreserved' => is_dir($readyDir),
        ];
        @file_put_contents($reportPath, json_encode($blockedReport, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        fail(get_class($exception) . ': ' . $message);
    }

    $report = [
        'ok' => true,
        'uploadedAt' => gmdate('c'),
        'prefix' => $prefix,
        'publicBaseUrl' => $publicBase,
        'catalogPublicUrl' => $catalogPublicUrl,
        'storefrontPublicUrl' => $storefrontPublicUrl,
        'licensePublicUrl' => $licensePublicUrl,
        'bannerUrls' => ['nhip-daily' => $bannerUrls],
        'storefrontLinkReplacements' => $storefrontChanges,
        'fileCount' => count($reportFiles),
        'totalBytes' => $totalBytes,
        'verifiedRemoteCount' => $verifiedRemote,
        'verifiedPublicCount' => $verifiedPublic,
        'uploadOrder' => $uploadOrder,
        'files' => $reportFiles,
    ];
    if (file_put_contents($reportPath, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n") === false) {
        fail('upload verified but could not write local upload report');
    }

    echo json_encode([
        'ok' => true,
        'prefix' => $prefix,
        'catalogPublicUrl' => $catalogPublicUrl,
        'storefrontPublicUrl' => $storefrontPublicUrl,
        'licensePublicUrl' => $licensePublicUrl,
        'bannerUrls' => ['nhip-daily' => $bannerUrls],
        'filesUploaded' => count($reportFiles),
        'verifiedRemote' => $verifiedRemote,
        'verifiedPublic' => $verifiedPublic,
        'totalBytes' => $totalBytes,
        'report' => $reportPath,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
} catch (Throwable $exception) {
    $message = $exception->getMessage();
    foreach ($sensitive as $secret) {
        if (is_string($secret) && $secret !== '') {
            $message = str_replace($secret, '[redacted]', $message);
        }
    }
    fail(get_class($exception) . ': ' . $message);
}
