<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Announcement;
use App\Models\AnnouncementDelivery;
use App\Services\Platform\SupportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AnnouncementController extends Controller
{
    public function __construct(private readonly SupportService $support) {}

    public function index(): JsonResponse
    {
        return ApiResponse::collection($this->support->listAnnouncements());
    }

    public function store(Request $request): JsonResponse
    {
        $audienceType = $request->input('audience_type', 'all');
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'body' => 'required|string|max:10000',
            'audience_type' => ['sometimes', 'string', Rule::in(['all', 'tenants', 'plan'])],
            'audience_ids' => in_array($audienceType, ['tenants', 'plan'], true) ? 'required|array|min:1' : 'nullable|array',
            'audience_ids.*' => 'required|string|max:255',
            'channel' => ['sometimes', 'string', Rule::in(['in_app', 'email_simulated'])],
            'scheduled_at' => 'nullable|date',
        ]);

        $announcement = $this->support->createAnnouncement($validated, $request->user());

        return ApiResponse::entity($this->support->announcementRow($announcement), 'Announcement created.', [], 201);
    }

    public function show(Announcement $announcement): JsonResponse
    {
        $announcement->load('deliveries');

        return ApiResponse::item($this->support->announcementRow($announcement) + [
            'deliveries' => $announcement->deliveries->map(fn (AnnouncementDelivery $delivery) => [
                'id' => $delivery->id,
                'tenant_id' => $delivery->tenant_id,
                'channel' => $delivery->channel,
                'status' => $delivery->status,
                'sent_at' => $delivery->sent_at?->toIso8601String(),
                'simulated' => (bool) $delivery->simulated,
                'error' => $delivery->error,
            ])->all(),
        ]);
    }

    public function publish(Request $request, Announcement $announcement): JsonResponse
    {
        $result = $this->support->publishAnnouncement($announcement, $request->user());

        return ApiResponse::entity([
            'announcement' => $this->support->announcementRow($result['announcement']),
            'delivered' => $result['delivered'],
            'skipped' => $result['skipped'],
        ], 'Announcement published.');
    }

    public function revoke(Request $request, Announcement $announcement): JsonResponse
    {
        $announcement = $this->support->revokeAnnouncement($announcement, $request->user());

        return ApiResponse::entity($this->support->announcementRow($announcement), 'Announcement revoked.');
    }
}
