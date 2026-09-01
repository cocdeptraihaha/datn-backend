<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use Tests\TestCase;

class CentralAuthAndRbacTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate');
    }

    public function test_user_can_register_login_and_get_profile(): void
    {
        // 1. Register
        $regResponse = $this->postJson('/api/auth/register', [
            'name' => 'Nguyen Van A',
            'email' => 'vana@example.com',
            'password' => 'password123',
        ]);

        $regResponse->assertStatus(201);
        $regResponse->assertJsonStructure(['user', 'token']);
        $token = $regResponse->json('token');

        // 2. Me
        $meResponse = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/auth/me');

        $meResponse->assertStatus(200);
        $meResponse->assertJsonPath('user.email', 'vana@example.com');

        // 3. Login
        $loginResponse = $this->postJson('/api/auth/login', [
            'email' => 'vana@example.com',
            'password' => 'password123',
        ]);

        $loginResponse->assertStatus(200);
        $loginResponse->assertJsonStructure(['user', 'token']);
    }

    public function test_user_can_create_store_and_gets_owner_role(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test_token')->plainTextToken;

        $storeId = 'myshop-' . uniqid();
        $domain = $storeId . '.localhost';

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/auth/stores', [
                'store_id' => $storeId,
                'domain' => $domain,
            ]);

        $response->assertStatus(201);
        $response->assertJsonPath('store.id', $storeId);

        $this->assertDatabaseHas('user_tenants', [
            'user_id' => $user->id,
            'tenant_id' => $storeId,
            'role' => 'owner',
        ]);
    }

    public function test_rbac_protects_tenant_admin_endpoints(): void
    {
        $owner = User::factory()->create();
        $ownerToken = $owner->createToken('owner_token')->plainTextToken;

        $staff = User::factory()->create();
        $staffToken = $staff->createToken('staff_token')->plainTextToken;

        $stranger = User::factory()->create();
        $strangerToken = $stranger->createToken('stranger_token')->plainTextToken;

        $storeId = 'shop-rbac-' . uniqid();
        $domain = $storeId . '.localhost';

        $tenant = Tenant::create(['id' => $storeId]);
        $tenant->domains()->create(['domain' => $domain]);

        UserTenant::create(['user_id' => $owner->id, 'tenant_id' => $storeId, 'role' => 'owner']);
        UserTenant::create(['user_id' => $staff->id, 'tenant_id' => $storeId, 'role' => 'staff']);

        // 1. Owner accesses admin dashboard -> 200 OK
        $ownerRes = $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->get("http://{$domain}/api/admin/dashboard");
        $ownerRes->assertStatus(200);
        $ownerRes->assertJsonPath('tenant', $storeId);

        // 2. Staff accesses admin dashboard (needs owner/admin) -> 403 Forbidden
        $this->app['auth']->forgetGuards();
        $staffRes = $this->withHeader('Authorization', 'Bearer ' . $staffToken)
            ->get("http://{$domain}/api/admin/dashboard");
        $staffRes->assertStatus(403);

        // 3. Stranger accesses store admin -> 403 Forbidden
        $this->app['auth']->forgetGuards();
        $strangerRes = $this->withHeader('Authorization', 'Bearer ' . $strangerToken)
            ->get("http://{$domain}/api/admin/dashboard");
        $strangerRes->assertStatus(403);

        // 4. Unauthenticated -> 401
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $unauthRes = $this->get("http://{$domain}/api/admin/dashboard", ['Accept' => 'application/json']);
        $unauthRes->assertStatus(401);

        $tenant->delete();
    }
}
