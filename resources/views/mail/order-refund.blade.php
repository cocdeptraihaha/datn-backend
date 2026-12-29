<!DOCTYPE html>
<html lang="vi">
<body style="margin:0;padding:24px;background:#f6f7f9;font-family:Arial,Helvetica,sans-serif;color:#1f2937;">
  <div style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #e5e7eb;border-radius:10px;padding:24px;">
    @php
      $amount = number_format($amountDong, 0, ',', '.').' đ';
      if ($stage === 'request_bank_info') {
          $heading = 'Bổ sung thông tin nhận hoàn tiền';
      } elseif ($stage === 'completed') {
          $heading = 'Đã hoàn tiền cho đơn hàng';
      } elseif ($decision === 'rejected') {
          $heading = 'Yêu cầu hoàn tiền đã bị từ chối';
      } else {
          $heading = 'Yêu cầu hoàn tiền đã được duyệt';
      }
    @endphp
    <h1 style="margin:0 0 12px;font-size:20px;">{{ $heading }}</h1>
    <p style="margin:0 0 12px;font-size:14px;">Xin chào {{ $customerName }},</p>
    <p style="margin:0 0 12px;font-size:14px;">
      @if ($stage === 'request_bank_info')
        Cửa hàng <strong>{{ $storeName }}</strong> cần thông tin tài khoản để hoàn <strong>{{ $amount }}</strong> cho đơn <strong>{{ $orderNumber }}</strong>.
        Mở liên kết bên dưới để điền thông tin, không cần đăng nhập. Liên kết có hiệu lực 24 giờ, chỉ gửi được một lần. Vui lòng không chuyển tiếp email này.
      @elseif ($stage === 'completed')
        Cửa hàng đã hoàn tất việc hoàn tiền <strong>{{ $amount }}</strong> cho đơn hàng <strong>{{ $orderNumber }}</strong>.
      @elseif ($decision === 'rejected')
        Yêu cầu hoàn tiền <strong>{{ $amount }}</strong> cho đơn hàng <strong>{{ $orderNumber }}</strong> đã bị từ chối.
      @else
        Yêu cầu hoàn tiền <strong>{{ $amount }}</strong> cho đơn hàng <strong>{{ $orderNumber }}</strong> đã được duyệt.
      @endif
    </p>
    @if ($stage === 'request_bank_info' && filled($orderUrl))
      <p style="margin:16px 0;"><a href="{{ $orderUrl }}" style="display:inline-block;padding:10px 16px;background:#166534;color:#ffffff;text-decoration:none;border-radius:6px;">Cập nhật thông tin nhận hoàn tiền</a></p>
      <p style="margin:0 0 12px;font-size:14px;">Không gửi số tài khoản, mật khẩu hoặc mã OTP qua email. Cửa hàng sẽ thực hiện hoàn tiền thủ công sau khi xác nhận thông tin. Email này chưa xác nhận đã hoàn tiền.</p>
    @endif
    @if ($stage !== 'completed' && $decision === 'rejected' && filled($rejectionReason))
      <p style="margin:0 0 12px;font-size:14px;">
        Lý do: {{ $rejectionReason }}
      </p>
    @endif
    <p style="margin:16px 0 0;color:#6b7280;font-size:12px;">
      {{ $storeName }} &middot; Email tự động, vui lòng không trả lời.
    </p>
  </div>
</body>
</html>
