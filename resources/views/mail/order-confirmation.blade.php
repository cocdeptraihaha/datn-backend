<!DOCTYPE html>
<html lang="vi">
<body style="margin:0;padding:24px;background:#f6f7f9;font-family:Arial,Helvetica,sans-serif;color:#1f2937;">
  <div style="max-width:640px;margin:0 auto;background:#ffffff;border:1px solid #e5e7eb;border-radius:10px;padding:24px;">
    <h1 style="margin:0 0 4px;font-size:20px;">Xác nhận đơn hàng</h1>
    <p style="margin:0 0 20px;color:#6b7280;font-size:14px;">
      {{ $storeName }} đã nhận đơn <strong>{{ $order->order_number }}</strong>
      lúc {{ $order->created_at?->format('d/m/Y H:i') }}.
    </p>

    <table style="width:100%;border-collapse:collapse;font-size:14px;">
      <thead>
        <tr style="background:#f3f4f6;text-align:left;">
          <th style="padding:8px;">Sản phẩm</th>
          <th style="padding:8px;text-align:center;">SL</th>
          <th style="padding:8px;text-align:right;">Thành tiền</th>
        </tr>
      </thead>
      <tbody>
        @foreach ($order->items as $item)
          <tr style="border-bottom:1px solid #eef0f3;">
            <td style="padding:8px;">
              {{ $item->product_name }}
              @if ($item->variant_title)
                <span style="color:#6b7280;">({{ $item->variant_title }})</span>
              @endif
            </td>
            <td style="padding:8px;text-align:center;">{{ $item->quantity }}</td>
            <td style="padding:8px;text-align:right;">{{ number_format((float) $item->total, 0, ',', '.') }} đ</td>
          </tr>
        @endforeach
      </tbody>
    </table>

    <div style="margin-top:16px;font-size:14px;">
      <p style="margin:4px 0;">Tạm tính: {{ number_format((float) $order->subtotal, 0, ',', '.') }} đ</p>
      <p style="margin:4px 0;">Phí vận chuyển: {{ number_format((float) $order->shipping_total, 0, ',', '.') }} đ</p>
      <p style="margin:4px 0;font-weight:bold;">Tổng cộng: {{ number_format((float) $order->grand_total, 0, ',', '.') }} đ</p>
    </div>

    <div style="margin-top:20px;padding-top:16px;border-top:1px solid #e5e7eb;font-size:14px;">
      <p style="margin:4px 0;font-weight:bold;">Địa chỉ giao hàng</p>
      <p style="margin:4px 0;">{{ $order->customer_name }} - {{ $order->customer_phone }}</p>
      <p style="margin:4px 0;">
        {{ $order->shipping_address['address'] ?? '' }}
        @if (!empty($order->shipping_address['ward'])), {{ $order->shipping_address['ward'] }} @endif
        @if (!empty($order->shipping_address['district'])), {{ $order->shipping_address['district'] }} @endif
        @if (!empty($order->shipping_address['city'])), {{ $order->shipping_address['city'] }} @endif
      </p>
      <p style="margin:4px 0;color:#6b7280;">Phương thức thanh toán: {{ strtoupper((string) $order->payment_method) }}</p>
    </div>

    <p style="margin-top:24px;color:#6b7280;font-size:12px;">
      Email tự động, vui lòng không trả lời.
    </p>
  </div>
</body>
</html>
