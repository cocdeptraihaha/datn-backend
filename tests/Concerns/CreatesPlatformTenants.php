<?php

namespace Tests\Concerns;

use App\Models\Tenant;
use Database\Factories\TenantFactory;
use Illuminate\Support\Facades\Event;

trait CreatesPlatformTenants
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function makeTenant(array $attributes = []): Tenant
    {
        return Event::fakeFor(
            fn () => TenantFactory::new()->create(array_merge(['status' => 'active'], $attributes))
        );
    }
}
