<?php

namespace App\Http\Controllers\Api\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\UpdateCustomerAddressesRequest;
use App\Http\Requests\Tenant\UpdateCustomerProfileRequest;
use App\Http\Resources\CustomerResource;
use App\Http\Resources\OrderResource;
use App\Http\Responses\ApiResponse;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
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

        $customer = $this->authenticatedCustomer($request);

        $orders = $customer->orders()
            ->with(['items' => fn ($query) => $query->orderBy('id')->with(OrderItem::imageRelations())])
            ->when(isset($validated['status']), fn ($query) => $query->where('status', $validated['status']))
            ->when(isset($validated['fulfillment_status']), fn ($query) => $query->where('fulfillment_status', $validated['fulfillment_status']))
            ->when(isset($validated['financial_status']), fn ($query) => $query->where('financial_status', $validated['financial_status']))
            ->orderBy('created_at', $direction)
            ->orderBy('id', $direction)
            ->paginate(15)
            ->appends($validated);

        return ApiResponse::paginated(
            $orders->through(fn (Order $order) => OrderResource::make($order)->withItemImages()->resolve()),
        );
    }

    public function showOrder(Request $request, $orderNumber): JsonResponse
    {
        $customer = $this->authenticatedCustomer($request);

        $order = $customer->orders()
            ->with(['items' => fn ($query) => $query->orderBy('id')->with(OrderItem::imageRelations())])
            ->where('order_number', $orderNumber)
            ->firstOrFail();

        return ApiResponse::item(OrderResource::make($order)->withItemImages());
    }

    private function authenticatedCustomer(Request $request): Customer
    {
        // customer.auth replaces the default central-user resolver with the
        // tenant Customer resolved from the verified CustomerAccount token.
        $customer = ($request->getUserResolver())();
        abort_unless($customer instanceof Customer, 403, 'Tài khoản không phải khách hàng.');

        return $customer;
    }

    public function updateProfile(UpdateCustomerProfileRequest $request): JsonResponse
    {
        $customer = $request->user();

        $validated = $request->validated();

        $customer->update($validated);

        if (isset($validated['name'])) {
            $request->attributes->get('customer_account')?->update(['name' => $validated['name']]);
        }

        return ApiResponse::item(CustomerResource::make($customer));
    }

    public function addresses(Request $request): JsonResponse
    {
        /** @var Customer $customer */
        $customer = $request->user();

        return ApiResponse::entity($customer->default_address ?? [], null, ['addresses' => $this->addressBook($customer)]);
    }

    public function updateAddresses(UpdateCustomerAddressesRequest $request): JsonResponse
    {
        /** @var Customer $customer */
        $customer = $request->user();

        if ($request->exists('addresses')) {
            $addresses = array_map(fn (array $address): array => [
                'id' => $address['id'],
                'name' => $address['name'],
                'phone' => $address['phone'],
                'street' => $address['street'],
                'city' => $address['city'],
                'ward' => $address['ward'],
                'province_code' => $address['province_code'] ?? null,
                'ward_code' => $address['ward_code'] ?? null,
                'is_default' => filter_var($address['is_default'], FILTER_VALIDATE_BOOLEAN),
            ], array_values($request->validated('addresses') ?? []));

            $default = collect($addresses)->firstWhere('is_default', true);
            $customer->update([
                'address_book' => $addresses,
                'default_address' => $default === null ? [] : [
                    'street' => $default['street'], 'city' => $default['city'], 'ward' => $default['ward'],
                    'province_code' => $default['province_code'], 'ward_code' => $default['ward_code'],
                ],
            ]);

            return ApiResponse::entity($customer->default_address ?? [], null, ['addresses' => $customer->address_book ?? []]);
        }

        $legacyAddress = $request->validated('address');
        $addressBook = is_array($customer->address_book) ? $customer->address_book : [];
        $defaultIndex = null;

        foreach ($addressBook as $index => $entry) {
            if (is_array($entry) && filter_var($entry['is_default'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $defaultIndex = $index;

                break;
            }
        }

        if ($defaultIndex === null) {
            $customer->update(['default_address' => $legacyAddress, 'address_book' => null]);
        } else {
            $entry = $addressBook[$defaultIndex];
            $addressBook[$defaultIndex] = array_merge($entry, [
                'street' => $legacyAddress['street'],
                'city' => $legacyAddress['city'],
                'ward' => $legacyAddress['ward'],
                'province_code' => $legacyAddress['province_code'] ?? null,
                'ward_code' => $legacyAddress['ward_code'] ?? null,
            ]);
            $customer->update([
                'default_address' => $legacyAddress,
                'address_book' => array_values($addressBook),
            ]);
        }

        return ApiResponse::entity($customer->default_address ?? [], null, ['addresses' => $this->addressBook($customer)]);
    }

    private function addressBook(Customer $customer): array
    {
        if (is_array($customer->address_book) && $customer->address_book !== []) {
            return $customer->address_book;
        }

        $default = $customer->default_address;

        if (! is_array($default) || $default === []) {
            return [];
        }

        return [[
            'id' => $this->legacyAddressId($customer, $default),
            'name' => (string) $customer->name,
            'phone' => (string) ($customer->phone ?? ''),
            'street' => (string) ($default['street'] ?? $default['address'] ?? ''),
            'city' => (string) ($default['city'] ?? ''),
            'ward' => (string) ($default['ward'] ?? ''),
            'province_code' => isset($default['province_code']) ? (int) $default['province_code'] : null,
            'ward_code' => isset($default['ward_code']) ? (int) $default['ward_code'] : null,
            'is_default' => true,
        ]];
    }

    private function legacyAddressId(Customer $customer, array $address): string
    {
        $hash = hash('sha256', implode('|', [(string) tenant('id'), (string) $customer->id, json_encode($address)]));

        return sprintf(
            '%s-%s-5%s-%s-%s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            substr($hash, 13, 3),
            dechex((hexdec($hash[16]) & 0x3) | 0x8).substr($hash, 17, 3),
            substr($hash, 20, 12),
        );
    }
}
