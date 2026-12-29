<?php

namespace App\Services\Ai;

use App\Models\InventoryLevel;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Services\Reporting\MerchantReportService;
use Carbon\CarbonImmutable;

/**
 * Read-only, allow-listed merchant reports. These operations never take URLs,
 * table/field names or query expressions from either the model or the user.
 * Each operation is covered by existing owner switches and member permissions.
 */
class AiMerchantReadService
{
    public const TOPICS = [
        'top_products', 'inventory_movements', 'reconciliations',
        'cod_pending', 'receipts', 'open_orders', 'overview',
    ];

    private const REQUIREMENTS = [
        'top_products' => ['products', 'orders'],
        'inventory_movements' => ['inventory'],
        'reconciliations' => ['orders'],
        'cod_pending' => ['orders'],
        'receipts' => ['revenue'],
        'open_orders' => ['orders'],
    ];

    public function __construct(
        private readonly MerchantReportService $reports,
        private readonly AiGuard $guard,
    ) {}

    /** @param array<int, string> $capabilities */
    public function allows(string $topic, array $capabilities): bool
    {
        if ($topic === 'overview') {
            return array_intersect(['orders', 'inventory', 'revenue'], $capabilities) !== [];
        }

        return isset(self::REQUIREMENTS[$topic])
            && array_diff(self::REQUIREMENTS[$topic], $capabilities) === [];
    }

    /**
     * The first-open overview intentionally only queries authorized sources.
     * Do not fetch dashboard() (which also reads others' report sources).
     *
     * @param  array<int, string>  $capabilities
     * @return array{generated_at:string,period_label:string,items:array<int,array{key:string,label:string,value:string,detail:string}>}
     */
    public function overview(array $capabilities): array
    {
        $now = CarbonImmutable::now('UTC');
        $today = $now->setTimezone('Asia/Ho_Chi_Minh')->format('Y-m-d');
        $range = $this->reports->resolveRange($today, $today);
        $periodLabel = $range['label'];
        $items = [];

        if (in_array('orders', $capabilities, true)) {
            $items[] = $this->item('open_orders', 'Đơn chờ xử lý', $this->reports->openOrdersCount(), 'Hiện tại · đơn mới chưa xác nhận');
            $items[] = $this->item('reconciliations', 'Đối soát đang mở', $this->reports->openReconciliationsCount(), 'Hiện tại · ngoại lệ thanh toán');
            $items[] = $this->item('cod_pending', 'COD chờ chuyển tiền', $this->reports->codPendingRemittanceCount(), 'Hiện tại · đã thu, chưa ghi nhận chuyển về shop');
            $items[] = $this->item('orders', 'Số đơn hôm nay', $this->reports->ordersCountBetween($range['start'], $range['end']), 'Theo ngày tạo · gồm đơn hủy');
        }
        if (in_array('inventory', $capabilities, true)) {
            $threshold = InventoryLevel::LOW_STOCK_THRESHOLD;
            $items[] = $this->item('low_stock', 'Tồn kho thấp', $this->reports->lowStockCount(), 'Hiện tại · số cặp biến thể–địa điểm có tồn khả dụng ≤ '.$threshold);
        }
        if (in_array('revenue', $capabilities, true)) {
            $items[] = $this->item('revenue', 'Giá trị đơn đặt hôm nay', $this->money($this->reports->revenueBetween($range['start'], $range['end'])), 'Đơn chưa hủy theo ngày tạo · không phải tiền đã thu');
            $receipts = $this->reports->receiptsBetween($range['start'], $range['end']);
            $items[] = $this->item('receipts', 'Tiền thực thu hôm nay', $this->money($receipts['real']), 'COD đã chuyển + chuyển khoản xác nhận · trước hoàn tiền, không gồm sandbox');
        }

        return ['generated_at' => $now->toIso8601String(), 'period_label' => $periodLabel.' (giờ Việt Nam)', 'items' => $items];
    }

    /** @param array<int, string> $capabilities */
    public function answer(string $topic, string $message, array $capabilities): string
    {
        abort_unless($this->allows($topic, $capabilities), 403, 'Chức năng này chưa được bật hoặc bạn không có quyền sử dụng.');

        if ($topic === 'overview') {
            $overview = $this->overview($capabilities);
            $lines = array_map(static fn (array $item) => $item['label'].': '.$item['value'].' ('.$item['detail'].')', $overview['items']);

            return 'Tổng quan '.$overview['period_label'].":\n".AiAnswerText::bullets($lines);
        }

        // Snapshot operations explicitly say they refer to the present, not
        // arbitrary historical dates (which cannot reconstruct current status).
        if ($topic === 'open_orders') {
            return 'Hiện tại có '.$this->reports->openOrdersCount().' đơn chờ xác nhận (trạng thái open). Đây là số đơn đang chờ, không giới hạn theo ngày tạo.';
        }
        if ($topic === 'reconciliations') {
            return 'Hiện tại có '.$this->reports->openReconciliationsCount()." ngoại lệ đối soát thanh toán đang mở.\n\nXem mục Đối soát thanh toán để xử lý; trợ lý không tự thay đổi giao dịch.";
        }
        if ($topic === 'cod_pending') {
            $text = 'Hiện tại có '.$this->reports->codPendingRemittanceCount().' đơn COD đã thu từ khách nhưng chưa ghi nhận chuyển tiền về shop.';
            if (in_array('revenue', $capabilities, true)) {
                $text .= "\n\nTổng số tiền đã ghi nhận thu từ các đơn này: ".$this->money($this->reports->codPendingRemittanceAmount()).'.';
            }

            return $text."\n\nĐây là khoản đang chờ, chưa phải tiền thực thu của shop.";
        }

        $parsed = AiReportPeriod::parse($message, now());
        if ($parsed['kind'] === 'invalid') {
            return $parsed['message'];
        }
        if ($parsed['kind'] !== 'single') {
            return 'Báo cáo này hỗ trợ một kỳ mỗi lần. Hãy hỏi một ngày, một tháng, số ngày gần nhất hoặc khoảng ngày cụ thể.';
        }

        $period = $parsed['resolved'];
        $label = $period['label'].' ('.$period['current_range'].')';
        $operator = $period['end_exclusive'] ? '<' : '<=';
        $inclusive = ! $period['end_exclusive'];

        if ($topic === 'top_products') {
            $products = $this->reports->topProducts($period['start'], $period['end'], $inclusive);
            if ($products === []) {
                return 'Chưa có sản phẩm phát sinh đơn chưa hủy trong '.$label.'.';
            }
            $lines = [];
            foreach ($products as $index => $product) {
                $name = $this->guard->sanitizeUntrusted($product['product_name'], 80);
                $lines[] = ($index + 1).'. '.($name !== '' ? $name : 'Sản phẩm').' – '.$product['total_sold'].' sản phẩm';
            }

            return 'Top sản phẩm theo số lượng đặt trong '.$label.' (không gồm đơn hủy; không phải số hàng đã giao):'."\n".implode("\n", $lines).'.';
        }
        if ($topic === 'inventory_movements') {
            $query = InventoryMovement::query()->where('created_at', '>=', $period['start'])->where('created_at', $operator, $period['end']);
            $aggregate = $query->selectRaw('COUNT(*) AS movement_count, COALESCE(SUM(CASE WHEN quantity_delta > 0 THEN quantity_delta ELSE 0 END), 0) AS in_qty, COALESCE(SUM(CASE WHEN quantity_delta < 0 THEN -quantity_delta ELSE 0 END), 0) AS out_qty')->first();
            $movementCount = $aggregate === null ? 0 : (int) $aggregate->getAttribute('movement_count');
            $inQty = $aggregate === null ? 0 : (int) $aggregate->getAttribute('in_qty');
            $outQty = $aggregate === null ? 0 : (int) $aggregate->getAttribute('out_qty');

            return 'Lịch sử tồn kho '.$label.":\n".AiAnswerText::bullets([
                $movementCount.' biến động đã ghi nhận',
                'Tổng: tăng '.$inQty.' đơn vị, giảm '.$outQty.' đơn vị',
                'Chênh lệch '.($inQty - $outQty).' đơn vị',
            ])."\n\nBao gồm điều chỉnh, xuất/nhập và khôi phục có trong nhật ký; không suy ra lịch sử bị thiếu.";
        }

        $receipts = $this->reports->receiptsBetween($period['start'], $period['end'], $inclusive);

        return 'Tiền thực thu '.$label.': '.$this->money($receipts['real'])."\n".AiAnswerText::bullets([
            'COD đã chuyển: '.$this->money($receipts['cod']),
            'Chuyển khoản xác nhận: '.$this->money($receipts['bank']),
        ])."\n\nKhông gồm sandbox hay trừ hoàn tiền; không phải giá trị đơn đặt.";
    }

    /**
     * A bounded current-action report; age is strict elapsed time, not a
     * calendar filter. Only non-sensitive order references/statuses are read.
     *
     * @param  array<int, string>  $capabilities
     */
    public function overdueOpenOrders(int $hours, int $asOf, array $capabilities): string
    {
        abort_unless($this->allows('open_orders', $capabilities), 403, 'Chức năng này chưa được bật hoặc bạn không có quyền sử dụng.');
        if ($hours < 1 || $hours > AiPendingOrderAge::MAX_HOURS) {
            throw new \InvalidArgumentException('Unsupported order age.');
        }

        $now = CarbonImmutable::createFromTimestamp($asOf, 'UTC');
        $cutoff = $now->subHours($hours);
        $query = Order::query()->awaitingConfirmation()
            ->whereNull('confirmed_at')
            ->whereNull('cancelled_at')
            ->whereNull('completed_at')
            ->where('fulfillment_status', 'unfulfilled')
            ->whereIn('financial_status', ['pending', 'paid', 'partially_refunded'])
            ->where('created_at', '<', $cutoff->format('Y-m-d H:i:s'));
        $total = (clone $query)->count();
        $waiting = $query->orderBy('created_at')->orderBy('id')->limit(10)
            ->get(['id', 'order_number', 'created_at', 'payment_method', 'financial_status']);
        $threshold = $hours % 24 === 0 ? intdiv($hours, 24).' ngày' : $hours.' giờ';
        $headline = 'Hiện có '.$total.' đơn chờ xác nhận hơn '.$threshold.' (tính đến '.$now->setTimezone(AiReportPeriod::TIMEZONE)->format('H:i d/m/Y').', giờ Việt Nam).';

        if ($waiting->isEmpty()) {
            return $headline;
        }

        $lines = [];
        foreach ($waiting as $order) {
            $code = $this->guard->sanitizeUntrusted((string) $order->order_number, 80);
            if (preg_match('/\A[A-Za-z0-9._-]{1,80}\z/', $code) !== 1) {
                $code = '';
            }
            $created = $order->created_at?->utc();
            $age = $created === null ? 0 : max(0, intdiv($asOf - $created->timestamp, 3600));
            $payment = match ((string) $order->financial_status) {
                'paid' => 'đã ghi nhận thanh toán',
                'partially_refunded' => 'đã hoàn một phần',
                default => 'chưa ghi nhận thanh toán',
            };
            $method = match ((string) $order->payment_method) {
                'cod' => 'COD',
                'banking' => 'Chuyển khoản',
                default => 'Phương thức khác',
            };
            $lines[] = ($code !== '' ? $code : 'Đơn #'.$order->id).' · chờ '.$age.' giờ · '.$method.' · '.$payment;
        }

        $omitted = $total > $waiting->count() ? "\n\nHiển thị ".$waiting->count().' đơn chờ lâu nhất; còn '.($total - $waiting->count()).' đơn khác.' : '';

        return $headline."\n".AiAnswerText::bullets($lines).$omitted."\n\nMở mục Đơn hàng để kiểm tra. Đơn chuyển khoản chưa ghi nhận thanh toán cần đối soát tình trạng thanh toán trước khi xử lý; trợ lý không tự xác nhận hay hủy đơn.";
    }

    /** @return array{key:string,label:string,value:string,detail:string} */
    private function item(string $key, string $label, int|string $value, string $detail): array
    {
        return ['key' => $key, 'label' => $label, 'value' => is_int($value) ? number_format($value, 0, ',', '.') : $value, 'detail' => $detail];
    }

    private function money(float|int $amount): string
    {
        return number_format($amount, 0, ',', '.').' ₫';
    }
}
