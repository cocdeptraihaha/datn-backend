<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\BackupRun;
use App\Services\Platform\BackupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class BackupController extends Controller
{
    public function __construct(private readonly BackupService $backups) {}

    public function index(): JsonResponse
    {
        return ApiResponse::collection(
            BackupRun::query()->orderByDesc('id')->get()->map(fn (BackupRun $run) => $this->row($run))->all(),
        );
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'scope' => 'nullable|string|in:central',
        ]);

        $run = $this->backups->create($request->user(), $validated['scope'] ?? 'central');

        if ($run->status !== 'completed') {
            return response()->json([
                'message' => 'Backup failed: '.($run->error ?: 'unknown error'),
                'data' => $this->row($run),
            ], 502);
        }

        return ApiResponse::entity($this->row($run), 'Backup completed.', [], 201);
    }

    public function show(BackupRun $backup): JsonResponse
    {
        return ApiResponse::item($this->row($backup));
    }

    public function restoreDrill(Request $request, BackupRun $backup): JsonResponse
    {
        try {
            $report = $this->backups->restoreDrill($backup, $request->user());
        } catch (RuntimeException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'code' => 'restore_drill_failed',
            ], 422);
        }

        return ApiResponse::entity([
            'run' => $this->row($backup->fresh()),
            'report' => $report,
        ], 'Restore drill completed into an isolated copy.');
    }

    private function row(BackupRun $run): array
    {
        return [
            'id' => $run->id,
            'filename' => $run->filename,
            'disk' => $run->disk,
            'scope' => $run->scope,
            'status' => $run->status,
            'started_at' => $run->started_at?->toIso8601String(),
            'finished_at' => $run->finished_at?->toIso8601String(),
            'size_bytes' => $run->size_bytes,
            'checksum' => $run->checksum,
            'triggered_by' => $run->triggered_by,
            'restore_drill_at' => $run->restore_drill_at?->toIso8601String(),
            'restore_duration_ms' => $run->restore_duration_ms,
            'restore_report' => $run->restore_report,
            'error' => $run->error,
        ];
    }
}
