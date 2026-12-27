<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Media;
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
                'logo_media_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            ]);

            if (array_key_exists('logo_media_id', $validated)) {
                // Media IDs are local to a shop; never resolve using the active header
                // or accept a client-provided URL in this multi-store owner screen.
                $mediaId = $validated['logo_media_id'];
                $media = $mediaId === null ? null : $this->findLogo($tenant, (int) $mediaId);
                if ($mediaId !== null && $media === null) {
                    throw ValidationException::withMessages(['logo_media_id' => 'Chọn ảnh PNG, JPEG hoặc WebP từ thư viện của cửa hàng.']);
                }
                $tenant->logo_media_id = $media?->id;
                $tenant->logo_url = $media?->url;
            }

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

    private function findLogo(Tenant $shop, int $id): ?Media
    {
        // This route is central: end the tenant context even if its DB cannot be read.
        try {
            tenancy()->initialize($shop);
            $media = Media::query()
                ->whereIn('disk', ['public', 'r2'])
                ->whereIn('mime_type', ['image/png', 'image/jpeg', 'image/webp'])
                ->find($id);

            if ($media === null || ! preg_match('~^(?:https?://[^/]+/|/(?!/))~i', (string) $media->url)) {
                return null;
            }

            return $media;
        } finally {
            tenancy()->end();
        }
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
            'domain' => $tenant->preferredDomain(),
            'logo_media_id' => $tenant->logo_media_id,
            'logo_url' => $tenant->logo_url,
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
