<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\SupportTicket;
use App\Services\Platform\SupportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TenantSupportTicketController extends Controller
{
    public function __construct(private readonly SupportService $support) {}

    public function index(Request $request): JsonResponse
    {
        return ApiResponse::collection($this->support->listTenantTickets((string) tenant('id')));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'subject' => 'required|string|max:255',
            'body' => 'required|string|max:10000',
            'category' => 'nullable|string|max:80',
            'priority' => ['nullable', 'string', Rule::in(['low', 'normal', 'high', 'urgent'])],
        ]);

        $ticket = $this->support->createTicketByTenant($request->user(), (string) tenant('id'), $validated);

        return ApiResponse::entity($this->support->ticketRow($ticket, false), 'Support ticket created.', [], 201);
    }

    public function show(SupportTicket $ticket): JsonResponse
    {
        $ticket = $this->support->tenantTicket((string) tenant('id'), $ticket->id);

        return ApiResponse::item($this->support->ticketRow($ticket, false));
    }

    public function reply(Request $request, SupportTicket $ticket): JsonResponse
    {
        $validated = $request->validate([
            'body' => 'required|string|max:10000',
        ]);

        $ticket = $this->support->replyByTenant($request->user(), (string) tenant('id'), $ticket->id, $validated['body']);

        return ApiResponse::entity($this->support->ticketRow($ticket, false), 'Reply added.');
    }
}
