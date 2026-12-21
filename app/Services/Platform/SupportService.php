<?php

namespace App\Services\Platform;

use App\Models\Announcement;
use App\Models\AnnouncementDelivery;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\Tenant;
use App\Models\User;
use App\Services\MerchantRealtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class SupportService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listTickets(array $filters = []): array
    {
        return SupportTicket::query()
            ->with(['messages' => fn ($query) => $query->orderBy('id')])
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($filters['assigned_to'] ?? null, fn ($q, $assigned) => $q->where('assigned_to', $assigned))
            ->when($filters['tenant_id'] ?? null, fn ($q, $tenantId) => $q->where('tenant_id', $tenantId))
            ->orderByDesc('id')
            ->limit(200)
            ->get()
            ->map(fn (SupportTicket $ticket) => $this->ticketRow($ticket, true))
            ->all();
    }

    public function findTicket(int $id): SupportTicket
    {
        return SupportTicket::query()
            ->with(['messages' => fn ($query) => $query->orderBy('id')])
            ->findOrFail($id);
    }

    public function createTicketByTenant(User $user, string $tenantId, array $data): SupportTicket
    {
        $subject = trim((string) ($data['subject'] ?? ''));

        if ($subject === '' || trim((string) ($data['body'] ?? '')) === '') {
            throw ValidationException::withMessages(['subject' => ['Tiêu đề và nội dung là bắt buộc.']]);
        }

        $ticket = DB::connection($this->centralConnection())->transaction(function () use ($user, $tenantId, $data, $subject) {
            $priority = $data['priority'] ?? 'normal';

            $ticket = SupportTicket::create([
                'tenant_id' => $tenantId,
                'created_by' => $user->id,
                'subject' => mb_substr($subject, 0, 255),
                'category' => $data['category'] ?? null,
                'priority' => in_array($priority, ['low', 'normal', 'high', 'urgent'], true) ? $priority : 'normal',
                'status' => 'open',
                'last_reply_at' => now(),
            ]);

            SupportTicketMessage::create([
                'ticket_id' => $ticket->id,
                'author_type' => 'tenant',
                'author_id' => $user->id,
                'body' => (string) $data['body'],
            ]);

            return $ticket;
        });

        $this->audit->record($user, 'support_ticket.created', 'support_ticket', $ticket->id, 'success', null, [
            'tenant_id' => $tenantId,
            'subject' => $ticket->subject,
        ]);

        return $this->findTicket($ticket->id);
    }

    public function replyByTenant(User $user, string $tenantId, int $ticketId, string $body): SupportTicket
    {
        $ticket = SupportTicket::query()->where('tenant_id', $tenantId)->findOrFail($ticketId);

        if (trim($body) === '') {
            throw ValidationException::withMessages(['body' => ['Nội dung phản hồi là bắt buộc.']]);
        }

        SupportTicketMessage::create([
            'ticket_id' => $ticket->id,
            'author_type' => 'tenant',
            'author_id' => $user->id,
            'body' => $body,
        ]);

        $ticket->forceFill([
            'last_reply_at' => now(),
            'status' => $ticket->status === 'closed' || $ticket->status === 'resolved' ? 'open' : $ticket->status,
            'resolved_at' => $ticket->status === 'closed' || $ticket->status === 'resolved' ? null : $ticket->resolved_at,
        ])->save();

        $this->audit->record($user, 'support_ticket.replied', 'support_ticket', $ticket->id, 'success', null, ['tenant_id' => $tenantId]);

        return $this->findTicket($ticket->id);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listTenantTickets(string $tenantId): array
    {
        return SupportTicket::query()
            ->where('tenant_id', $tenantId)
            ->with(['messages' => fn ($query) => $query->where('is_internal', false)->orderBy('id')])
            ->orderByDesc('id')
            ->get()
            ->map(fn (SupportTicket $ticket) => $this->ticketRow($ticket, false))
            ->all();
    }

    public function tenantTicket(string $tenantId, int $ticketId): SupportTicket
    {
        return SupportTicket::query()
            ->where('tenant_id', $tenantId)
            ->with(['messages' => fn ($query) => $query->where('is_internal', false)->orderBy('id')])
            ->findOrFail($ticketId);
    }

    public function assign(SupportTicket $ticket, User $assignee, User $actor): SupportTicket
    {
        if (! app(PlatformPermissionService::class)->isPlatformUser($assignee)) {
            throw ValidationException::withMessages(['assigned_to' => ['Người được phân công phải là nhân sự nền tảng.']]);
        }

        $before = $ticket->assigned_to;
        $ticket->forceFill(['assigned_to' => $assignee->id])->save();

        $this->audit->record($actor, 'support_ticket.assigned', 'support_ticket', $ticket->id, 'success', null, [
            'before' => ['assigned_to' => $before],
            'after' => ['assigned_to' => $assignee->id],
        ]);

        return $this->findTicket($ticket->id);
    }

    public function replyByPlatform(SupportTicket $ticket, User $actor, string $body, bool $isInternal = false): SupportTicket
    {
        if (trim($body) === '') {
            throw ValidationException::withMessages(['body' => ['Nội dung phản hồi là bắt buộc.']]);
        }

        SupportTicketMessage::create([
            'ticket_id' => $ticket->id,
            'author_type' => 'platform',
            'author_id' => $actor->id,
            'body' => $body,
            'is_internal' => $isInternal,
        ]);

        $ticket->forceFill([
            'last_reply_at' => now(),
            'status' => $ticket->status === 'closed' ? 'open' : $ticket->status,
            'resolved_at' => $ticket->status === 'closed' ? null : $ticket->resolved_at,
        ])->save();

        $this->audit->record($actor, 'support_ticket.replied', 'support_ticket', $ticket->id, 'success', null, [
            'is_internal' => $isInternal,
            'tenant_id' => $ticket->tenant_id,
        ]);

        return $this->findTicket($ticket->id);
    }

    public function close(SupportTicket $ticket, User $actor): SupportTicket
    {
        $ticket->forceFill([
            'status' => 'closed',
            'resolved_at' => $ticket->resolved_at ?? now(),
        ])->save();

        $this->audit->record($actor, 'support_ticket.closed', 'support_ticket', $ticket->id, 'success', null, ['tenant_id' => $ticket->tenant_id]);

        return $this->findTicket($ticket->id);
    }

    public function reopen(SupportTicket $ticket, User $actor): SupportTicket
    {
        $ticket->forceFill([
            'status' => 'open',
            'resolved_at' => null,
        ])->save();

        $this->audit->record($actor, 'support_ticket.reopened', 'support_ticket', $ticket->id, 'success', null, ['tenant_id' => $ticket->tenant_id]);

        return $this->findTicket($ticket->id);
    }

    public function ticketRow(SupportTicket $ticket, bool $includeInternal): array
    {
        $messages = $ticket->messages->filter(fn (SupportTicketMessage $message) => $includeInternal || ! $message->is_internal);

        return [
            'id' => $ticket->id,
            'tenant_id' => $ticket->tenant_id,
            'created_by' => $ticket->created_by,
            'subject' => $ticket->subject,
            'category' => $ticket->category,
            'priority' => $ticket->priority,
            'status' => $ticket->status,
            'assigned_to' => $ticket->assigned_to,
            'last_reply_at' => $ticket->last_reply_at?->toIso8601String(),
            'resolved_at' => $ticket->resolved_at?->toIso8601String(),
            'created_at' => $ticket->created_at?->toIso8601String(),
            'messages' => $messages->map(fn (SupportTicketMessage $message) => [
                'id' => $message->id,
                'author_type' => $message->author_type,
                'author_id' => $message->author_id,
                'body' => $message->body,
                'is_internal' => (bool) $message->is_internal,
                'created_at' => $message->created_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listAnnouncements(): array
    {
        return Announcement::query()
            ->withCount('deliveries')
            ->orderByDesc('id')
            ->get()
            ->map(fn (Announcement $announcement) => $this->announcementRow($announcement))
            ->all();
    }

    public function createAnnouncement(array $data, User $actor): Announcement
    {
        $audienceType = $data['audience_type'] ?? 'all';

        if (! in_array($audienceType, ['all', 'tenants', 'plan'], true)) {
            throw ValidationException::withMessages(['audience_type' => ['Đối tượng không hợp lệ.']]);
        }

        if (in_array($audienceType, ['tenants', 'plan'], true) && empty($data['audience_ids'])) {
            throw ValidationException::withMessages(['audience_ids' => ['Cần chọn đối tượng nhận thông báo.']]);
        }

        $channel = $data['channel'] ?? 'in_app';

        if (! in_array($channel, ['in_app', 'email_simulated'], true)) {
            throw ValidationException::withMessages(['channel' => ['Kênh gửi không hợp lệ.']]);
        }

        $announcement = Announcement::create([
            'title' => $data['title'],
            'body' => $data['body'],
            'audience_type' => $audienceType,
            'audience_ids' => $audienceType === 'all' ? null : array_values((array) $data['audience_ids']),
            'channel' => $channel,
            'status' => ! empty($data['scheduled_at']) ? 'scheduled' : 'draft',
            'scheduled_at' => $data['scheduled_at'] ?? null,
            'created_by' => $actor->id,
        ]);

        $this->audit->record($actor, 'announcement.created', 'announcement', $announcement->id, 'success', null, [
            'audience_type' => $audienceType,
            'channel' => $channel,
            'status' => $announcement->status,
        ]);

        return $announcement;
    }

    /**
     * Publish idempotently: deliveries use the unique (announcement, tenant) key.
     *
     * @return array{announcement: Announcement, delivered: int, skipped: int}
     */
    public function publishAnnouncement(Announcement $announcement, ?User $actor): array
    {
        if ($announcement->status === 'revoked') {
            throw ValidationException::withMessages(['announcement' => ['Thông báo đã bị thu hồi.']]);
        }

        return DB::connection($this->centralConnection())->transaction(function () use ($announcement, $actor) {
            $tenants = $this->resolveAudience($announcement);
            $delivered = 0;
            $skipped = 0;

            foreach ($tenants as $tenant) {
                $delivery = AnnouncementDelivery::query()->firstOrCreate(
                    [
                        'announcement_id' => $announcement->id,
                        'tenant_id' => $tenant->id,
                    ],
                    [
                        'channel' => $announcement->channel,
                        'status' => 'pending',
                        'simulated' => true,
                    ],
                );

                if ($delivery->wasRecentlyCreated) {
                    $delivery->forceFill([
                        'status' => 'sent',
                        'sent_at' => now(),
                        'simulated' => true,
                        'error' => null,
                    ])->save();
                    $delivered++;
                } elseif ($delivery->status !== 'sent') {
                    $delivery->forceFill(['status' => 'sent', 'sent_at' => now(), 'error' => null])->save();
                    $delivered++;
                } else {
                    $skipped++;
                }
            }

            $announcement->forceFill([
                'status' => 'published',
                'published_at' => $announcement->published_at ?? now(),
            ])->save();

            $this->notifyMerchants($announcement);

            $this->audit->record($actor, 'announcement.published', 'announcement', $announcement->id, 'success', null, [
                'delivered' => $delivered,
                'skipped_duplicates' => $skipped,
                'channel' => $announcement->channel,
            ]);

            return [
                'announcement' => $announcement->fresh(),
                'delivered' => $delivered,
                'skipped' => $skipped,
            ];
        });
    }

    /**
     * Publish scheduled announcements whose time has arrived. Status flips to
     * published and deliveries are unique per tenant, so reruns never duplicate.
     *
     * @return array{checked: int, published: int, delivered: int, failed: int}
     */
    public function publishDueAnnouncements(?User $actor = null): array
    {
        $due = Announcement::query()
            ->where('status', 'scheduled')
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '<=', now())
            ->whereNull('revoked_at')
            ->orderBy('id')
            ->get();

        $published = 0;
        $delivered = 0;
        $failed = 0;

        foreach ($due as $announcement) {
            try {
                $result = $this->publishAnnouncement($announcement, $actor);
                $published++;
                $delivered += $result['delivered'];
            } catch (ValidationException) {
                $failed++;
            }
        }

        return [
            'checked' => $due->count(),
            'published' => $published,
            'delivered' => $delivered,
            'failed' => $failed,
        ];
    }

    private function notifyMerchants(Announcement $announcement): void
    {
        if (config('broadcasting.default') !== 'reverb') {
            return;
        }

        $announcementId = $announcement->getKey();

        $announcement->getConnection()->afterCommit(function () use ($announcementId) {
            try {
                $ids = AnnouncementDelivery::query()
                    ->where('announcement_id', $announcementId)
                    ->where('status', 'sent')
                    ->pluck('tenant_id')
                    ->all();

                MerchantRealtime::send('announcements', $ids);
            } catch (\Throwable $e) {
                Log::warning('Merchant announcement realtime notification failed.');
            }
        });
    }

    public function revokeAnnouncement(Announcement $announcement, User $actor): Announcement
    {
        $announcement->forceFill([
            'status' => 'revoked',
            'revoked_at' => now(),
        ])->save();

        $this->notifyMerchants($announcement);

        $this->audit->record($actor, 'announcement.revoked', 'announcement', $announcement->id, 'success', null, [
            'deliveries_kept' => $announcement->deliveries()->count(),
        ]);

        return $announcement->fresh();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function tenantAnnouncements(string $tenantId): array
    {
        return AnnouncementDelivery::query()
            ->with('announcement')
            ->where('tenant_id', $tenantId)
            ->where('status', 'sent')
            ->whereHas('announcement', fn ($query) => $query->where('status', 'published'))
            ->orderByDesc('id')
            ->get()
            ->filter(fn (AnnouncementDelivery $delivery) => $delivery->announcement !== null)
            ->map(fn (AnnouncementDelivery $delivery) => [
                'id' => $delivery->announcement->id,
                'title' => $delivery->announcement->title,
                'body' => $delivery->announcement->body,
                'channel' => $delivery->channel,
                'simulated' => (bool) $delivery->simulated,
                'published_at' => $delivery->announcement->published_at?->toIso8601String(),
                'delivered_at' => $delivery->sent_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    public function announcementRow(Announcement $announcement): array
    {
        return [
            'id' => $announcement->id,
            'title' => $announcement->title,
            'body' => $announcement->body,
            'audience_type' => $announcement->audience_type,
            'audience_ids' => $announcement->audience_ids,
            'channel' => $announcement->channel,
            'status' => $announcement->status,
            'scheduled_at' => $announcement->scheduled_at?->toIso8601String(),
            'published_at' => $announcement->published_at?->toIso8601String(),
            'revoked_at' => $announcement->revoked_at?->toIso8601String(),
            'deliveries_count' => $announcement->deliveries_count ?? $announcement->deliveries()->count(),
            'created_at' => $announcement->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<int, Tenant>
     */
    private function resolveAudience(Announcement $announcement): array
    {
        if ($announcement->audience_type === 'all') {
            return Tenant::query()->assigned()->orderBy('id')->get()->all();
        }

        $ids = array_values(array_filter((array) $announcement->audience_ids));

        if ($announcement->audience_type === 'tenants') {
            return Tenant::query()->assigned()->whereIn('id', $ids)->orderBy('id')->get()->all();
        }

        return Tenant::query()
            ->assigned()
            ->whereHas('subscriptions', fn ($query) => $query
                ->whereIn('status', ['active', 'trialing'])
                ->whereIn('plan_id', $ids))
            ->orderBy('id')
            ->get()
            ->all();
    }

    private function centralConnection(): string
    {
        return (string) config('tenancy.database.central_connection', config('database.default'));
    }
}
