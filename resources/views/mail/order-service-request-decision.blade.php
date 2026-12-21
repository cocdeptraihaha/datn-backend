<!DOCTYPE html>
<html lang="vi">
<body style="margin:0;padding:24px;background:#f6f7f9;font-family:Arial,Helvetica,sans-serif;color:#1f2937;">
  <div style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #e5e7eb;border-radius:10px;padding:24px;">
    <h1 style="margin:0 0 12px;font-size:20px;">
      {{ $decision === 'approved' ? 'Yêu cầu '.$typeLabel.' đã được chấp nhận' : 'Yêu cầu '.$typeLabel.' đã bị từ chối' }}
    </h1>
    <p style="margin:0 0 12px;font-size:14px;">Xin chào {{ $customerName }},</p>
    <p style="margin:0 0 12px;font-size:14px;">
      @if ($decision === 'approved')
        Cửa hàng đã chấp nhận yêu cầu {{ $typeLabel }} của bạn cho đơn hàng <strong>{{ $orderNumber }}</strong>.
      @else
        Cửa hàng đã từ chối yêu cầu {{ $typeLabel }} của bạn cho đơn hàng <strong>{{ $orderNumber }}</strong>.
      @endif
    </p>
    <p style="margin:0 0 12px;font-size:14px;">Vui lòng liên hệ cửa hàng nếu cần thêm thông tin.</p>
    <p style="margin:16px 0 0;color:#6b7280;font-size:12px;">
      {{ $storeName }} &middot; Email tự động, vui lòng không trả lời.
    </p>
  </div>
</body>
</html>
