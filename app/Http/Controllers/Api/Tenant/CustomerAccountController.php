<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\UpdateCustomerAddressesRequest;
use App\Http\Requests\Tenant\UpdateCustomerProfileRequest;
use App\Http\Resources\CustomerResource;
use App\Http\Resources\OrderResource;
use App\Http\Responses\ApiResponse;
use App\Models\Customer;
use App\Models\Order;
use App\Services\Orders\OrderLifecycleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CustomerAccountController extends Controller
{
    public function orders(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'string', Rule::in(array_keys(OrderLifecycleService::STATUS_TRANSITIONS))],
            'fulfillment_status' => ['nullable', 'string', Rule::in(array_keys(OrderLifecycleService::FULFILLMENT_TRANSITIONS))],
            'financial_status' => ['nullable', 'string', Rule::in(array_keys(OrderLifecycleService::FINANCIAL_TRANSITIONS))],
            'sort' => ['nullable', 'string', Rule::in(['newest', 'oldest'])],
        ]);

        $direction = ($validated['sort'] ?? 'newest') === 'oldest' ? 'asc' : 'desc';

        $orders = $request->user()->orders()
            ->with(['items'])
            ->when(isset($validated['status']), fn ($query) => $query->where('status', $validated['status']))
            ->when(isset($validated['fulfillment_status']), fn ($query) => $query->where('fulfillment_status', $validated['fulfillment_status']))
            ->when(isset($validated['financial_status']), fn ($query) => $query->where('financial_status', $validated['financial_status']))
            ->orderBy('created_at', $direction)
            ->orderBy('id', $direction)
            ->paginate(15)
            ->appends($validated);

        return ApiResponse::paginated(
            $orders->through(fn (Order $order) => OrderResource::make($order)->resolve()),
        );
    }

    public function showOrder(Request $request, $orderNumber): JsonResponse
    {
        $order = $request->user()->orders()
            ->with(['items'])
            ->where('order_number', $orderNumber)
            ->firstOrFail();

        return ApiResponse::item(OrderResource::make($order));
    }

    public function updateProfile(UpdateCustomerProfileRequest $request): JsonResponse
    {
        $customer = $request->user();

        $validated = $request->validated();

        $customer->update($validated);

        // Keep the central identity name in sync; email changes stay out of the storefront.
        if (isset($validated['name'])) {
            $request->attributes->get('customer_account')?->update(['name' => $validated['name']]);
        }

        return ApiResponse::item(CustomerResource::make($customer));
    }

    public function addresses(Request $request): JsonResponse
    {
        // Endpoint này trả nguyên object địa chỉ (không phải list) — dạng C.
        return ApiResponse::item($request->user()->default_address ?? []);
    }

    public function updateAddresses(UpdateCustomerAddressesRequest $request): JsonResponse
    {
        /** @var Customer $customer */
        $customer = $request->user();

        $customer->update([
            'default_address' => $request->validated('address'),
        ]);

        return ApiResponse::item($customer->default_address);
    }
}
