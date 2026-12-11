<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\UserTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class MerchantStoreController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $memberships = UserTenant::query()
            ->where('user_id', $request->user()->getKey())
            ->where('role', 'owner')
            ->with(['tenant' => fn ($query) => $query->assigned()->with('domains')])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $stores = $memberships
            ->filter(fn (UserTenant $membership) => $membership->tenant !== null)
            ->map(fn (UserTenant $membership) => $this->storePayload($membership->tenant))
            ->values()
            ->all();

        return ApiResponse::item($stores);
    }

    public function update(Request $request, string $storeId): JsonResponse
    {
        $tenant = (new Tenant)->getConnection()->transaction(function () use ($request, $storeId) {
            $tenant = $this->lockOwnedTenant($request, $storeId);
            $validated = $request->validate([
                'name' => ['required', 'string', 'max:180'],
            ]);

            $tenant->store_name = trim($validated['name']);
            $tenant->save();

            return $tenant;
        });

        return ApiResponse::item($this->storePayload($tenant->load('domains')));
    }

    public function destroy(Request $request, string $storeId): Response
    {
        (new Tenant)->getConnection()->transaction(function () use ($request, $storeId) {
            $tenant = $this->lockOwnedTenant($request, $storeId);
            $validated = $request->validate([
                'confirmation_name' => ['required', 'string', 'max:180'],
            ]);

            if ($validated['confirmation_name'] !== $this->displayName($tenant)) {
                throw ValidationException::withMessages([
                    'confirmation_name' => 'Tên xác nhận không khớp với tên cửa hàng hiện tại.',
                ]);
            }

            $this->guardPostgresDelete($tenant);

            Subscription::query()
                ->where('tenant_id', $tenant->getKey())
                ->whereNotNull('user_id')
                ->update(['tenant_id' => null]);

            if (! $tenant->delete()) {
                throw new \RuntimeException('Không thể xóa cửa hàng.');
            }
        });

        return response()->noContent();
    }

    private function lockOwnedTenant(Request $request, string $storeId): Tenant
    {
        $ownerId = $request->user()->getKey();
        $tenant = Tenant::query()
            ->assigned()
            ->whereKey($storeId)
            ->whereHas('userTenants', fn ($query) => $query->where('user_id', $ownerId)->where('role', 'owner'))
            ->lockForUpdate()
            ->firstOrFail();

        $tenant->userTenants()
            ->where('user_id', $ownerId)
            ->where('role', 'owner')
            ->lockForUpdate()
            ->firstOrFail();

        return $tenant;
    }

    private function storePayload(Tenant $tenant): array
    {
        return [
            'id' => $tenant->getKey(),
            'name' => $this->displayName($tenant),
            'domain' => $tenant->domains->sortBy('id')->first()?->domain,
        ];
    }

    private function displayName(Tenant $tenant): string
    {
        return $tenant->store_name ?: (string) $tenant->getKey();
    }

    private function guardPostgresDelete(Tenant $tenant): void
    {
        $central = (new Tenant)->getConnection();

        if ($central->getDriverName() !== 'pgsql') {
            return;
        }

        if ($tenant->database()->getTemplateConnectionName() !== $central->getName()) {
            throw ValidationException::withMessages([
                'store' => 'Chưa thể xóa cửa hàng vì cấu hình cơ sở dữ liệu không hỗ trợ xóa trong cùng giao dịch.',
            ]);
        }
    }
}
