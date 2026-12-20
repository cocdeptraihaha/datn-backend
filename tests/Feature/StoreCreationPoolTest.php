<?php

namespace Tests\Feature;

use App\Mail\MerchantRegistrationOtpMail;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use App\Services\Tenant\TenantPoolService;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Stancl\Tenancy\Database\Models\Domain;
use Tests\TenantApiTestCase;

class StoreCreationPoolTest extends TenantApiTestCase
{
    public function test_store_is_claimed_from_the_pool(): void
    {
        config(['app.frontend_url' => 'http://localhost:3000']);

        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->giveActiveSubscription($user);
        $tenant = $this->poolTenant('samplepool001');

        $this->postJson('/api/auth/stores', [
            'store_id' => 'my-shop',
            'domain' => 'my-shop',
            'store_name' => 'Cửa hàng của tôi',
        ])
            ->assertCreated()
            ->assertJsonPath('data.id', $tenant->id)
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('meta.store_url', 'http://my-shop.localhost:3000');

        $tenant->refresh();

        $this->assertSame('active', $tenant->status);
        $this->assertSame('Cửa hàng của tôi', $tenant->store_name);
        $this->assertDatabaseHas('domains', [
            'domain' => 'my-shop.localhost',
            'tenant_id' => $tenant->id,
        ]);
        $this->assertDatabaseHas('user_tenants', [
            'user_id' => $user->id,
            'tenant_id' => $tenant->id,
            'role' => 'owner',
        ]);
        $this->assertSame(1, Tenant::query()->count());
    }

    public function test_store_url_uses_allocated_public_domain_when_frontend_url_is_default_localhost(): void
    {
        config([
            'app.frontend_url' => 'http://localhost:3000',
            'tenancy.root_domain' => 'tenantify.id.vn',
            'tenancy.platform_domain' => 'platform.tenantify.id.vn',
            'tenancy.api_domain' => 'api.tenantify.id.vn',
            'tenancy.central_domains' => [
                'tenantify.id.vn',
                'platform.tenantify.id.vn',
                'api.tenantify.id.vn',
                '127.0.0.1',
            ],
        ]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->giveActiveSubscription($user);
        $tenant = $this->poolTenant('publicpool001');

        $this->withHeader('X-Forwarded-Host', 'attacker.example')
            ->postJson('https://api.tenantify.id.vn/api/auth/stores', [
                'store_id' => 'public-shop',
                'domain' => 'public-shop',
                'store_name' => 'Cửa hàng công khai',
            ])
            ->assertCreated()
            ->assertJsonPath('data.id', $tenant->id)
            ->assertJsonPath('meta.store_url', 'https://public-shop.tenantify.id.vn');

        $this->assertDatabaseHas('domains', [
            'domain' => 'public-shop.tenantify.id.vn',
            'tenant_id' => $tenant->id,
        ]);
    }

    public function test_domain_conflict_keeps_the_pool_tenant_available(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->giveActiveSubscription($user);
        $tenant = $this->poolTenant('samplepool002');

        $existing = Tenant::withoutEvents(fn () => Tenant::create(['id' => 'existing-store', 'status' => 'active']));
        Domain::create(['domain' => 'taken.localhost', 'tenant_id' => $existing->id]);

        $this->postJson('/api/auth/stores', [
            'store_id' => 'taken',
            'domain' => 'taken',
            'store_name' => 'Cửa hàng trùng',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('domain');

        $this->assertSame('pool', $tenant->fresh()->status);
        $this->assertSame(0, UserTenant::query()->where('user_id', $user->id)->count());
        $this->assertSame(2, Tenant::query()->count());
    }

    public function test_claim_returns_null_when_the_pool_is_empty(): void
    {
        $user = User::factory()->create();

        $this->assertNull(app(TenantPoolService::class)->claim($user, 'empty-shop', 'Cửa hàng trống'));
        $this->assertSame(0, Tenant::query()->count());
        $this->assertSame(0, UserTenant::query()->count());
    }

    public function test_store_creation_requires_authentication(): void
    {
        $this->postJson('/api/auth/stores', [
            'store_id' => 'anonymous',
            'domain' => 'anonymous',
        ])->assertUnauthorized();
    }

    public function test_creating_an_additional_store_does_not_send_a_registration_otp(): void
    {
        Mail::fake();

        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->giveActiveSubscription($user);
        $this->poolTenant('otpstore001');

        $this->postJson('/api/auth/stores', [
            'store_id' => 'second-shop',
            'domain' => 'second-shop',
            'store_name' => 'Cửa hàng thứ hai',
        ])->assertCreated();

        Mail::assertNotSent(MerchantRegistrationOtpMail::class);
    }

    public function test_provisioning_rejects_reserved_central_domains(): void
    {
        config([
            'tenancy.root_domain' => 'tenantify.id.vn',
            'tenancy.platform_domain' => 'platform.tenantify.id.vn',
            'tenancy.api_domain' => 'api.tenantify.id.vn',
            'tenancy.central_domains' => [
                'tenantify.id.vn',
                'platform.tenantify.id.vn',
                'api.tenantify.id.vn',
                '127.0.0.1',
            ],
        ]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->giveActiveSubscription($user);
        $pool = $this->poolTenant('reservedpool001');

        foreach (['platform', 'api', 'ipn-sandbox', 'www'] as $slug) {
            $this->postJson('https://api.tenantify.id.vn/api/auth/stores', [
                'store_id' => $slug.'-shop',
                'domain' => $slug,
                'store_name' => 'Reserved',
            ])->assertUnprocessable()->assertJsonValidationErrors('domain');
        }

        $invalidDomains = [
            'ab',
            str_repeat('a', 64),
            'My-Shop',
            'my_shop',
            '-myshop',
            'myshop-',
            'my.shop',
            'my shop',
        ];

        foreach ($invalidDomains as $index => $domain) {
            $this->postJson('https://api.tenantify.id.vn/api/auth/stores', [
                'store_id' => 'invalid-shop-'.$index,
                'domain' => $domain,
                'store_name' => 'Invalid',
            ])->assertUnprocessable()->assertJsonValidationErrors('domain');
        }

        $this->assertSame('pool', $pool->fresh()->status);
        $this->assertSame(1, Tenant::query()->count());
        $this->assertSame(0, Domain::query()->count());
        $this->assertSame(0, UserTenant::query()->where('user_id', $user->id)->count());

        $pool->delete();

        $this->postJson('https://api.tenantify.id.vn/api/auth/stores', [
            'store_id' => 'platform-fresh',
            'domain' => 'platform',
            'store_name' => 'Reserved fresh',
        ])->assertUnprocessable()->assertJsonValidationErrors('domain');

        $this->assertSame(0, Tenant::query()->count());
        $this->assertSame(0, Domain::query()->count());
        $this->assertSame(0, UserTenant::query()->where('user_id', $user->id)->count());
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
