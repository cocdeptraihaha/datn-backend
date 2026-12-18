<?php

namespace Tests\Concerns;

use App\Models\User;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;

trait AssertsSuperAdminAccessBoundaries
{
    #[DataProvider('accessBoundaryProvider')]
    public function test_access_boundaries(string $actor, string $url, int $status): void
    {
        match ($actor) {
            'guest' => null,
            'regular' => Sanctum::actingAs(User::factory()->create()),
            'super_admin' => Sanctum::actingAs($this->superAdmin),
            default => throw new \InvalidArgumentException("Unknown actor [{$actor}]."),
        };

        $this->getJson($url)->assertStatus($status);
    }

    public static function accessBoundaryProvider(): array
    {
        return [
            'guest' => ['guest', self::ENDPOINT, 401],
            'regular user' => ['regular', self::ENDPOINT, 403],
            'wrong host' => ['super_admin', self::rootHostUrl(), 404],
        ];
    }

    private static function rootHostUrl(): string
    {
        $parts = parse_url(self::ENDPOINT);
        $rootHost = preg_replace('/^platform\./', '', $parts['host']);

        return ($parts['scheme'] ?? 'http').'://'.$rootHost.$parts['path'];
    }
}
