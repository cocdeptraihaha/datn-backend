<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StaffInvitationAcceptRequest;
use App\Http\Responses\ApiResponse;
use App\Models\StaffInvitation;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use App\Services\Auth\AccessTokenService;
use App\Services\Platform\QuotaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class StaffInvitationAcceptanceController extends Controller
{
    public function __invoke(StaffInvitationAcceptRequest $request, AccessTokenService $tokens): JsonResponse
    {
        $validated = $request->validated();
        $central = (string) config('tenancy.database.central_connection', config('database.default'));
        $email = mb_strtolower(trim($validated['email']));
        $tokenHash = hash('sha256', $validated['token']);

        [$user, $tenantId] = DB::connection($central)->transaction(function () use (
            $central,
            $email,
            $tokenHash,
            $validated,
        ) {
            $candidate = StaffInvitation::on($central)
                ->where('token_hash', $tokenHash)
                ->first();
            if (! $candidate || mb_strtolower(trim($candidate->email)) !== $email) {
                throw ValidationException::withMessages([
                    'token' => ['Lời mời không hợp lệ hoặc không khớp email.'],
                ]);
            }

            // Same central tenant lock order as invite/resend. Re-read the
            // hash under the lock so a rotation never accepts a stale token.
            $tenant = Tenant::on($central)->whereKey($candidate->tenant_id)->lockForUpdate()->firstOrFail();
            $invitation = StaffInvitation::on($central)
                ->where('tenant_id', $tenant->id)
                ->whereKey($candidate->getKey())
                ->where('token_hash', $tokenHash)
                ->lockForUpdate()
                ->first();

            if (! $invitation || mb_strtolower(trim($invitation->email)) !== $email) {
                throw ValidationException::withMessages([
                    'token' => ['Lời mời không hợp lệ hoặc không khớp email.'],
                ]);
            }

            if ($invitation->revoked_at !== null) {
                throw ValidationException::withMessages([
                    'token' => ['Lời mời đã bị thu hồi.'],
                ]);
            }

            if ($invitation->accepted_at !== null) {
                throw ValidationException::withMessages([
                    'token' => ['Lời mời đã được sử dụng.'],
                ]);
            }

            if (! $invitation->isOutstanding()) {
                throw ValidationException::withMessages([
                    'token' => ['Lời mời đã hết hạn.'],
                ]);
            }

            // A valid outstanding invitation already reserved the seat.
            // Converting it into a membership is net-neutral after downgrade.
            app(QuotaService::class)->assertWithin($tenant, 'staff', 0);

            $user = User::on($central)->whereRaw('LOWER(email) = ?', [$email])->first();

            if ($user) {
                if (! Hash::check($validated['password'], $user->password)) {
                    throw ValidationException::withMessages([
                        'password' => ['Mật khẩu không đúng cho tài khoản hiện có.'],
                    ]);
                }
            } else {
                if (($validated['password_confirmation'] ?? null) !== $validated['password']) {
                    throw ValidationException::withMessages([
                        'password_confirmation' => ['Xác nhận mật khẩu không khớp.'],
                    ]);
                }

                $user = User::on($central)->create([
                    'name' => $invitation->name,
                    'email' => $invitation->email,
                    'password' => Hash::make($validated['password']),
                ]);

                $user->forceFill(['email_verified_at' => now()])->save();
            }

            $alreadyMember = UserTenant::on($central)
                ->where('user_id', $user->id)
                ->where('tenant_id', $invitation->tenant_id)
                ->exists();

            if ($alreadyMember) {
                throw ValidationException::withMessages([
                    'email' => ['Tài khoản đã là thành viên của cửa hàng này.'],
                ]);
            }

            UserTenant::on($central)->create([
                'user_id' => $user->id,
                'tenant_id' => $invitation->tenant_id,
                'role' => 'staff',
                'permissions' => $invitation->permissions,
            ]);

            $invitation->forceFill([
                'accepted_at' => now(),
                'accepted_user_id' => $user->id,
            ])->save();

            return [$user, (string) $invitation->tenant_id];
        });

        $tenant = Tenant::query()->find($tenantId);
        $issued = $tokens->issue($user, 'auth_token');

        return ApiResponse::entity([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ],
            'tenant' => $tenantId,
            'store_name' => $tenant->store_name ?? $tenantId,
            'domain' => $tenant?->preferredDomain(),
            'role' => 'staff',
        ], 'Tham gia cửa hàng thành công.', [
            'token' => $issued['token'],
            'expires_at' => $issued['expires_at']->toIso8601String(),
        ]);
    }
}
