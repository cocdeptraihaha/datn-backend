<!DOCTYPE html>
<html lang="vi">
<body style="margin:0;padding:24px;background:#f6f7f9;font-family:Arial,Helvetica,sans-serif;color:#1f2937;">
  <div style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #e5e7eb;border-radius:10px;padding:24px;">
    @php
      $headings = [
          'confirmed' => 'Đơn hàng đã được xác nhận',
          'dispatched' => 'Đơn hàng đang được giao',
          'delivered' => 'Đơn hàng đã được giao',
          'cancelled' => 'Đơn hàng đã bị hủy',
      ];
      $messages = [
          'confirmed' => 'Cửa hàng đã xác nhận đơn hàng của bạn và sẽ sớm chuẩn bị hàng để giao.',
          'dispatched' => 'Đơn hàng của bạn đã được bàn giao cho đơn vị vận chuyển.',
          'delivered' => 'Đơn hàng của bạn đã được giao thành công. Cảm ơn bạn đã mua sắm.',
          'cancelled' => 'Đơn hàng của bạn đã bị hủy. Vui lòng liên hệ cửa hàng nếu cần hỗ trợ.',
      ];
    @endphp
    <h1 style="margin:0 0 12px;font-size:20px;">{{ $headings[$event] ?? 'Cập nhật đơn hàng' }}</h1>
    <p style="margin:0 0 12px;font-size:14px;">Xin chào {{ $customerName }},</p>
    <p style="margin:0 0 12px;font-size:14px;">
      {{ $messages[$event] ?? 'Trạng thái đơn hàng của bạn đã được cập nhật.' }}
    </p>
    <p style="margin:0 0 12px;font-size:14px;">
      Mã đơn hàng: <strong>{{ $orderNumber }}</strong>
    </p>
    <p style="margin:16px 0 0;color:#6b7280;font-size:12px;">
      {{ $storeName }} &middot; Email tự động, vui lòng không trả lời.
    </p>
  </div>
</body>
</html>
