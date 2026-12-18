<?php

namespace Tests\Feature;

use Tests\TestCase;

class CorsTest extends TestCase
{
    public function test_cors_config_builds_subdomain_pattern_only_for_a_real_root_domain(): void
    {
        $initialOrigins = config('cors.allowed_origins');
        $initialPatterns = config('cors.allowed_origins_patterns');

        $local = $this->loadCorsConfig([
            'TENANCY_ROOT_DOMAIN' => 'localhost',
            'CORS_ALLOWED_ORIGINS' => '*',
        ]);

        $this->assertSame(['*'], $local['allowed_origins']);
        $this->assertSame([], $local['allowed_origins_patterns']);
        $this->assertFalse($local['supports_credentials']);

        $real = $this->loadCorsConfig([
            'TENANCY_ROOT_DOMAIN' => 'tenantify.id.vn',
            'CORS_ALLOWED_ORIGINS' => 'https://tenantify.id.vn, https://platform.tenantify.id.vn, http://localhost:3000',
        ]);

        $this->assertSame([
            'https://tenantify.id.vn',
            'https://platform.tenantify.id.vn',
            'http://localhost:3000',
        ], $real['allowed_origins']);
        $this->assertCount(1, $real['allowed_origins_patterns']);
        $pattern = $real['allowed_origins_patterns'][0];
        $this->assertMatchesRegularExpression($pattern, 'https://shop-a.tenantify.id.vn');
        $this->assertDoesNotMatchRegularExpression($pattern, 'https://shop-a.tenantify.id.vn.evil.test');
        $this->assertDoesNotMatchRegularExpression($pattern, 'http://shop-a.tenantify.id.vn');
        $this->assertSame($initialOrigins, config('cors.allowed_origins'));
        $this->assertSame($initialPatterns, config('cors.allowed_origins_patterns'));
    }

    public function test_cors_preflight_allows_configured_and_tenant_origins_without_credentials(): void
    {
        config(['cors' => $this->loadCorsConfig([
            'TENANCY_ROOT_DOMAIN' => 'tenantify.id.vn',
            'CORS_ALLOWED_ORIGINS' => 'https://tenantify.id.vn,https://platform.tenantify.id.vn,http://localhost:3000',
        ])]);

        foreach ([
            'https://tenantify.id.vn',
            'https://platform.tenantify.id.vn',
            'http://localhost:3000',
            'https://shop-a.tenantify.id.vn',
        ] as $origin) {
            $response = $this->withHeaders([
                'Origin' => $origin,
                'Access-Control-Request-Method' => 'POST',
                'Access-Control-Request-Headers' => 'authorization,x-tenant-host',
            ])->options('https://api.tenantify.id.vn/api/auth/login');

            $response->assertStatus(204);
            $response->assertHeader('Access-Control-Allow-Origin', $origin);
            $this->assertFalse($response->headers->has('Access-Control-Allow-Credentials'));
        }

        $blocked = $this->withHeaders([
            'Origin' => 'https://evil.example.test',
            'Access-Control-Request-Method' => 'POST',
        ])->options('https://api.tenantify.id.vn/api/auth/login');

        $this->assertFalse($blocked->headers->has('Access-Control-Allow-Origin'));
    }

    private function loadCorsConfig(array $env): array
    {
        $saved = [];

        foreach ($env as $key => $value) {
            $saved[$key] = [getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null];
            putenv($key.'='.$value);
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }

        try {
            return require config_path('cors.php');
        } finally {
            foreach ($saved as $key => [$putenv, $envValue, $serverValue]) {
                if ($putenv === false) {
                    putenv($key);
                } else {
                    putenv($key.'='.$putenv);
                }

                if ($envValue === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $envValue;
                }

                if ($serverValue === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $serverValue;
                }
            }
        }
    }
}
