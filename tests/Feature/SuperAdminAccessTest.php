<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuperAdminAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_regular_user_cannot_access_superadmin_api(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => false]));

        $this->getJson('/api/superadmin/dashboard')->assertForbidden();
    }

    public function test_superadmin_can_access_superadmin_api(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));

        $this->getJson('/api/superadmin/dashboard')->assertOk();
    }
}
