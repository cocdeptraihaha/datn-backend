<?php

namespace Tests\Feature;

use Tests\TestCase;

class DemoCatalogCommandTest extends TestCase
{
    public function test_it_refuses_to_run_in_production_before_resolving_the_tenant(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('demo-catalog:seed', [
            'tenant' => 'tenant-that-does-not-exist',
            'profile' => 'bep-nha',
        ])
            ->expectsOutput('Refusing to seed demo catalog data in production.')
            ->assertFailed();
    }

    public function test_it_rejects_an_unknown_profile_before_resolving_the_tenant(): void
    {
        $this->artisan('demo-catalog:seed', [
            'tenant' => 'tenant-that-does-not-exist',
            'profile' => 'khong-hop-le',
        ])
            ->expectsOutput('Unknown demo profile [khong-hop-le]. Expected one of: bep-nha, goc-so.')
            ->assertFailed();
    }
}
