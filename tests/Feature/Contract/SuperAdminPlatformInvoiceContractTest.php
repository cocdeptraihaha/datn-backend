<?php

namespace Tests\Feature\Contract;

use App\Models\Plan;
use App\Models\PlatformInvoice;
use App\Models\Tenant;
use App\Models\User;
use Database\Factories\TenantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SuperAdminPlatformInvoiceContractTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = 'http://platform.localhost/api/superadmin/invoices';

    private User $superAdmin;

    private Plan $plan;

    private Tenant $tenant;

    private int $invoiceSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'tenancy.root_domain' => 'localhost',
            'tenancy.platform_domain' => 'platform.localhost',
            'tenancy.bootstrappers' => [],
        ]);

        $this->superAdmin = User::factory()->create(['is_super_admin' => true]);

        $this->plan = Plan::create([
            'name' => 'Pro',
            'slug' => 'pro',
            'price' => 99000,
            'interval' => 'month',
        ]);

        $this->tenant = $this->makeTenant(['store_name' => '  Acme Store  ']);
    }

    public function test_combined_filters_and_ordered_pagination_include_null_plan_and_exclude_unrelated_data(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $otherTenant = $this->makeTenant(['id' => '0']);

        $first = $this->invoice(['invoice_number' => 'INV-1', 'status' => 'paid']);
        $second = $this->invoice([
            'invoice_number' => 'INV-2',
            'status' => 'paid',
            'plan_id' => null,
            'billing_start' => '2026-05-01',
            'billing_end' => '2026-05-31',
        ]);
        $third = $this->invoice([
            'invoice_number' => 'INV-3',
            'status' => 'paid',
            'paid_at' => '2026-06-01 10:00:00',
        ]);

        $this->invoice(['invoice_number' => 'INV-PENDING', 'status' => 'pending']);
        $this->invoice([
            'tenant_id' => $otherTenant->id,
            'invoice_number' => 'INV-OTHER',
            'status' => 'paid',
        ]);

        $query = '?status=paid&tenant_id='.$this->tenant->id.'&per_page=2';

        $response = $this->getJson(self::ENDPOINT.$query.'&page=1');

        $response->assertOk()
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.invoice_number', 'INV-3')
            ->assertJsonPath('data.1.invoice_number', 'INV-2')
            ->assertJsonPath('data.0.id', $third->id)
            ->assertJsonPath('data.0.amount', '100000.00')
            ->assertJsonPath('data.0.status', 'paid')
            ->assertJsonPath('data.0.paid_at', Carbon::parse('2026-06-01 10:00:00')->toIso8601String())
            ->assertJsonPath('data.0.tenant.id', (string) $this->tenant->id)
            ->assertJsonPath('data.0.tenant.name', 'Acme Store')
            ->assertJsonPath('data.0.plan.id', $this->plan->id)
            ->assertJsonPath('data.0.plan.name', 'Pro')
            ->assertJsonPath('data.1.plan', null)
            ->assertJsonPath('data.1.billing_start', '2026-05-01')
            ->assertJsonPath('data.1.billing_end', '2026-05-31')
            ->assertJsonMissing(['invoice_number' => 'INV-PENDING'])
            ->assertJsonMissing(['invoice_number' => 'INV-OTHER']);

        $this->assertSame($second->id, $response->json('data.1.id'));

        $this->getJson(self::ENDPOINT.$query.'&page=2')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $first->id)
            ->assertJsonPath('data.0.invoice_number', 'INV-1');

        $this->getJson(self::ENDPOINT.'?tenant_id=0')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.invoice_number', 'INV-OTHER');
    }

    public function test_soft_deleted_invoices_are_excluded(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $kept = $this->invoice(['invoice_number' => 'INV-KEPT']);
        $deleted = $this->invoice(['invoice_number' => 'INV-DELETED']);
        $deleted->delete();

        $this->getJson(self::ENDPOINT)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $kept->id)
            ->assertJsonMissing(['invoice_number' => 'INV-DELETED']);
    }

    #[DataProvider('invalidFilterProvider')]
    public function test_invalid_filters_are_rejected(string $query): void
    {
        Sanctum::actingAs($this->superAdmin);

        $this->getJson(self::ENDPOINT.$query)->assertUnprocessable();
    }

    public static function invalidFilterProvider(): array
    {
        return [
            'invalid status' => ['?status=cancelled'],
            'zero page' => ['?page=0'],
            'per_page above max' => ['?per_page=101'],
            'per_page zero' => ['?per_page=0'],
            'tenant_id too long' => ['?tenant_id='.str_repeat('a', 256)],
        ];
    }

    public function test_guest_is_unauthenticated(): void
    {
        $this->getJson(self::ENDPOINT)->assertUnauthorized();
    }

    public function test_regular_user_is_forbidden(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson(self::ENDPOINT)->assertForbidden();
    }

    public function test_platform_host_separation_returns_not_found_on_root_domain(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $this->getJson('http://localhost/api/superadmin/invoices')
            ->assertNotFound();
    }

    private function makeTenant(array $attributes): Tenant
    {
        return Event::fakeFor(
            fn () => TenantFactory::new()->create(array_merge(['status' => 'active'], $attributes))
        );
    }

    private function invoice(array $attributes = []): PlatformInvoice
    {
        $this->invoiceSequence++;

        return PlatformInvoice::create(array_merge([
            'tenant_id' => $this->tenant->id,
            'plan_id' => $this->plan->id,
            'invoice_number' => 'INV-'.$this->invoiceSequence,
            'amount' => 100000,
            'status' => 'paid',
        ], $attributes));
    }
}
