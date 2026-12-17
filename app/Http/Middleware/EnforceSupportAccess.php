<?php

namespace App\Http\Middleware;

use App\Services\Platform\AuditLogger;
use App\Services\Platform\SupportAccessService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs after InitializeTenancyForAdmin. Keeps support sessions read-only by
 * default, blocks sensitive targets, and logs every supported action.
 */
class EnforceSupportAccess
{
    public function __construct(
        private readonly SupportAccessService $support,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $session = $request->attributes->get('support_access_session');

        if ($session === null) {
            return $next($request);
        }

        $user = $request->user();

        if (! $session->isActive()) {
            return response()->json([
                'message' => 'Phiên truy cập hỗ trợ đã hết hạn hoặc đã kết thúc.',
                'code' => 'support_access_expired',
            ], 403);
        }

        $method = strtoupper($request->method());
        $path = trim($request->path(), '/');
        $scopedPath = preg_replace('#^api/#', '', $path) ?? $path;
        $isRead = in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);

        // Never allow changing permissions, bank accounts or secrets.
        $sensitivePrefixes = (array) config('platform.support_access.sensitive_prefixes', []);
        $sensitive = false;
        foreach ($sensitivePrefixes as $prefix) {
            if (str_starts_with($scopedPath, trim($prefix, '/'))) {
                $sensitive = true;
                break;
            }
        }

        if (! $isRead) {
            if ($sensitive) {
                $this->audit->record($user, 'support_access.blocked', 'tenant', $session->tenant_id, 'denied', 'Không cho phép thay đổi cấu hình nhạy cảm trong phiên hỗ trợ.', [
                    'support_session_id' => $session->id,
                    'method' => $method,
                    'path' => $path,
                ]);

                return response()->json([
                    'message' => 'Không được thay đổi quyền, tài khoản ngân hàng hoặc bí mật trong phiên hỗ trợ.',
                    'code' => 'support_forbidden',
                ], 403);
            }

            if ($session->read_only) {
                $this->audit->record($user, 'support_access.blocked', 'tenant', $session->tenant_id, 'denied', 'Phiên hỗ trợ chỉ đọc.', [
                    'support_session_id' => $session->id,
                    'method' => $method,
                    'path' => $path,
                ]);

                return response()->json([
                    'message' => 'Phiên truy cập hỗ trợ chỉ được đọc.',
                    'code' => 'support_read_only',
                ], 403);
            }
        }

        $session->increment('actions_count');

        $this->audit->record(
            $user,
            $isRead ? 'support_access.read' : 'support_access.write',
            'tenant',
            $session->tenant_id,
            'success',
            $session->reason,
            ['method' => $method, 'path' => $path],
            ['support_session_id' => $session->id, 'real_actor_id' => $user->id, 'tenant_id' => $session->tenant_id],
        );

        $response = $next($request);
        $response->headers->set('X-Support-Session', (string) $session->id);

        return $response;
    }
}
