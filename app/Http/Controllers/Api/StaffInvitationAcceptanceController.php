<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StaffInvitationAcceptRequest;
use App\Http\Responses\ApiResponse;
use App\Models\StaffInvitation;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class StaffInvitationAcceptanceController extends Controller
{
    /**
     * Chỉ POST mới tạo membership: email scanner mở link GET không thể kích
     * hoạt lời mời. Token dùng một lần, hạn 72 giờ, khoá theo tenant của lời mời.
     */
    public function __invoke(StaffInvitationAcceptRequest $request): JsonResponse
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
            $invitation = StaffInvitation::on($central)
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

            if ($invitation->expires_at === null || $invitation->expires_at->isPast()) {
                throw ValidationException::withMessages([
                    'token' => ['Lời mời đã hết hạn.'],
                ]);
            }

            $user = User::on($central)->whereRaw('LOWER(email) = ?', [$email])->first();

            if ($user) {
                // Tài khoản merchant đã có: xác thực bằng mật khẩu hiện tại,
                // giữ nguyên thông tin đăng nhập.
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

                // Chấp nhận lời mời qua đúng email đã xác minh chính là chủ tài khoản.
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
                // Giữ nguyên phạm vi tường minh của lời mời, kể cả mảng rỗng.
                'permissions' => $invitation->permissions,
            ]);

            $invitation->forceFill([
                'accepted_at' => now(),
                'accepted_user_id' => $user->id,
            ])->save();

            return [$user, (string) $invitation->tenant_id];
        });

        $tenant = Tenant::query()->find($tenantId);
        $token = $user->createToken('auth_token')->plainTextToken;

        return ApiResponse::entity([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ],
            'tenant' => $tenantId,
            'store_name' => $tenant?->store_name ?? $tenantId,
            'domain' => $tenant?->domains()->orderBy('id')->value('domain'),
            'role' => 'staff',
        ], 'Tham gia cửa hàng thành công.', ['token' => $token]);
    }
}
