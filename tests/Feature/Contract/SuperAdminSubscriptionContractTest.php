<?php

namespace Tests\Feature\Contract;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Database\Factories\TenantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SuperAdminSubscriptionContractTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = 'http://platform.localhost/api/superadmin/subscriptions';

    private User $superAdmin;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'tenancy.root_domain' => 'localhost',
            'tenancy.platform_domain' => 'platform.localhost',
            'tenancy.bootstrappers' => [],
        ]);

        Carbon::setTestNow(Carbon::parse('2026-06-15 12:00:00'));

        $this->superAdmin = User::factory()->create(['is_super_admin' => true]);

        $this->plan = Plan::create([
            'name' => 'Pro',
            'slug' => 'pro',
            'price' => 99000,
            'interval' => 'month',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeTenant(array $attributes = []): Tenant
    {
        return Event::fakeFor(
            fn () => TenantFactory::new()->create(array_merge(['status' => 'active'], $attributes))
        );
    }

    private function makeSubscription(
        ?int $endsAtOffsetDays = 30,
        ?int $trialEndsAtOffsetDays = null,
        string $status = 'active',
        ?string $tenantId = null,
        ?int $userId = null,
        ?int $planId = null
    ): Subscription {
        $now = Carbon::now();

        return Subscription::create([
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'plan_id' => $planId ?? $this->plan->id,
            'status' => $status,
            'starts_at' => $now->copy()->subDays(10),
            'ends_at' => $endsAtOffsetDays === null ? null : $now->copy()->addDays($endsAtOffsetDays),
            'trial_ends_at' => $trialEndsAtOffsetDays === null ? null : $now->copy()->addDays($trialEndsAtOffsetDays),
        ]);
    }

    public static function filterMatrix(): array
    {
        return [
            'active without expiry' => ['active', 'active', null, null, true],
            'active with future expiry' => ['active', 'active', 30, null, true],
            'past expiry is not active' => ['active', 'active', -1, null, false],
            'expiring inside window' => ['expiring', 'active', 3, null, true],
            'expiring on inclusive boundary' => ['expiring', 'active', 7, null, true],
            'expiring outside window' => ['expiring', 'active', 8, null, false],
            'trial expiry overrides far ends_at for expiring' => ['expiring', 'trialing', 30, 2, true],
            'trial expiry overrides past ends_at for expiring' => ['expiring', 'trialing', -1, 20, false],
            'past ends_at is expired' => ['expired', 'active', -1, null, true],
            'past trial expiry overrides future ends_at for expired' => ['expired', 'trialing', 30, -1, true],
            'raw expired status is expired' => ['expired', 'expired', 30, null, true],
        ];
    }

    #[DataProvider('filterMatrix')]
    public function test_listing_applies_effective_expiry_filter(
        string $filter,
        string $status,
        ?int $endsAtOffset,
        ?int $trialEndsAtOffset,
        bool $expected
    ): void {
        $subscription = $this->makeSubscription($endsAtOffset, $trialEndsAtOffset, $status);

        Sanctum::actingAs($this->superAdmin);

        $response = $this->getJson(self::ENDPOINT.'?filter='.$filter.'&per_page=50')->assertOk();

        $ids = collect($response->json('data'))->pluck('id')->all();

        if ($expected) {
            $this->assertContains($subscription->id, $ids);
        } else {
            $this->assertNotContains($subscription->id, $ids);
        }

        $this->assertSame($expected ? 1 : 0, $response->json('meta.total'));
    }

    public function test_envelope_exposes_account_row_with_null_tenant(): void
    {
        $account = $this->makeSubscription(userId: $this->superAdmin->id);
        $provisioningTenant = $this->makeTenant(['status' => 'provisioning']);
        $provisioning = $this->makeSubscription(tenantId: $provisioningTenant->id);

        Sanctum::actingAs($this->superAdmin);

        $response = $this->getJson(self::ENDPOINT.'?per_page=50')->assertOk();

        $rows = collect($response->json('data'))->keyBy('id');

        $this->assertTrue($rows->has($account->id));
        $this->assertFalse($rows->has($provisioning->id));

        $row = $rows->get($account->id);

        $this->assertNull($row['tenant']);
        $this->assertSame('active', $row['status']);
        $this->assertArrayHasKey('starts_at', $row);
        $this->assertArrayHasKey('expires_at', $row);
        $this->assertSame($this->plan->id, $row['plan']['id']);
    }

    public function test_tenant_scoped_row_carries_tenant_payload(): void
    {
        $tenant = $this->makeTenant([
            'name' => 'Acme Shop',
            'store_name' => 'Acme Store',
        ]);
        $subscription = $this->makeSubscription(tenantId: $tenant->id);

        Sanctum::actingAs($this->superAdmin);

        $response = $this->getJson(self::ENDPOINT.'?per_page=50')->assertOk();

        $row = collect($response->json('data'))->firstWhere('id', $subscription->id);

        $this->assertNotNull($row);
        $this->assertSame($tenant->id, $row['tenant']['id']);
        $this->assertSame('Acme Store', $row['tenant']['name']);
    }

    public function test_listing_paginates_and_reports_total(): void
    {
        $subscriptions = collect(range(1, 3))
            ->map(fn () => $this->makeSubscription());

        Sanctum::actingAs($this->superAdmin);

        $first = $this->getJson(self::ENDPOINT.'?per_page=2')->assertOk();

        $this->assertCount(2, $first->json('data'));
        $this->assertSame(3, $first->json('meta.total'));
        $this->assertSame(2, $first->json('meta.last_page'));

        $second = $this->getJson(self::ENDPOINT.'?per_page=2&page=2')->assertOk();

        $firstIds = collect($first->json('data'))->pluck('id')->all();
        $secondIds = collect($second->json('data'))->pluck('id')->all();

        $this->assertCount(1, $secondIds);
        $this->assertEmpty(array_intersect($firstIds, $secondIds));
        $this->assertEqualsCanonicalizing(
            $subscriptions->pluck('id')->all(),
            array_merge($firstIds, $secondIds)
        );
    }

    public function test_active_filter_combines_with_plan_id_and_paginates(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $otherPlan = Plan::create([
            'name' => 'Starter',
            'slug' => 'starter',
            'price' => 49000,
            'interval' => 'month',
        ]);

        $first = $this->makeSubscription(planId: $this->plan->id);
        $second = $this->makeSubscription(planId: $this->plan->id);
        $this->makeSubscription(planId: $otherPlan->id);
        $this->makeSubscription(status: 'expired', planId: $this->plan->id);

        $this->getJson(
            self::ENDPOINT.'?filter=active&plan_id='.$this->plan->id.'&per_page=1'
        )->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $second->id);

        $this->getJson(
            self::ENDPOINT.'?filter=active&plan_id='.$this->plan->id.'&per_page=1&page=2'
        )->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $first->id);
    }

    public function test_invalid_filter_is_rejected(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $this->getJson(self::ENDPOINT.'?filter=unknown')
            ->assertStatus(422)
            ->assertJsonValidationErrors('filter');

        $this->getJson(self::ENDPOINT.'?filter=active&plan_id=not-a-number')
            ->assertStatus(422)
            ->assertJsonValidationErrors('plan_id');
    }

    public function test_guest_is_unauthenticated(): void
    {
        $this->getJson(self::ENDPOINT)->assertUnauthorized();
    }

    public function test_regular_user_is_forbidden(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson(self::ENDPOINT)->assertForbidden();
    }

    public function test_platform_host_separation_returns_not_found_on_root_domain(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $this->getJson('http://localhost/api/superadmin/subscriptions')
            ->assertNotFound();
    }
}
