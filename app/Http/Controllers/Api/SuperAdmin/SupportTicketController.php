<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\SupportTicket;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Platform\SupportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SupportTicketController extends Controller
{
    public function __construct(private readonly SupportService $support) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'string', Rule::in(['open', 'pending', 'resolved', 'closed'])],
            'assigned_to' => 'nullable|integer',
            'tenant_id' => 'nullable|string|max:255',
        ]);

        return ApiResponse::collection($this->support->listTickets($validated));
    }

    public function show(SupportTicket $ticket): JsonResponse
    {
        $ticket = $this->support->findTicket($ticket->id);
        $tenant = Tenant::query()->find($ticket->tenant_id);

        return ApiResponse::item($this->support->ticketRow($ticket, true) + [
            'tenant' => $tenant ? [
                'id' => $tenant->id,
                'name' => $tenant->store_name ?? $tenant->id,
                'status' => $tenant->status,
            ] : null,
        ]);
    }

    public function assign(Request $request, SupportTicket $ticket): JsonResponse
    {
        $validated = $request->validate(['assigned_to' => 'required|integer|exists:users,id']);
        $assignee = User::query()->findOrFail($validated['assigned_to']);
        $ticket = $this->support->assign($ticket, $assignee, $request->user());

        return ApiResponse::entity($this->support->ticketRow($ticket, true), 'Ticket assigned.');
    }

    public function message(Request $request, SupportTicket $ticket): JsonResponse
    {
        $validated = $request->validate([
            'body' => 'required|string|max:10000',
            'is_internal' => 'nullable|boolean',
        ]);

        $ticket = $this->support->replyByPlatform(
            $ticket,
            $request->user(),
            $validated['body'],
            (bool) ($validated['is_internal'] ?? false),
        );

        return ApiResponse::entity($this->support->ticketRow($ticket, true), 'Reply added.');
    }

    public function close(Request $request, SupportTicket $ticket): JsonResponse
    {
        $ticket = $this->support->close($ticket, $request->user());

        return ApiResponse::entity($this->support->ticketRow($ticket, true), 'Ticket closed.');
    }

    public function reopen(Request $request, SupportTicket $ticket): JsonResponse
    {
        $ticket = $this->support->reopen($ticket, $request->user());

        return ApiResponse::entity($this->support->ticketRow($ticket, true), 'Ticket reopened.');
    }
}
