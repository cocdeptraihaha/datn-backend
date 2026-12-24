<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\OwnershipTransfer;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use Database\Factories\TenantFactory;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TenantApiTestCase;

class OwnershipTransferPreviewTest extends TenantApiTestCase
{
    private function makeTenant(string $id): Tenant
    {
        return Event::fakeFor(fn () => TenantFactory::new()->create([
            'id' => $id,
            'status' => 'active',
        ]));
    }

    /**
     * @return array{owner: User, targetB: User, targetC: User, tenant: Tenant, subscription: Subscription, base: string}
     */
    private function createTransferScenario(): array
    {
        $owner = User::factory()->create(['email' => 'metric.owner@example.test']);
        $targetB = User::factory()->create(['email' => 'metric.target-b@example.test']);
        $targetC = User::factory()->create(['email' => 'metric.target-c@example.test']);
        $superadmin = User::factory()->create(['is_super_admin' => true]);
        $plan = Plan::create([
            'name' => 'Metric Plan',
            'slug' => 'metric-plan',
            'price' => 100000,
            'interval' => 'month',
            'is_active' => true,
        ]);
        $tenant = $this->makeTenant('metric-u26-shop');
        UserTenant::create(['user_id' => $owner->id, 'tenant_id' => $tenant->id, 'role' => 'owner']);
        UserTenant::create(['user_id' => $targetB->id, 'tenant_id' => $tenant->id, 'role' => 'staff']);
        $subscription = Subscription::create([
            'tenant_id' => $tenant->id,
            'user_id' => $owner->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
        ]);

        Sanctum::actingAs($superadmin);

        return [
            'owner' => $owner,
            'targetB' => $targetB,
            'targetC' => $targetC,
            'tenant' => $tenant,
            'subscription' => $subscription,
            'base' => "http://platform.localhost/api/superadmin/tenants/{$tenant->id}",
        ];
    }

    public function test_uc_26_ownership_transfer_requires_positive_expected_owner_id_from_preview(): void
    {
        [
            'owner' => $owner,
            'targetB' => $targetB,
            'targetC' => $targetC,
            'tenant' => $tenant,
            'subscription' => $subscription,
            'base' => $base,
        ] = $this->createTransferScenario();

        $previewB = $this->getJson($base.'/transfer-owner/preview?target_user_id='.$targetB->id)
            ->assertOk()
            ->assertJsonPath('data.current_owner.id', $owner->id)
            ->assertJsonPath('data.new_owner.id', $targetB->id);
        $this->assertContains('expected_owner_id', $previewB->json('data.confirmation.requires'));
        $this->assertContains($subscription->id, $previewB->json('data.impact.subscriptions_moved'));

        $previewC = $this->getJson($base.'/transfer-owner/preview?target_user_id='.$targetC->id)
            ->assertOk()
            ->assertJsonPath('data.current_owner.id', $owner->id)
            ->assertJsonPath('data.new_owner.id', $targetC->id);
        $this->assertContains('expected_owner_id', $previewC->json('data.confirmation.requires'));
        $this->assertContains($subscription->id, $previewC->json('data.impact.subscriptions_moved'));

        $this->postJson($base.'/transfer-owner', [
            'target_user_id' => $targetC->id,
            'target_email' => $targetC->email,
            'confirm' => true,
            'reason' => 'Thiếu chủ hiện tại từ xem trước',
        ])->assertStatus(422)->assertJsonValidationErrors(['expected_owner_id']);

        $this->postJson($base.'/transfer-owner', [
            'target_user_id' => $targetC->id,
            'target_email' => $targetC->email,
            'expected_owner_id' => 0,
            'confirm' => true,
            'reason' => 'Chủ hiện tại không hợp lệ',
        ])->assertStatus(422)->assertJsonValidationErrors(['expected_owner_id']);

        $this->assertSame($owner->id, UserTenant::query()->where('tenant_id', $tenant->id)->where('role', 'owner')->value('user_id'));
        $this->assertSame($owner->id, $subscription->fresh()->user_id);
        $this->assertSame(0, OwnershipTransfer::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(0, AuditLog::query()
            ->where('action', 'tenant.owner_transferred')
            ->where('target_id', $tenant->id)
            ->count());
    }

    public function test_uc_26_stale_ownership_transfer_confirmation_is_rejected_with_expected_owner_id(): void
    {
        [
            'owner' => $owner,
            'targetB' => $targetB,
            'targetC' => $targetC,
            'tenant' => $tenant,
            'subscription' => $subscription,
            'base' => $base,
        ] = $this->createTransferScenario();

        $this->getJson($base.'/transfer-owner/preview?target_user_id='.$targetB->id)
            ->assertOk()
            ->assertJsonPath('data.current_owner.id', $owner->id)
            ->assertJsonPath('data.new_owner.id', $targetB->id);

        $this->getJson($base.'/transfer-owner/preview?target_user_id='.$targetC->id)
            ->assertOk()
            ->assertJsonPath('data.current_owner.id', $owner->id)
            ->assertJsonPath('data.new_owner.id', $targetC->id);

        $this->postJson($base.'/transfer-owner', [
            'target_user_id' => $targetC->id,
            'target_email' => $targetC->email,
            'expected_owner_id' => $owner->id,
            'confirm' => true,
            'reason' => 'Chuyển cửa hàng cho chủ mới C',
        ])->assertOk();

        $this->assertSame(1, UserTenant::query()->where('tenant_id', $tenant->id)->where('role', 'owner')->count());
        $this->assertSame($targetC->id, UserTenant::query()->where('tenant_id', $tenant->id)->where('role', 'owner')->value('user_id'));
        $this->assertSame('admin', UserTenant::query()->where('tenant_id', $tenant->id)->where('user_id', $owner->id)->value('role'));
        $this->assertSame('staff', UserTenant::query()->where('tenant_id', $tenant->id)->where('user_id', $targetB->id)->value('role'));
        $this->assertSame($targetC->id, $subscription->fresh()->user_id);
        $this->assertSame(1, OwnershipTransfer::query()->where('tenant_id', $tenant->id)->count());
        $validTransfer = OwnershipTransfer::query()->where('tenant_id', $tenant->id)->sole();
        $this->assertSame($owner->id, $validTransfer->from_user_id);
        $this->assertSame($targetC->id, $validTransfer->to_user_id);
        $successfulAudit = AuditLog::query()
            ->where('action', 'tenant.owner_transferred')
            ->where('target_id', $tenant->id)
            ->where('status', 'success')
            ->sole();
        $auditCountBeforeStale = AuditLog::query()->count();

        $stale = $this->postJson($base.'/transfer-owner', [
            'target_user_id' => $targetB->id,
            'target_email' => $targetB->email,
            'expected_owner_id' => $owner->id,
            'confirm' => true,
            'reason' => 'Xác nhận cũ sau khi đã đổi chủ',
        ]);

        $stale->assertStatus(422)->assertJsonValidationErrors(['expected_owner_id']);
        $this->assertStringContainsString('tải lại xem trước', (string) $stale->json('errors.expected_owner_id.0'));

        $this->assertSame(1, UserTenant::query()->where('tenant_id', $tenant->id)->where('role', 'owner')->count());
        $this->assertSame($targetC->id, UserTenant::query()->where('tenant_id', $tenant->id)->where('role', 'owner')->value('user_id'));
        $this->assertSame('admin', UserTenant::query()->where('tenant_id', $tenant->id)->where('user_id', $owner->id)->value('role'));
        $this->assertSame('staff', UserTenant::query()->where('tenant_id', $tenant->id)->where('user_id', $targetB->id)->value('role'));
        $this->assertSame($targetC->id, $subscription->fresh()->user_id);
        $this->assertSame(1, OwnershipTransfer::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame($owner->id, $validTransfer->fresh()->from_user_id);
        $this->assertSame($targetC->id, $validTransfer->fresh()->to_user_id);
        $this->assertSame($auditCountBeforeStale, AuditLog::query()->count());
        $this->assertSame(1, AuditLog::query()
            ->where('action', 'tenant.owner_transferred')
            ->where('target_id', $tenant->id)
            ->where('status', 'success')
            ->count());
        $this->assertSame($successfulAudit->id, AuditLog::query()
            ->where('action', 'tenant.owner_transferred')
            ->where('target_id', $tenant->id)
            ->sole()
            ->id);
    }
}
