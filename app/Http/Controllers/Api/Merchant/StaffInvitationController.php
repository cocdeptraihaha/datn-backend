<?php

namespace App\Http\Controllers\Api\Merchant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\StoreStaffInvitationRequest;
use App\Http\Resources\StaffInvitationResource;
use App\Http\Responses\ApiResponse;
use App\Mail\StaffInvitationMail;
use App\Models\StaffInvitation;
use App\Models\Tenant;
use App\Services\Platform\QuotaService;
use App\Support\StaffPermissionCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Throwable;

class StaffInvitationController extends Controller
{
    public function index(): JsonResponse
    {
        $invitations = StaffInvitation::query()
            ->where('tenant_id', tenant('id'))
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->orderByDesc('id')
            ->get();

        return ApiResponse::collection(StaffInvitationResource::collection($invitations)->resolve());
    }

    public function store(StoreStaffInvitationRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $central = $this->centralConnection();
        $tenantId = (string) tenant('id');
        $email = mb_strtolower(trim($validated['email']));
        $permissions = StaffPermissionCatalog::permissionsForGroups($validated['groups']);
        $token = $this->newToken();
        $actorId = $request->user()->id;

        $invitation = DB::connection($central)->transaction(function () use (
            $central,
            $tenantId,
            $email,
            $permissions,
            $token,
            $actorId,
            $validated,
        ) {
            // Lock the tenant before any invitation row; acceptance/resend
            // use the same lock order to reserve seats atomically.
            $tenant = Tenant::on($central)->whereKey($tenantId)->lockForUpdate()->firstOrFail();

            if ($this->isMember($central, $tenantId, $email)) {
                throw ValidationException::withMessages([
                    'email' => ['Email này đã là thành viên của cửa hàng.'],
                ]);
            }

            $attributes = [
                'name' => $validated['name'],
                'email' => $email,
                'permissions' => $permissions,
                'token_hash' => hash('sha256', $token),
                'expires_at' => now()->addHours(72),
                'invited_by' => $actorId,
                'last_sent_at' => null,
            ];

            $invitation = StaffInvitation::on($central)
                ->where('tenant_id', $tenantId)
                ->whereRaw('LOWER(email) = ?', [$email])
                ->whereNull('accepted_at')
                ->whereNull('revoked_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            app(QuotaService::class)->assertWithin($tenant, 'staff', $invitation?->isOutstanding() ? 0 : 1);

            if ($invitation) {
                $invitation->fill($attributes)->save();

                return $invitation->refresh();
            }

            return StaffInvitation::on($central)->create($attributes + ['tenant_id' => $tenantId]);
        });

        $deliveryFailed = $this->sendInvitation($invitation, $token);

        return ApiResponse::entity(
            StaffInvitationResource::make($invitation->refresh()),
            $deliveryFailed
                ? 'Đã lưu lời mời nhưng chưa gửi được email. Hãy thử gửi lại.'
                : 'Đã gửi lời mời.',
            [],
            $deliveryFailed ? 502 : 201,
        );
    }

    public function resend(StaffInvitation $invitation): JsonResponse
    {
        $this->ensureTenant($invitation);
        $central = $this->centralConnection();
        $token = $this->newToken();

        $invitation = DB::connection($central)->transaction(function () use ($central, $invitation, $token) {
            $tenant = Tenant::on($central)->whereKey($invitation->tenant_id)->lockForUpdate()->firstOrFail();
            $locked = StaffInvitation::on($central)
                ->where('tenant_id', $tenant->id)
                ->whereKey($invitation->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->accepted_at !== null || $locked->revoked_at !== null) {
                throw ValidationException::withMessages([
                    'invitation' => ['Lời mời không còn hiệu lực để gửi lại.'],
                ]);
            }

            if ($this->isMember($central, (string) $tenant->id, mb_strtolower(trim($locked->email)))) {
                throw ValidationException::withMessages([
                    'email' => ['Email này đã là thành viên của cửa hàng.'],
                ]);
            }

            // An expired invitation released its seat. Resending it reserves
            // a fresh seat subject to the current subscription and quota.
            app(QuotaService::class)->assertWithin($tenant, 'staff', $locked->isOutstanding() ? 0 : 1);

            $locked->forceFill([
                'token_hash' => hash('sha256', $token),
                'expires_at' => now()->addHours(72),
                'last_sent_at' => null,
            ])->save();

            return $locked->refresh();
        });

        $deliveryFailed = $this->sendInvitation($invitation, $token);

        return ApiResponse::entity(
            StaffInvitationResource::make($invitation->refresh()),
            $deliveryFailed
                ? 'Đã xoay liên kết nhưng chưa gửi được email. Hãy thử lại.'
                : 'Đã gửi lại lời mời.',
            [],
            $deliveryFailed ? 502 : 200,
        );
    }

    public function revoke(StaffInvitation $invitation): JsonResponse
    {
        $this->ensureTenant($invitation);
        $central = $this->centralConnection();

        DB::connection($central)->transaction(function () use ($central, $invitation) {
            $locked = StaffInvitation::on($central)
                ->whereKey($invitation->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->accepted_at !== null) {
                throw ValidationException::withMessages([
                    'invitation' => ['Lời mời đã được chấp nhận, không thể thu hồi.'],
                ]);
            }

            if ($locked->revoked_at === null) {
                $locked->forceFill(['revoked_at' => now()])->save();
            }
        });

        return response()->json(['message' => 'Đã thu hồi lời mời.']);
    }

    private function ensureTenant(StaffInvitation $invitation): void
    {
        abort_unless((string) $invitation->tenant_id === (string) tenant('id'), 404);
    }

    private function centralConnection(): string
    {
        return (string) config('tenancy.database.central_connection', config('database.default'));
    }

    private function newToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    private function isMember(string $connection, string $tenantId, string $email): bool
    {
        return DB::connection($connection)->table('user_tenants')
            ->join('users', 'users.id', '=', 'user_tenants.user_id')
            ->where('user_tenants.tenant_id', $tenantId)
            ->whereRaw('LOWER(users.email) = ?', [$email])
            ->exists();
    }

    private function sendInvitation(StaffInvitation $invitation, string $token): bool
    {
        $tenant = Tenant::query()->find($invitation->tenant_id);
        $storeName = $tenant->store_name ?? (string) $invitation->tenant_id;

        try {
            Mail::to($invitation->email)->queue(new StaffInvitationMail(
                $token,
                $invitation->email,
                $storeName,
                StaffPermissionCatalog::labelsForPermissions($invitation->permissions),
            ));

            $invitation->forceFill(['last_sent_at' => now()])->save();

            return false;
        } catch (Throwable $e) {
            report($e);

            return true;
        }
    }
}
