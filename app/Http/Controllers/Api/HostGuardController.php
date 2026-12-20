<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\TenantDomains;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

class HostGuardController extends Controller
{
    private const RATE_LIMIT_PER_MINUTE = 120;

    public function __invoke(Request $request): Response
    {
        $host = $this->normalizeHost($request->query('host'));
        $key = 'host-guard:'.hash('sha256', ($host ?? 'invalid').'|'.(string) $request->ip());

        if (! RateLimiter::attempt($key, self::RATE_LIMIT_PER_MINUTE, static fn (): bool => true, 60)) {
            return $this->noStore(429);
        }

        if ($host === null || TenantDomains::isReserved($host)) {
            return $this->noStore(404);
        }

        $connection = (string) config('tenancy.database.central_connection', config('database.default'));

        $exists = DB::connection($connection)
            ->table('domains')
            ->join('tenants', 'tenants.id', '=', 'domains.tenant_id')
            ->where('domains.domain', $host)
            ->whereIn('tenants.status', ['active', 'suspended'])
            ->exists();

        return $this->noStore($exists ? 204 : 404);
    }

    private function normalizeHost(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $host = strtolower(rtrim(trim($value), '.'));

        if ($host === '' || strlen($host) > 253) {
            return null;
        }

        if (! preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $host)) {
            return null;
        }

        return $host;
    }

    private function noStore(int $status): Response
    {
        return response()->noContent($status)->header('Cache-Control', 'no-store');
    }
}
