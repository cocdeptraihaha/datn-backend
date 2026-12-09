<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Tenant\StorefrontCache;
use Database\Seeders\DemoCatalogSeeder;
use Illuminate\Console\Command;
use Throwable;

class SeedDemoCatalog extends Command
{
    protected $signature = 'demo-catalog:seed
        {tenant : ID of the existing tenant that receives the demo catalog}
        {profile : Demo profile to seed (bep-nha or goc-so)}';

    protected $description = 'Seed one demo catalog profile (Bếp Nhà or Góc Số) into an explicit tenant';

    public function handle(DemoCatalogSeeder $seeder): int
    {
        if (app()->environment('production')) {
            $this->error('Refusing to seed demo catalog data in production.');

            return self::FAILURE;
        }

        $profile = (string) $this->argument('profile');

        if (! in_array($profile, DemoCatalogSeeder::PROFILES, true)) {
            $this->error(
                'Unknown demo profile ['.$profile.']. Expected one of: '.implode(', ', DemoCatalogSeeder::PROFILES).'.'
            );

            return self::FAILURE;
        }

        $tenantId = (string) $this->argument('tenant');
        $tenant = Tenant::query()->find($tenantId);

        if ($tenant === null) {
            $this->error('Tenant ['.$tenantId.'] was not found.');

            return self::FAILURE;
        }

        try {
            tenancy()->initialize($tenant);
            $stats = $seeder->seedProfile($profile);
            StorefrontCache::invalidate();
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Demo catalog seeding failed: '.$exception->getMessage());

            return self::FAILURE;
        } finally {
            if (tenancy()->initialized) {
                tenancy()->end();
            }
        }

        $this->info(sprintf(
            'Seeded %s (%s) for tenant [%s]: %d categories, %d products created, %d already present, %d variants created.',
            DemoCatalogSeeder::PROFILE_LABELS[$profile],
            $profile,
            $tenant->id,
            $stats['categories'],
            $stats['products_created'],
            $stats['products_existing'],
            $stats['variants_created'],
        ));

        return self::SUCCESS;
    }
}
