<?php

namespace Tests\Feature;

use App\Jobs\FillTenantPool;
use App\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TenantPoolCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_it_dispatches_a_refill_when_peak_hours_drop_below_the_minimum(): void
    {
        $this->configurePool();
        Carbon::setTestNow(Carbon::parse('2026-11-16 12:00:00', 'Asia/Ho_Chi_Minh'));
        Queue::fake();
        $this->poolTenants(2);

        $this->artisan('tenant-pool:replenish')->assertSuccessful();

        Queue::assertPushed(FillTenantPool::class, 1);
    }

    public function test_it_does_not_refill_during_peak_hours_at_or_above_the_minimum(): void
    {
        $this->configurePool();
        Carbon::setTestNow(Carbon::parse('2026-11-16 12:00:00', 'Asia/Ho_Chi_Minh'));
        Queue::fake();
        $this->poolTenants(3);

        $this->artisan('tenant-pool:replenish')->assertSuccessful();

        Queue::assertNotPushed(FillTenantPool::class);
    }

    public function test_it_refills_to_the_maximum_during_off_peak_hours(): void
    {
        $this->configurePool();
        Carbon::setTestNow(Carbon::parse('2026-11-16 02:00:00', 'Asia/Ho_Chi_Minh'));
        Queue::fake();
        $this->poolTenants(5);

        $this->artisan('tenant-pool:replenish')->assertSuccessful();

        Queue::assertPushed(FillTenantPool::class, 1);
    }

    public function test_it_does_nothing_when_the_pool_is_full(): void
    {
        $this->configurePool();
        Carbon::setTestNow(Carbon::parse('2026-11-16 02:00:00', 'Asia/Ho_Chi_Minh'));
        Queue::fake();
        $this->poolTenants(10);

        $this->artisan('tenant-pool:replenish')->assertSuccessful();

        Queue::assertNotPushed(FillTenantPool::class);
    }

    private function poolTenants(int $count): void
    {
        for ($index = 1; $index <= $count; $index++) {
            Tenant::withoutEvents(fn () => Tenant::create([
                'id' => 'pooltest'.$index,
                'status' => 'pool',
            ]));
        }
    }

    private function configurePool(): void
    {
        Config::set('tenant_pool.max', 10);
        Config::set('tenant_pool.min', 3);
        Config::set('tenant_pool.offpeak_start', 1);
        Config::set('tenant_pool.offpeak_end', 5);
        Config::set('tenant_pool.timezone', 'Asia/Ho_Chi_Minh');
        Config::set('tenant_pool.stale_minutes', 60);
    }
}
