<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\SupportAccessSession;
use App\Models\Tenant;
use App\Services\Platform\AuditLogger;
use App\Services\Platform\PlatformPermissionService;
use App\Services\Platform\SupportAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SupportAccessController extends Controller
{
    public function __construct(
        private readonly SupportAccessService $support,
        private readonly PlatformPermissionService $permissions,
        private readonly AuditLogger $audit,
    ) {}

    public function index(): JsonResponse
    {
        return ApiResponse::collection(
            SupportAccessSession::query()->orderByDesc('id')->get()
                ->map(fn (SupportAccessSession $session) => $this->support->row($session))
                ->all(),
        );
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => 'required|string|exists:tenants,id',
            'reason' => 'required|string|max:500',
            'duration_minutes' => 'nullable|integer|min:1|max:'.(int) config('platform.support_access.max_minutes', 240),
            'read_only' => 'nullable|boolean',
        ]);

        $tenant = Tenant::query()->findOrFail($validated['tenant_id']);
        $session = $this->support->start(
            $request->user(),
            $tenant,
            $validated['reason'],
            $validated['duration_minutes'] ?? null,
            (bool) ($validated['read_only'] ?? true),
        );

        return ApiResponse::entity($this->support->row($session), 'Support access session started.', [], 201);
    }

    public function show(SupportAccessSession $supportAccess): JsonResponse
    {
        return ApiResponse::item($this->support->row($supportAccess));
    }

    public function workspace(Request $request, SupportAccessSession $supportAccess): JsonResponse
    {
        $actor = $request->user();

        if (! $this->permissions->allows($actor, 'support.access')) {
            return $this->denyWorkspace($actor, $supportAccess, 'Thiếu quyền support.access.', 'support_access_forbidden');
        }

        if ($supportAccess->platform_user_id !== $actor->id) {
            return $this->denyWorkspace($actor, $supportAccess, 'Phiên truy cập hỗ trợ không thuộc nhân sự đang yêu cầu.', 'support_access_forbidden');
        }

        if (! $supportAccess->isActive()) {
            return $this->denyWorkspace($actor, $supportAccess, 'Phiên truy cập hỗ trợ đã hết hạn hoặc đã kết thúc.', 'support_access_expired');
        }

        $tenant = Tenant::query()->find($supportAccess->tenant_id);

        if ($tenant === null) {
            $this->audit->record(
                $actor,
                'support_access.workspace_denied',
                'tenant',
                $supportAccess->tenant_id,
                'denied',
                'Không tìm thấy cửa hàng của phiên hỗ trợ.',
                [],
                ['support_session_id' => $supportAccess->id, 'real_actor_id' => $actor->id],
            );

            return response()->json(['message' => 'Không tìm thấy cửa hàng của phiên hỗ trợ.', 'code' => 'tenant_not_found'], 404);
        }

        $products = [];
        $orders = [];

        $tenant->run(function () use (&$products, &$orders): void {
            if (Schema::hasTable('products')) {
                $products = DB::table('products')
                    ->orderBy('id')
                    ->limit(10)
                    ->get(['id', 'name'])
                    ->map(fn ($row) => ['id' => (int) $row->id, 'name' => (string) $row->name])
                    ->all();
            }

            if (Schema::hasTable('orders')) {
                $orders = DB::table('orders')
                    ->orderByDesc('id')
                    ->limit(10)
                    ->get(['id', 'status'])
                    ->map(fn ($row) => ['id' => (int) $row->id, 'status' => (string) $row->status])
                    ->all();
            }
        });

        $supportAccess->increment('actions_count');

        $this->audit->record(
            $actor,
            'support_access.workspace_read',
            'tenant',
            $tenant->id,
            'success',
            $supportAccess->reason,
            ['products_sampled' => count($products), 'orders_sampled' => count($orders)],
            ['support_session_id' => $supportAccess->id, 'real_actor_id' => $actor->id],
        );

        return ApiResponse::item([
            'tenant' => [
                'id' => (string) $tenant->id,
                'store_name' => (string) ($tenant->store_name ?? $tenant->id),
                'status' => (string) $tenant->status,
            ],
            'products' => $products,
            'orders' => $orders,
            'expires_at' => $supportAccess->expires_at?->toIso8601String(),
        ]);
    }

    private function denyWorkspace($actor, SupportAccessSession $session, string $message, string $code): JsonResponse
    {
        $this->audit->record(
            $actor,
            'support_access.workspace_denied',
            'tenant',
            $session->tenant_id,
            'denied',
            $message,
            [],
            ['support_session_id' => $session->id, 'real_actor_id' => $actor?->id],
        );

        return response()->json(['message' => $message, 'code' => $code], 403);
    }

    public function end(Request $request, SupportAccessSession $supportAccess): JsonResponse
    {
        $actor = $request->user();

        if ($supportAccess->platform_user_id !== $actor->id && ! $this->permissions->isSuperAdmin($actor)) {
            return response()->json(['message' => 'Forbidden: only the session owner or super admin can end it.'], 403);
        }

        $session = $this->support->end($supportAccess, $actor);

        return ApiResponse::entity($this->support->row($session), 'Support access session ended.');
    }
}
