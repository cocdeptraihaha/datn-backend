<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

class FilamentSuperAdminTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate');
    }

    public function test_guest_is_redirected_to_filament_login(): void
    {
        $response = $this->get('/superadmin');
        $response->assertRedirect('/superadmin/login');
    }

    public function test_non_super_admin_cannot_access_filament_dashboard(): void
    {
        $normalUser = User::factory()->create([
            'is_super_admin' => false,
        ]);

        $response = $this->actingAs($normalUser)->get('/superadmin');
        $response->assertForbidden();

        $normalUser->delete();
    }

    public function test_super_admin_can_access_filament_dashboard(): void
    {
        $superAdmin = User::factory()->create([
            'is_super_admin' => true,
        ]);

        $response = $this->actingAs($superAdmin)->get('/superadmin');
        $response->assertSuccessful();

        $superAdmin->delete();
    }
}
