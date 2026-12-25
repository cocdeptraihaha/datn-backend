<?php

namespace App\Http\Controllers\Api\Merchant;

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

        $cutoff = $this->cutoff();
        $userId = (int) $request->user()->getAuthIdentifier();
        $query = $this->inboxQuery($userId);

        $unreadCount = (clone $query)
            ->where('orders.id', '>', $cutoff)
            ->whereNull('reads.read_at')
            ->count();

        $notifications = $query->orderByDesc('orders.id')
            ->paginate((int) ($validated['per_page'] ?? 15))
            ->through(fn (Order $order) => $this->notification($order, $cutoff));

        return ApiResponse::paginated($notifications, ['unread_count' => $unreadCount]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $cutoff = $this->cutoff();
        $userId = (int) $request->user()->getAuthIdentifier();
        $order = $this->inboxQuery($userId)->findOrFail($id);

        return ApiResponse::item($this->notification($order, $cutoff));
    }

    public function read(Request $request, int $id): Response
    {
        $order = Order::query()->findOrFail($id, ['id']);

        if ((int) $order->id <= $this->cutoff()) {
            return response()->noContent();
        }

        DB::table('order_notification_reads')->insertOrIgnore([
            'order_id' => $order->id,
            'user_id' => (int) $request->user()->getAuthIdentifier(),
            'read_at' => now(),
        ]);

        return response()->noContent();
    }

    private function cutoff(): int
    {
        return (int) (DB::table('order_notification_settings')->value('cutoff_order_id') ?? 0);
    }

    /**
     * @return Builder<Order>
     */
    private function inboxQuery(int $userId): Builder
    {
        return Order::query()
            ->leftJoin('order_notification_reads as reads', fn (JoinClause $join) => $join
                ->on('reads.order_id', '=', 'orders.id')->where('reads.user_id', $userId))
            ->select('orders.id', 'orders.order_number', 'orders.customer_name', 'orders.grand_total', 'orders.created_at', 'reads.read_at');
    }

    private function notification(Order $order, int $cutoff): array
    {
        $readAt = $order->getAttribute('read_at');

        return [
            'id' => (int) $order->id,
            'order_number' => $order->order_number,
            'customer_name' => $order->customer_name,
            'created_at' => $order->created_at?->toIso8601String(),
            'grand_total' => (string) $order->grand_total,
            'read_at' => $readAt,
            'is_unread' => $readAt === null && (int) $order->id > $cutoff,
        ];
    }
}
