<?php

namespace Tests\Unit;

use App\Services\Tenant\TenantPoolService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Config;
use Mockery;
use Tests\TestCase;

class TenantPoolTargetTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Mockery::close();
        parent::tearDown();
    }

    public function test_peak_hours_only_refill_to_the_minimum(): void
    {
        $this->configurePool();
        Carbon::setTestNow(Carbon::parse('2026-11-16 12:00:00', 'Asia/Ho_Chi_Minh'));

        $this->assertSame(3, $this->targetFor(0));
        $this->assertSame(3, $this->targetFor(2));
        $this->assertSame(3, $this->targetFor(3));
        $this->assertSame(10, $this->targetFor(10));
    }

    public function test_off_peak_hours_refill_to_the_maximum(): void
    {
        $this->configurePool();
        Carbon::setTestNow(Carbon::parse('2026-11-16 02:00:00', 'Asia/Ho_Chi_Minh'));

        $this->assertSame(10, $this->targetFor(0));
        $this->assertSame(10, $this->targetFor(5));
        $this->assertSame(10, $this->targetFor(10));
    }

    private function targetFor(int $available): int
    {
        $pool = Mockery::mock(TenantPoolService::class)->makePartial();
        $pool->shouldReceive('availableCount')->andReturn($available);

        return $pool->targetCount();
    }

    private function configurePool(): void
    {
        Config::set('tenant_pool.max', 10);
        Config::set('tenant_pool.min', 3);
        Config::set('tenant_pool.offpeak_start', 1);
        Config::set('tenant_pool.offpeak_end', 5);
        Config::set('tenant_pool.timezone', 'Asia/Ho_Chi_Minh');
    }
}
