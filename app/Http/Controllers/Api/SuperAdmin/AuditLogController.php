<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'actor_id' => 'nullable|integer',
            'action' => 'nullable|string|max:120',
            'status' => 'nullable|string|in:success,denied,failed',
            'target_type' => 'nullable|string|max:120',
            'target_id' => 'nullable|string|max:120',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $query = AuditLog::query()->orderByDesc('id');

        if (($validated['actor_id'] ?? null) !== null) {
            $query->where('actor_id', $validated['actor_id']);
        }
        if (($validated['action'] ?? null) !== null) {
            $query->where('action', $validated['action']);
        }
        if (($validated['status'] ?? null) !== null) {
            $query->where('status', $validated['status']);
        }
        if (($validated['target_type'] ?? null) !== null) {
            $query->where('target_type', $validated['target_type']);
        }
        if (($validated['target_id'] ?? null) !== null) {
            $query->where('target_id', $validated['target_id']);
        }
        if (($validated['from'] ?? null) !== null) {
            $query->where('created_at', '>=', $validated['from']);
        }
        if (($validated['to'] ?? null) !== null) {
            $query->where('created_at', '<=', $validated['to'].' 23:59:59');
        }

        $logs = $query->paginate((int) ($validated['per_page'] ?? 15), ['*'], 'page', $validated['page'] ?? 1)
            ->withQueryString()
            ->through(fn (AuditLog $log) => $this->row($log));

        return ApiResponse::paginated($logs);
    }

    public function show(AuditLog $auditLog): JsonResponse
    {
        return ApiResponse::item($this->row($auditLog));
    }

    /**
     * @return array<string, mixed>
     */
    private function row(AuditLog $log): array
    {
        return [
            'id' => $log->id,
            'actor_id' => $log->actor_id,
            'actor_email' => $log->actor_email,
            'actor_role' => $log->actor_role,
            'action' => $log->action,
            'target_type' => $log->target_type,
            'target_id' => $log->target_id,
            'reason' => $log->reason,
            'status' => $log->status,
            'ip' => $log->ip,
            'user_agent' => $log->user_agent,
            'changes' => $log->changes,
            'metadata' => $log->metadata,
            'created_at' => $log->created_at?->toIso8601String(),
        ];
    }
}
