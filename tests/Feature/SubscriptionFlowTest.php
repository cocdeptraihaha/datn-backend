<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\PlatformInvoice;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SubscriptionFlowTest extends TestCase
{
    use RefreshDatabase;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        config(['tenancy.bootstrappers' => []]);

        $this->plan = Plan::create([
            'name' => 'Starter',
            'slug' => 'starter',
            'price' => 250000.00,
            'interval' => 'month',
            'features' => ['Không giới hạn sản phẩm'],
            'is_active' => true,
        ]);
    }

    public function test_subscription_endpoints_require_authentication(): void
    {
        $this->getJson('http://localhost/api/subscription')->assertUnauthorized();
        $this->postJson('http://localhost/api/subscription/trial')->assertUnauthorized();
        $this->postJson('http://localhost/api/subscription/subscribe')->assertUnauthorized();
    }

    public function test_new_account_has_no_usable_subscription(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('http://localhost/api/subscription')
            ->assertOk()
            ->assertJsonPath('data.status', 'none')
            ->assertJsonPath('data.can_create_store', false)
            ->assertJsonPath('data.trial_available', true);
    }

    public function test_account_can_start_the_free_trial_only_once(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('http://localhost/api/subscription/trial')
            ->assertCreated()
            ->assertJsonPath('meta.status', 'trialing')
            ->assertJsonPath('meta.can_create_store', true)
            ->assertJsonPath('meta.trial_available', false)
            ->assertJsonPath('meta.days_remaining', 7);

        $this->postJson('http://localhost/api/subscription/trial')
            ->assertUnprocessable();
    }

    public function test_account_can_subscribe_directly(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('http://localhost/api/subscription/subscribe')
            ->assertCreated()
            ->assertJsonPath('meta.status', 'active')
            ->assertJsonPath('meta.can_create_store', true)
            ->assertJsonPath('meta.plan.slug', 'starter');

        $subscription = Subscription::query()->where('user_id', $user->id)->firstOrFail();

        $this->assertSame('active', $subscription->status);
        $this->assertNotNull($subscription->ends_at);
        $this->assertTrue($subscription->ends_at->isFuture());
    }

    public function test_store_creation_requires_a_subscription(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('http://localhost/api/auth/stores', [
            'store_id' => 'unsubscribed-shop',
            'domain' => 'unsubscribed-shop',
        ])
            ->assertStatus(402)
            ->assertJsonPath('code', 'subscription_required');

        $this->assertSame(0, Tenant::query()->count());
    }

    public function test_trial_allows_store_creation_and_attaches_the_tenant(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $tenant = $this->poolTenant('pooltrial1');

        $this->postJson('http://localhost/api/subscription/trial')->assertCreated();

        $this->postJson('http://localhost/api/auth/stores', [
            'store_id' => 'trial-shop',
            'domain' => 'trial-shop',
            'store_name' => 'Cửa hàng dùng thử',
        ])->assertCreated();

        $subscription = Subscription::query()->where('user_id', $user->id)->firstOrFail();

        $this->assertSame($tenant->id, $subscription->tenant_id);
        $this->assertSame('trialing', $subscription->status);
    }

    public function test_trial_converts_to_paid_after_expiry_when_a_store_exists(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->poolTenant('poolconvert1');

        $this->postJson('http://localhost/api/subscription/trial')->assertCreated();
        $this->postJson('http://localhost/api/auth/stores', [
            'store_id' => 'convert-shop',
            'domain' => 'convert-shop',
        ])->assertCreated();

        $this->travel(8)->days();

        $this->getJson('http://localhost/api/subscription')
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.can_create_store', true);

        $this->assertSame(1, PlatformInvoice::query()->count());
    }

    public function test_scheduled_command_converts_expired_trials(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->poolTenant('poolcommand1');

        $this->postJson('http://localhost/api/subscription/trial')->assertCreated();
        $this->postJson('http://localhost/api/auth/stores', [
            'store_id' => 'command-shop',
            'domain' => 'command-shop',
        ])->assertCreated();

        $this->travel(8)->days();

        $this->artisan('subscriptions:process')->assertSuccessful();

        $this->assertSame(
            'active',
            Subscription::query()->where('user_id', $user->id)->value('status'),
        );
        $this->assertSame(1, PlatformInvoice::query()->count());
    }

    public function test_expired_trial_without_a_store_blocks_creation(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('http://localhost/api/subscription/trial')->assertCreated();

        $this->travel(8)->days();

        $this->getJson('http://localhost/api/subscription')
            ->assertOk()
            ->assertJsonPath('data.status', 'expired')
            ->assertJsonPath('data.can_create_store', false);

        $this->postJson('http://localhost/api/auth/stores', [
            'store_id' => 'late-shop',
            'domain' => 'late-shop',
        ])->assertStatus(402);
    }

    private function poolTenant(string $id): Tenant
    {
        return Tenant::withoutEvents(fn () => Tenant::create([
            'id' => $id,
            'status' => 'pool',
            'store_name' => 'Cửa hàng mẫu',
        ]));
    }
}
