<!DOCTYPE html>
<html lang="vi">
<body style="margin:0;padding:24px;background:#f6f7f9;font-family:Arial,Helvetica,sans-serif;color:#1f2937;">
  <div style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #e5e7eb;border-radius:10px;padding:24px;">
    @php
      $typeLabel = match ($requestType) {
          'exchange' => 'đổi hàng',
          'return_refund' => 'trả hàng và hoàn tiền',
          'refund_only' => 'hoàn tiền không cần trả hàng',
          default => $requestType,
      };
      $heading = match ($event) {
          'created' => 'Đã tiếp nhận yêu cầu đổi trả / hoàn tiền',
          'approved' => 'Yêu cầu đã được chấp nhận',
          'rejected' => 'Yêu cầu đã bị từ chối',
          'cancelled' => 'Khách đã hủy yêu cầu',
          'bank_account_updated' => 'Khách đã cập nhật tài khoản nhận tiền',
          'return_shipment_updated' => 'Khách đã cập nhật vận đơn trả hàng',
          'goods_received' => 'Cửa hàng đã nhận hàng trả',
          'waiting_refund' => 'Yêu cầu đang chờ hoàn tiền',
          'replacement_shipped' => 'Đã gửi hàng thay thế',
          'refund_confirmed' => 'Đã hoàn tiền',
          'completed' => 'Yêu cầu đã hoàn tất',
          'conversion_proposed' => 'Đề nghị chuyển hình thức xử lý',
          'conversion_rejected' => 'Khách không đồng ý chuyển hình thức',
          default => 'Cập nhật yêu cầu',
      };
      $amount = $amountDong > 0 ? number_format($amountDong, 0, ',', '.').' đ' : null;
    @endphp
    <h1 style="margin:0 0 12px;font-size:20px;">{{ $heading }}</h1>
    <p style="margin:0 0 12px;font-size:14px;">Xin chào {{ $recipientType === 'shop' ? $storeName : $customerName }},</p>
    <p style="margin:0 0 12px;font-size:14px;">
      Yêu cầu <strong>{{ $requestNumber }}</strong> cho đơn hàng <strong>{{ $orderNumber }}</strong> ({{ $typeLabel }})
      đã cập nhật trạng thái <strong>{{ $status }}</strong>.
      @if ($amount)
        Số tiền: <strong>{{ $amount }}</strong>.
      @endif
    </p>
    @if (filled($note))
      <p style="margin:0 0 12px;font-size:14px;">Ghi chú: {{ $note }}</p>
    @endif
    <p style="margin:16px 0 0;color:#6b7280;font-size:12px;">
      {{ $storeName }} &middot; Email tự động, vui lòng không trả lời.
    </p>
  </div>
</body>
</html>
