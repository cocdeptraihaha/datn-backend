<?php

namespace App\Console\Commands;

use App\Services\Fashion\FashionCatalogImporter;
use App\Services\Fashion\FashionCatalogValidator;
use App\Services\Fashion\FashionPlatformProvisioner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Throwable;

class ImportFashionDemo extends Command
{
    protected $signature = 'fashion:import
        {--database-directory= : Dedicated directory for isolated fashion SQLite files (default: storage/app/fashion-platform)}
        {--catalog= : Path to the catalog.json file (default: storage/app/fashion-demo/catalog.json)}
        {--r2 : Upload media to the configured r2 disk instead of local public media}
        {--dry-run : Validate the catalog and files without writing anything}';

    protected $description = 'Provision the NẾP Studio and NHỊP Daily demo shops and import the fashion catalog';

    public function handle(
        FashionCatalogValidator $validator,
        FashionPlatformProvisioner $provisioner,
        FashionCatalogImporter $importer,
    ): int {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('Refusing to provision fashion demo shops outside local/testing (APP_ENV='.app()->environment().').');

            return self::FAILURE;
        }

        $connection = (string) config('database.default');
        $driver = (string) config("database.connections.{$connection}.driver");

        if ($driver !== 'sqlite') {
            $this->error("Refusing to provision fashion demo shops while the configured database driver is [{$driver}].");
            $this->line('Run this command with an isolated SQLite configuration; it never touches the configured database.');

            return self::FAILURE;
        }

        $r2 = (bool) $this->option('r2');

        if ($r2) {
            $bucket = config('filesystems.disks.r2.bucket');

            if (! is_string($bucket) || trim($bucket) === '') {
                $this->error('--r2 requires the existing r2 disk bucket (R2_BUCKET) to be configured.');

                return self::FAILURE;
            }
        }

        $catalogPath = $this->resolvePathOption(
            (string) $this->option('catalog'),
            storage_path('app/fashion-demo/catalog.json'),
        );
        $directoryOption = (string) ($this->option('database-directory') ?? '');

        try {
            $catalog = $validator->validate($catalogPath);
        } catch (Throwable $exception) {
            $this->error('Fashion catalog validation failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        try {
            $directory = $provisioner->inspectDirectory($directoryOption);
        } catch (Throwable $exception) {
            $this->error('Fashion database directory is not safe: '.$exception->getMessage());

            return self::FAILURE;
        }

        if ((bool) $this->option('dry-run')) {
            $this->printDryRun($catalog, $directory, $r2);

            return self::SUCCESS;
        }

        $password = $this->resolvePassword();

        if ($password === null) {
            return self::FAILURE;
        }

        try {
            $shops = $catalog['shops'];
            $provisioned = $provisioner->provision($directoryOption, $password, $shops);
            $results = [];

            foreach ($shops as $shopSlug) {
                $tenant = $provisioned['tenants'][$shopSlug]['tenant'];
                tenancy()->initialize($tenant);

                try {
                    $result = $importer->import($shopSlug, $catalog, $r2);
                    $result['domain'] = $provisioned['tenants'][$shopSlug]['domain'];
                    $result['database'] = $provisioned['tenants'][$shopSlug]['database'];
                    $results[$shopSlug] = $result;
                    $this->writeImportReport($provisioned['directory'], $shopSlug, $result);
                } finally {
                    if (tenancy()->initialized) {
                        tenancy()->end();
                    }
                }
            }
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Fashion import failed: '.$exception->getMessage());
            $this->line('Partial data is kept in the isolated fashion directory for a safe rerun.');

            return self::FAILURE;
        }

        $this->printSummary($provisioned, $results);

        return self::SUCCESS;
    }

    private function resolvePathOption(string $option, string $default): string
    {
        $path = trim($option);

        if ($path === '') {
            return $default;
        }

        $path = str_replace('\\', '/', $path);

        return preg_match('#^(?:[A-Za-z]:/|/)#', $path) ? $path : str_replace('\\', '/', base_path($path));
    }

    private function resolvePassword(): ?string
    {
        $password = config('demo.fashion_password');

        if (! is_string($password) || $password === '') {
            $password = config('demo.password');
        }

        if (! is_string($password) || $password === '') {
            if (! $this->input->isInteractive()) {
                $this->error('DATN_FASHION_PASSWORD (or DATN_DEMO_PASSWORD) is required when the command runs non-interactively.');

                return null;
            }

            $password = $this->secret(
                'Fashion demo password ('.FashionPlatformProvisioner::MIN_PASSWORD_LENGTH.'-'
                .FashionPlatformProvisioner::MAX_PASSWORD_LENGTH.' characters)'
            );
        }

        if (! is_string($password)) {
            $this->error('A fashion demo password is required.');

            return null;
        }

        $length = strlen($password);

        if ($length < FashionPlatformProvisioner::MIN_PASSWORD_LENGTH || $length > FashionPlatformProvisioner::MAX_PASSWORD_LENGTH) {
            $this->error(sprintf(
                'Fashion demo password must be between %d and %d characters.',
                FashionPlatformProvisioner::MIN_PASSWORD_LENGTH,
                FashionPlatformProvisioner::MAX_PASSWORD_LENGTH,
            ));

            return null;
        }

        return $password;
    }

    /**
     * @param  array<string, mixed>  $catalog
     */
    private function printDryRun(array $catalog, string $directory, bool $r2): void
    {
        $stats = $catalog['stats'];

        $this->info('Dry run: no files, databases or media were written.');
        $this->line('Catalog: '.$catalog['catalog_file']);
        $this->line('Database directory: '.$directory.' (isolated SQLite; not created by dry-run)');
        $this->line('Media mode: '.($r2 ? 'r2 upload (bounded concurrent preupload, no ACL)' : 'local public media'));
        $this->line(sprintf(
            'Categories: %d (%d parents, %d children)',
            $stats['categories'],
            $stats['parents'],
            $stats['children'],
        ));
        $this->line(sprintf('Products: %d; Variants: %d', $stats['products'], $stats['variants']));
        $this->line(sprintf('Unique catalog files: %d (%d bytes)', $stats['unique_files'], $stats['total_bytes']));

        if (is_array($catalog['storefront'] ?? null) && is_string($catalog['storefront']['file'] ?? null)) {
            $this->line('Homepage template: '.$catalog['storefront']['file']);
        }

        foreach ($catalog['shops'] as $shopSlug) {
            $plan = $this->shopPlan($catalog, $shopSlug);
            $this->line(sprintf(
                'Shop [%s]: provision isolated SQLite tenant, import %d products, %d media files (%d bytes), %d banners, then build Puck pages',
                $shopSlug,
                $stats['products'],
                $plan['files'],
                $plan['bytes'],
                FashionCatalogValidator::BANNER_COUNT,
            ));
        }
    }

    /**
     * @param  array<string, mixed>  $catalog
     * @return array{files: int, bytes: int}
     */
    private function shopPlan(array $catalog, string $shopSlug): array
    {
        $images = [];

        foreach ($catalog['categories'] as $category) {
            $images[$category['image']] = true;
        }

        foreach ($catalog['products'] as $product) {
            foreach ($product['variants'] as $variant) {
                $images[$variant['image']] = true;
            }

            foreach ($product['gallery'] ?? [] as $galleryImage) {
                $images[$galleryImage] = true;
            }
        }

        foreach ($catalog['banners'][$shopSlug] as $banner) {
            $images[$banner['image']] = true;
        }

        $bytes = 0;

        foreach (array_keys($images) as $relative) {
            $bytes += (int) ($catalog['files'][$relative]['size'] ?? 0);
        }

        return ['files' => count($images), 'bytes' => $bytes];
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function writeImportReport(string $directory, string $shopSlug, array $result): void
    {
        $reportDirectory = $directory.'/import-reports';
        File::ensureDirectoryExists($reportDirectory);

        $filename = $shopSlug.'-'.now()->format('Ymd-His').'-'.Str::lower(Str::random(4)).'.json';
        $payload = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($payload !== false) {
            File::put($reportDirectory.'/'.$filename, $payload."\n");
        }
    }

    /**
     * @param  array<string, mixed>  $provisioned
     * @param  array<string, array<string, mixed>>  $results
     */
    private function printSummary(array $provisioned, array $results): void
    {
        $this->info('Fashion demo import completed.');
        $this->line('Central SQLite: '.$provisioned['central_database']);
        $this->line('Plan: '.$provisioned['plan']['name'].' ('.$provisioned['plan']['slug'].')');

        foreach ($results as $shopSlug => $result) {
            $stats = $result['stats'];

            $this->line(sprintf('Shop: %s -> http://%s', $shopSlug, $result['domain']));
            $this->line('  Database: '.$result['database']);
            $this->line(sprintf(
                '  Categories: %d (%d created, %d existing); Products: %d total (%d created, %d existing)',
                $stats['categories']['created'] + $stats['categories']['existing'],
                $stats['categories']['created'],
                $stats['categories']['existing'],
                $stats['products']['total'],
                $stats['products']['created'],
                $stats['products']['existing'],
            ));
            $this->line(sprintf(
                '  Variants: %d created, %d existing; Attributes: %d created, %d values created, %d values existing',
                $stats['variants']['created'],
                $stats['variants']['existing'],
                $stats['attributes']['created'],
                $stats['attributes']['values_created'],
                $stats['attributes']['values_existing'],
            ));
            $this->line(sprintf(
                '  Media (%s): %d files, %d created, %d reused, %d bytes',
                $result['storage'],
                $stats['media']['unique_files'],
                $stats['media']['created'],
                $stats['media']['reused'],
                $stats['media']['bytes'],
            ));
            $this->line(sprintf(
                '  Product images: %d created, %d existing; Gallery: %d created, %d existing',
                $stats['product_images']['created'],
                $stats['product_images']['existing'],
                $stats['gallery_images']['created'],
                $stats['gallery_images']['existing'],
            ));

            if ($stats['r2_preupload'] !== null) {
                $this->line(sprintf(
                    '  R2 preupload: %d uploaded, %d skipped (existing media)',
                    $stats['r2_preupload']['uploaded'],
                    $stats['r2_preupload']['skipped'],
                ));
            }

            $this->line(sprintf(
                '  Banners: %d URLs; Puck pages built: %s',
                $stats['banners']['count'],
                $result['pages_built'] ? 'yes' : 'no',
            ));
        }

        $this->line('Access:');

        foreach ($provisioned['users'] as $access) {
            $this->line(sprintf(
                '  %s -> %s%s',
                $access['email'],
                $access['role'],
                $access['shop'] === null ? '' : ' ('.$access['shop'].')',
            ));
        }

        $this->line('The demo password came from DATN_FASHION_PASSWORD, DATN_DEMO_PASSWORD or the hidden prompt; it is not stored or printed.');
    }
}
