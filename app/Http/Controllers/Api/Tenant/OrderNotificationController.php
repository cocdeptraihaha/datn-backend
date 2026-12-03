<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class OrderNotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        $query = $this->inboxQuery((int) $request->user()->getAuthIdentifier());
        $unreadCount = (clone $query)->whereNull('reads.read_at')->count();
        $notifications = $query->orderByDesc('orders.id')
            ->paginate((int) ($validated['per_page'] ?? 15))
            ->through(fn (Order $order) => $this->notification($order));

        return ApiResponse::paginated($notifications, ['unread_count' => $unreadCount]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $order = $this->inboxQuery((int) $request->user()->getAuthIdentifier())->findOrFail($id);

        return ApiResponse::item($this->notification($order));
    }

    public function read(Request $request, int $id): Response
    {
        $order = Order::query()->findOrFail($id, ['id']);

        DB::table('order_notification_reads')->insertOrIgnore([
            'order_id' => $order->id,
            'user_id' => (int) $request->user()->getAuthIdentifier(),
            'read_at' => now(),
        ]);

        return response()->noContent();
    }

    private function inboxQuery(int $userId): Builder
    {
        return Order::query()
            ->leftJoin('order_notification_reads as reads', fn (JoinClause $join) => $join
                ->on('reads.order_id', '=', 'orders.id')->where('reads.user_id', $userId))
            ->select('orders.id', 'orders.order_number', 'orders.customer_name', 'orders.grand_total', 'orders.created_at', 'reads.read_at');
    }

    private function notification(Order $order): array
    {
        return [
            'id' => (int) $order->id,
            'order_number' => $order->order_number,
            'customer_name' => $order->customer_name,
            'created_at' => $order->created_at?->toIso8601String(),
            'grand_total' => (string) $order->grand_total,
            'read_at' => $order->read_at,
        ];
    }
}
