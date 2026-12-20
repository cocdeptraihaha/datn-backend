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

    public function test_direct_subscribe_is_rejected_without_creating_a_subscription(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('http://localhost/api/subscription/subscribe', ['plan_id' => $this->plan->id])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'subscription_requires_store')
            ->assertJsonPath(
                'message',
                'Không thể mua gói trả phí trước khi tạo cửa hàng. Hãy bắt đầu dùng thử miễn phí để tạo cửa hàng, sau đó mua hoặc gia hạn gói qua hoá đơn đăng ký trong trang quản trị.',
            );

        $this->assertSame(0, Subscription::query()->where('user_id', $user->id)->count());
        $this->assertSame(0, PlatformInvoice::query()->count());
        $this->getJson('http://localhost/api/subscription')
            ->assertOk()
            ->assertJsonPath('data.status', 'none')
            ->assertJsonPath('data.can_create_store', false);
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

    public function test_expired_assigned_trial_expires_on_reads_without_invoice_or_self_activation(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $tenant = $this->poolTenant('poolconvert1');

        $this->postJson('http://localhost/api/subscription/trial')->assertCreated();
        $this->postJson('http://localhost/api/auth/stores', [
            'store_id' => 'convert-shop',
            'domain' => 'convert-shop',
        ])->assertCreated();

        $subscription = Subscription::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame($tenant->id, $subscription->tenant_id);
        $trialEndsAt = $subscription->trial_ends_at->toIso8601String();
        $endsAt = $subscription->ends_at->toIso8601String();

        $this->travel(8)->days();

        for ($read = 0; $read < 2; $read++) {
            $this->getJson('http://localhost/api/subscription')
                ->assertOk()
                ->assertJsonPath('data.status', 'expired')
                ->assertJsonPath('data.is_trial', false)
                ->assertJsonPath('data.can_create_store', false)
                ->assertJsonPath('data.can_provision_new_store', false)
                ->assertJsonPath('data.trial_available', false);
        }

        $subscription->refresh();
        $this->assertSame('expired', $subscription->status);
        $this->assertSame($trialEndsAt, $subscription->trial_ends_at->toIso8601String());
        $this->assertSame($endsAt, $subscription->ends_at->toIso8601String());
        $this->assertSame(0, PlatformInvoice::query()->count());
    }

    public function test_scheduled_command_expires_assigned_trials_without_invoice(): void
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
            'expired',
            Subscription::query()->where('user_id', $user->id)->value('status'),
        );
        $this->assertSame(0, PlatformInvoice::query()->count());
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
            ->assertJsonPath('data.can_create_store', false)
            ->assertJsonPath('data.trial_available', false);

        $this->postJson('http://localhost/api/subscription/trial')
            ->assertUnprocessable()
            ->assertJsonPath('errors.subscription.0', 'Tài khoản đã sử dụng gói dùng thử trước đó.');

        $this->assertSame(1, Subscription::query()->where('user_id', $user->id)->count());
        $this->assertSame('expired', Subscription::query()->where('user_id', $user->id)->value('status'));

        $this->postJson('http://localhost/api/auth/stores', [
            'store_id' => 'late-shop',
            'domain' => 'late-shop',
        ])->assertStatus(402);
        $this->assertSame(0, Tenant::query()->where('id', 'late-shop')->count());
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
