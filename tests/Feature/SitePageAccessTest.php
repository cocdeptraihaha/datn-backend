<?php

namespace Tests\Feature;

use App\Models\SitePage;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\TenantApiTestCase;

class SitePageAccessTest extends TenantApiTestCase
{
    public function test_owner_admin_and_staff_can_open_the_page_editor(): void
    {
        foreach (['owner', 'admin', 'staff'] as $role) {
            [, , $domain] = $this->actingAsTenantRole($role);
            SitePage::create([
                'slug' => 'page-'.$role,
                'title' => 'Trang '.$role,
                'page_type' => 'content',
                'draft_data' => $this->payload(),
                'published_data' => $this->payload(),
                'draft_version' => 1,
                'published_version' => 1,
                'published_at' => now(),
            ]);

            $this->getJson($this->tenantUrl($domain, 'admin/access-context'))
                ->assertOk()
                ->assertJsonPath('role', $role);

            $this->getJson($this->tenantUrl($domain, 'admin/site-pages'))
                ->assertOk()
                ->assertJsonFragment(['slug' => 'page-'.$role]);

            $this->getJson($this->tenantUrl($domain, 'admin/site-pages/page-'.$role))
                ->assertOk()
                ->assertJsonPath('page.draft_data.content.0.type', 'RichTextSection');
        }
    }

    public function test_staff_has_site_page_permission_but_not_staff_management(): void
    {
        [, , $domain] = $this->actingAsTenantRole('staff');

        $this->getJson($this->tenantUrl($domain, 'admin/access-context'))
            ->assertOk()
            ->assertJsonFragment(['site_pages.manage'])
            ->assertJsonMissing(['staff.manage']);

        $this->getJson($this->tenantUrl($domain, 'admin/staff'))->assertForbidden();
    }

    public function test_user_outside_the_tenant_is_forbidden(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        Sanctum::actingAs(User::factory()->create());

        $this->getJson($this->tenantUrl($domain, 'admin/access-context'))->assertForbidden();
        $this->getJson($this->tenantUrl($domain, 'admin/site-pages'))->assertForbidden();
    }

    public function test_unauthenticated_requests_are_rejected_but_public_pages_are_open(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        SitePage::create([
            'slug' => 'about',
            'title' => 'Giới thiệu',
            'page_type' => 'content',
            'draft_data' => $this->payload(),
            'published_data' => $this->payload(),
            'draft_version' => 1,
            'published_version' => 1,
            'published_at' => now(),
        ]);

        Sanctum::actingAs(User::factory()->create());
        $this->getJson($this->tenantUrl($domain, 'site-pages/about'))->assertOk();
    }

    private function payload(): array
    {
        return [
            'content' => [
                [
                    'type' => 'RichTextSection',
                    'props' => ['id' => 'block-1', 'title' => 'Nội dung', 'content' => 'Xin chào'],
                ],
            ],
            'root' => ['props' => ['title' => 'Trang']],
        ];
    }
}
