<?php

namespace App\Services\Ai;

final class AiShortcutCatalog
{
    public const MERCHANT_DESCRIPTION_CLARIFICATION = "Vui lòng cho biết tên sản phẩm bạn muốn viết mô tả. Bạn có thể gửi ngay câu đầy đủ.\n\nVí dụ: Viết mô tả cho Nồi chiên không dầu 5 lít.";

    public const STOREFRONT_COMPARE_CLARIFICATION = "Vui lòng cho biết tên hai sản phẩm bạn muốn so sánh. Bạn có thể gửi ngay câu đầy đủ.\n\nVí dụ: So sánh Nồi chiên A và Nồi chiên B.";

    /** @var array<string, string> Ordered allowlist for merchant UI suggestions. */
    public const MERCHANT_TOPICS = [
        'Tóm tắt danh mục sản phẩm đang bán.' => 'products',
        'Những SKU nào sắp hết hàng?' => 'inventory',
        'Tóm tắt đơn hàng hôm nay.' => 'orders',
        'Sản phẩm nào bán chạy trong 7 ngày gần nhất?' => 'top_products',
        'Tổng hợp xuất nhập kho 7 ngày gần nhất.' => 'inventory_movements',
        'Có bao nhiêu giao dịch cần đối soát?' => 'reconciliations',
        'COD nào đã thu nhưng chưa chuyển về shop?' => 'cod_pending',
        'Tiền thực thu hôm nay là bao nhiêu?' => 'receipts',
        'Có bao nhiêu đơn chờ xử lý?' => 'open_orders',
        'So sánh doanh thu 7 ngày gần nhất với 7 ngày trước.' => 'revenue',
        'Các chương trình khuyến mãi nào đang chạy?' => 'promotions',
        'Tôi muốn viết mô tả sản phẩm.' => 'descriptions',
        'Đề xuất ý tưởng khuyến mãi cho cửa hàng.' => 'promotion_ideas',
    ];

    /** @var array<string, int> Ordered allowlist for storefront UI suggestions. */
    public const STOREFRONT_BUDGETS = [
        'Tìm sản phẩm dưới 500.000đ' => 500000,
        'Tìm sản phẩm dưới 1.000.000đ' => 1000000,
    ];

    public const STOREFRONT_COMPARE = 'Tôi muốn so sánh hai sản phẩm';

    public static function merchantTopic(string $message): ?string
    {
        return self::MERCHANT_TOPICS[trim($message)] ?? null;
    }

    public static function storefrontBudget(string $message): ?int
    {
        return self::STOREFRONT_BUDGETS[trim($message)] ?? null;
    }

    public static function isStorefrontCompare(string $message): bool
    {
        return trim($message) === self::STOREFRONT_COMPARE;
    }
}
