<?php

namespace Tests\Feature;

use App\Models\CustomerAccount;
use Database\Factories\TenantFactory;
use Illuminate\Support\Facades\Event;
use Tests\TenantApiTestCase;

class CustomerSsoFlowTest extends TenantApiTestCase
{
    private function makeTenant(): array
    {
        $tenant = Event::fakeFor(fn () => TenantFactory::new()->create());
        $domain = 'sso-'.fake()->unique()->numerify('######').'.localhost';
        $tenant->domains()->create(['domain' => $domain]);

        return [$tenant, $domain];
    }

    private function withBearer(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    private function ssoLogin(): string
    {
        CustomerAccount::create([
            'name' => 'SSO Customer',
            'email' => 'sso@example.test',
            'password' => 'secret-pass',
        ]);

        return $this->postJson($this->adminUrl('customer/sso/login'), [
            'email' => 'sso@example.test',
            'password' => 'secret-pass',
        ])->assertOk()->json('token');
    }

    private function issueCode(string $ssoToken, string $domain, ?string $state = null): array
    {
        $response = $this->withBearer($ssoToken)
            ->postJson($this->adminUrl('customer/sso/code'), array_filter([
                'domain' => $domain,
                'state' => $state,
            ]))
            ->assertOk();

        parse_str((string) parse_url($response->json('redirect_url'), PHP_URL_QUERY), $query);

        return [$query['code'], $response->json('redirect_url'), $query['state'] ?? null];
    }

    public function test_root_sso_code_exchanges_for_a_tenant_session(): void
    {
        [, $domain] = $this->makeTenant();
        $ssoToken = $this->ssoLogin();

        [$code, $redirectUrl, $returnedState] = $this->issueCode($ssoToken, $domain, 'state-abc');
        $this->assertStringContainsString($domain, $redirectUrl);
        $this->assertStringContainsString('/account/sso-callback', $redirectUrl);
        $this->assertSame('state-abc', $returnedState);

        $exchange = $this->postJson($this->tenantUrl($domain, 'customer/sso/exchange'), [
            'code' => $code,
        ])->assertOk()->assertJsonPath('account.email', 'sso@example.test');

        $tenantToken = $exchange->json('token');

        $this->withBearer($tenantToken)
            ->getJson($this->tenantUrl($domain, 'customer/me'))
            ->assertOk()
            ->assertJsonPath('account.email', 'sso@example.test');
    }

    public function test_sso_code_is_single_use_and_bound_to_its_tenant(): void
    {
        [, $domainA] = $this->makeTenant();
        [, $domainB] = $this->makeTenant();
        $ssoToken = $this->ssoLogin();

        [$code] = $this->issueCode($ssoToken, $domainA);

        $this->postJson($this->tenantUrl($domainB, 'customer/sso/exchange'), [
            'code' => $code,
        ])->assertForbidden();

        $this->postJson($this->tenantUrl($domainA, 'customer/sso/exchange'), [
            'code' => $code,
        ])->assertOk();

        $this->postJson($this->tenantUrl($domainA, 'customer/sso/exchange'), [
            'code' => $code,
        ])->assertUnprocessable();
    }

    public function test_sso_token_cannot_be_used_as_a_tenant_or_admin_session(): void
    {
        [, $domain] = $this->makeTenant();
        $ssoToken = $this->ssoLogin();

        $this->withBearer($ssoToken)
            ->getJson($this->tenantUrl($domain, 'customer/me'))
            ->assertForbidden();

        $this->withBearer($ssoToken)
            ->getJson('http://'.config('tenancy.root_domain').'/api/admin/dashboard')
            ->assertForbidden();
    }

    public function test_sso_logout_revokes_the_root_session(): void
    {
        [, $domain] = $this->makeTenant();
        $ssoToken = $this->ssoLogin();

        $this->withBearer($ssoToken)
            ->postJson($this->adminUrl('customer/sso/logout'))
            ->assertOk();

        $this->withBearer($ssoToken)
            ->postJson($this->adminUrl('customer/sso/code'), ['domain' => $domain])
            ->assertUnauthorized();
    }
}
