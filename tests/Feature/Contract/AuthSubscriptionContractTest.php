<?php

namespace Tests\Feature\Contract;

use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\AssertsJsonShape;
use Tests\Concerns\MerchantRegistrationOtp;
use Tests\TestCase;

class AuthSubscriptionContractTest extends TestCase
{
    use AssertsJsonShape, MerchantRegistrationOtp, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'tenancy.bootstrappers' => [],
            'tenancy.root_domain' => 'localhost',
            'tenancy.platform_domain' => 'platform.localhost',
        ]);
    }

    private function url(string $path): string
    {
        return 'http://localhost/api/'.$path;
    }

    public function test_register_returns_the_user_in_data_and_the_token_in_meta(): void
    {
        Mail::fake();
        $otp = $this->requestMerchantRegistrationOtp('owner@example.test');

        $response = $this->postJson($this->url('auth/register'), [
            'name' => 'Chủ shop',
            'email' => 'owner@example.test',
            'password' => 'secret-pass-123',
            'otp' => $otp,
        ])->assertCreated();

        $this->assertEnvelope($response, ['token', 'expires_at']);
        $response->assertJsonPath('data.email', 'owner@example.test');
        $this->assertArrayNotHasKey('password', $response->json('data'));
        $this->assertNotEmpty($response->json('meta.token'));
        $this->assertNotEmpty($response->json('meta.expires_at'));
        $this->assertNotNull(User::where('email', 'owner@example.test')->firstOrFail()->email_verified_at);
    }

    public function test_login_returns_the_user_with_tenants_in_data(): void
    {
        User::factory()->create(['email' => 'login@example.test']);

        $response = $this->postJson($this->url('auth/login'), [
            'email' => 'login@example.test',
            'password' => 'password',
        ])->assertOk();

        $this->assertEnvelope($response, ['token', 'expires_at']);
        $response->assertJsonPath('data.email', 'login@example.test');
        $this->assertIsArray($response->json('data.tenants'));
        $this->assertNotEmpty($response->json('meta.expires_at'));
    }

    public function test_login_keeps_the_422_on_the_email_key(): void
    {
        $this->postJson($this->url('auth/login'), [
            'email' => 'nobody@example.test',
            'password' => 'wrong',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['email'])
            ->assertJsonPath('errors.email.0', 'The provided credentials are incorrect.');
    }

    public function test_me_returns_the_user_in_data(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('auth_token')->plainTextToken;

        $response = $this->withToken($token)->getJson($this->url('auth/me'))->assertOk();

        $this->assertEnvelope($response, ['expires_at']);
        $response->assertJsonPath('data.id', $user->id);
        $this->assertNotEmpty($response->json('meta.expires_at'));
    }

    public function test_plans_is_a_plain_data_list(): void
    {
        Sanctum::actingAs(User::factory()->create());

        Plan::create(['name' => 'Starter', 'slug' => 'starter', 'price' => 100, 'interval' => 'month', 'is_active' => true]);
        Plan::create(['name' => 'Hidden', 'slug' => 'hidden', 'price' => 1, 'interval' => 'month', 'is_active' => false]);

        $response = $this->getJson($this->url('subscription/plans'))->assertOk();

        $this->assertEnvelope($response);
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.slug', 'starter');
    }

    public function test_subscription_state_is_a_single_data_object(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $response = $this->getJson($this->url('subscription'))->assertOk();

        $this->assertEnvelope($response);
        $this->assertJsonKeys($response, [
            'status', 'plan', 'is_trial', 'trial_ends_at', 'trial_days', 'trial_plan',
            'ends_at', 'days_remaining', 'trial_available', 'can_create_store',
            'can_provision_new_store', 'can_create_unpaid_store', 'pending_store',
        ]);
        $response->assertJsonPath('data.status', 'none');
    }

    public function test_store_creation_without_a_subscription_keeps_402_and_the_code(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson($this->url('auth/stores'), [
            'store_id' => 'myshop',
            'domain' => 'myshop',
        ])->assertStatus(402)
            ->assertJsonPath('code', 'subscription_required');
    }

    public function test_subscription_plans_and_state_require_authentication(): void
    {
        $this->getJson($this->url('subscription/plans'))->assertUnauthorized();
        $this->getJson($this->url('subscription'))->assertUnauthorized();
    }
}
