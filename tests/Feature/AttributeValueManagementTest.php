<?php

namespace Tests\Feature;

use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\User;
use App\Models\UserTenant;
use Database\Factories\TenantFactory;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesProductFixtures;
use Tests\TenantApiTestCase;

class AttributeValueManagementTest extends TenantApiTestCase
{
    use CreatesProductFixtures;

    public function test_permissions_and_tenant_membership_guard_value_writes(): void
    {
        [, , $domain] = $this->actingAsTenantRole('staff');
        $color = Attribute::create(['name' => 'Màu sắc', 'code' => 'color', 'type' => 'color']);
        $red = AttributeValue::create(['attribute_id' => $color->id, 'value' => 'red']);
        $url = $this->adminUrl('admin/attributes/values/'.$red->id);

        $this->getJson($this->adminUrl('admin/attributes'))->assertOk();
        $this->putJson($url, ['value' => 'crimson'])->assertForbidden();
        $this->deleteJson($url)->assertForbidden();
        $this->postJson($this->adminUrl('admin/attributes/'.$color->id.'/values'), ['value' => 'black'])->assertForbidden();
        $this->assertSame('red', $red->fresh()->value);

        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create());

        $staff = User::factory()->create();
        UserTenant::create([
            'user_id' => $staff->id,
            'tenant_id' => $tenant->id,
            'role' => 'staff',
            'permissions' => ['attributes.view', 'attributes.manage'],
        ]);
        Sanctum::actingAs($staff);
        $this->withHeader('X-Tenant-Id', $tenant->id)
            ->putJson($url, ['value' => 'crimson'])
            ->assertOk()
            ->assertJsonPath('data.value', 'crimson');

        [, , $otherDomain] = $this->actingAsTenantRole('owner');
        $this->withHeader('X-Tenant-Id', $tenant->id)
            ->putJson($url, ['value' => 'blocked'])
            ->assertForbidden();
        $this->withHeader('X-Tenant-Id', $tenant->id)
            ->deleteJson($url)
            ->assertForbidden();
        $this->assertStringNotContainsString($otherDomain, $domain);
    }
}
